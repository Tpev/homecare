<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\FamilyAccount;
use App\Models\FamilyAccountActivityLog;
use App\Models\PaymentRecoveryLink;
use App\Models\User;
use App\Services\CustomerCare\CustomerCareAccess;
use App\Services\CustomerOnboarding\FamilyPaymentSetupService;
use Illuminate\Support\Facades\DB;

/** A bearer link grants access to one reviewed payment, never to the family account. */
class PaymentRecoveryService
{
    public function __construct(private BookingPaymentService $payments, private StripeClient $stripe) {}

    public function offer(CareBooking $booking): array
    {
        LynVisitCredit::requireReview($booking);
        $booking->loadMissing(['payment', 'familyAccount', 'family', 'application', 'caregiver.caregiverProfile']);
        $payment = $booking->payment;
        if ($payment) {
            Oct17RecoveryPaymentGuard::assertNormalPaymentFlowAllowed($payment);
        }
        if (! $payment || $booking->familyAccount?->status !== 'active'
            || in_array($booking->status, ['cancelled', 'canceled', 'disputed'])
            || ($booking->dispute_opened_at && ! in_array($booking->dispute_status, ['resolved', 'closed']))
            || $payment->hasPrepaidVisitHold()
            || app(\App\Services\CareHours\PrepaidBookingFundingService::class)->isPrepaid($booking)
            || app(\App\Services\Booking\CareBookingTimeCorrectionService::class)->activeForBooking($booking)
            || data_get($payment->metadata, 'oct3_payment_recovery')
            || data_get($payment->metadata, 'oct17_payment_recovery')) {
            throw new PaymentException('This visit needs its existing payment or hours review before a recovery link can be sent.');
        }
        $completed = in_array($booking->status, ['completed', 'reviewed']);
        if ($completed && (! $booking->timesheet_submitted_at || (int) $booking->worked_minutes <= 0)) {
            throw new PaymentException('Recorded visit hours are required before requesting payment.');
        }
        $captured = (int) $payment->amount_captured_cents;
        $amount = $completed ? (int) $this->payments->quoteForWorkedMinutes($booking, $booking->worked_minutes)['total_charge_cents'] - $captured
            : $this->payments->authorizationAmountForRecovery($booking);
        $purpose = $completed ? ($captured > 0 ? 'balance' : 'payment') : 'authorization';
        if ($amount < 100 || in_array($payment->status, ['refunded', 'partially_refunded'])
            || ($captured > 0 && (! $completed || (int) $payment->overage_pending_cents !== $amount))) {
            throw new PaymentException('This payment does not need a recovery link.');
        }
        if (! $completed && ! $this->payments->canRetryAuthorization($booking)) {
            throw new PaymentException('This visit already has a valid authorization.');
        }
        $currency = strtolower($payment->currency ?: $this->stripe->currency());
        $fingerprint = hash('sha256', json_encode([$booking->id, $booking->family_account_id, $booking->family_user_id,
            $booking->caregiver_user_id, $booking->status, $booking->scheduled_start_at, $booking->scheduled_end_at,
            $booking->worked_minutes, $booking->timesheet_submitted_at, $booking->family_care_rate_cents,
            $booking->family_processing_fee_rate_cents, $booking->pricing_agreement_id, $captured, $amount, $currency, $purpose]));

        return compact('amount', 'currency', 'purpose', 'fingerprint');
    }

    public function generate(User $actor, CareBooking $booking): PaymentRecoveryLink
    {
        CustomerCareAccess::authorize($actor);

        return DB::transaction(function () use ($actor, $booking) {
            $booking = CareBooking::lockForUpdate()->findOrFail($booking->id);
            $offer = $this->offer($booking);
            $existing = PaymentRecoveryLink::where('care_booking_id', $booking->id)->whereNull('revoked_at')
                ->whereNull('completed_at')->where('expires_at', '>', now())->latest()->first();
            if ($existing && hash_equals($existing->fingerprint, $offer['fingerprint'])) {
                return $existing;
            }
            PaymentRecoveryLink::where('care_booking_id', $booking->id)->whereNull('completed_at')->update(['revoked_at' => now()]);
            $token = bin2hex(random_bytes(32));
            $link = PaymentRecoveryLink::create(['care_booking_id' => $booking->id, 'family_account_id' => $booking->family_account_id,
                'created_by_user_id' => $actor->id, 'token' => $token, 'token_hash' => hash('sha256', $token),
                'amount_cents' => $offer['amount'], 'currency' => $offer['currency'], 'purpose' => $offer['purpose'],
                'fingerprint' => $offer['fingerprint'], 'expires_at' => now()->addDays(3)]);
            $this->log($link, 'payment_recovery_link_created', $actor->id);

            return $link;
        });
    }

    public function url(PaymentRecoveryLink $link): string
    {
        return route('public.payment-recovery.show', ['token' => $link->token]);
    }

    public function find(string $token): ?PaymentRecoveryLink
    {
        return preg_match('/^[a-f0-9]{64}$/D', $token)
            ? PaymentRecoveryLink::where('token_hash', hash('sha256', $token))->first() : null;
    }

    public function state(PaymentRecoveryLink $link): string
    {
        if ($link->revoked_at || $link->expires_at->isPast() || $link->booking?->familyAccount?->status !== 'active') {
            return 'unavailable';
        }
        $payment = $link->booking->payment;
        if ($link->completed_at || ($payment && $this->resolved($link, $payment) && ! $this->defaultCardPending($link))) {
            return 'completed';
        }
        if ($payment && $this->resolved($link, $payment) && $this->defaultCardPending($link)) {
            return 'ready';
        }
        try {
            $this->assertCurrent($link);
        } catch (PaymentException) {
            return 'unavailable';
        }

        return 'ready';
    }

    private function resolved(PaymentRecoveryLink $link, CareBookingPayment $payment): bool
    {
        if ((int) $payment->amount_captured_cents > 0 && (int) $payment->overage_pending_cents === 0
            && in_array($payment->status, ['captured', 'transferred', 'transfer_failed', 'refunded', 'partially_refunded'])) {
            return true;
        }

        return $link->purpose === 'authorization' && $payment->status === 'authorized'
            && $payment->authorization_expires_at?->isFuture();
    }

    private function assertCurrent(PaymentRecoveryLink $link): void
    {
        if (! $link->usable() || (int) $link->booking->family_account_id !== (int) $link->family_account_id) {
            throw new PaymentException('This link is no longer available. Please ask your LoLo contact for a new link.');
        }
        // A live authorized payment is allowed to finish the customer's already-consented charge.
        $booking = $link->booking;
        if ($link->purpose === 'authorization' && $booking->payment?->status === 'authorized') {
            return;
        }
        $offer = $this->offer($booking);
        if (! hash_equals($link->fingerprint, $offer['fingerprint'])) {
            throw new PaymentException('The visit details have changed. Please ask your LoLo contact for an updated link.');
        }
    }

    public function start(PaymentRecoveryLink $link, bool $newCard = false): array
    {
        if ($this->stripe->isBypass()) {
            throw new PaymentException('Secure payment is unavailable in this preview. No payment has been taken.');
        }

        return DB::transaction(function () use ($link, $newCard) {
            FamilyAccount::whereKey($link->family_account_id)->lockForUpdate()->firstOrFail();
            CareBooking::whereKey($link->care_booking_id)->lockForUpdate()->firstOrFail();
            $link = PaymentRecoveryLink::lockForUpdate()->findOrFail($link->id);
            if ($this->state($link) === 'completed') {
                return ['state' => 'completed', 'defaultCardSaved' => (bool) $link->default_card_saved_at];
            }
            if ($link->booking->payment && $this->resolved($link, $link->booking->payment)) {
                return $this->sync($link);
            }
            $this->assertCurrent($link);
            $booking = $link->booking;
            $payment = $booking->payment;
            $intentId = $link->purpose === 'balance' ? $payment->stripe_overage_payment_intent_id : $payment->stripe_payment_intent_id;
            $intent = $intentId ? $this->stripe->retrievePaymentIntent($intentId) : null;
            if ($intent) {
                $this->verifyIntent($link, $intent, checkAmount: false);
                if (in_array($intent['status'], ['processing', 'succeeded'])) {
                    // Reconcile an uncertain result before allowing any replacement charge.
                    $this->payments->handlePaymentIntentWebhook($intent);

                    return ['state' => $this->state($link->fresh()) === 'completed' ? 'completed' : 'processing'];
                }
                if ((int) $intent['amount'] !== $link->amount_cents || $intent['status'] === 'canceled'
                    || ($newCard && in_array($intent['status'], ['requires_action', 'requires_confirmation', 'requires_payment_method']))) {
                    if ($intent['status'] !== 'canceled') {
                        $this->stripe->cancelPaymentIntent($intentId);
                    }
                    $payment->update(['status' => $link->purpose === 'balance' ? $payment->status : 'cancelled']);
                    $intent = null;
                }
            }
            $link->update(['consented_at' => $link->consented_at ?: now()]);
            if (! $intent) {
                if ($link->purpose === 'balance') {
                    $intent = $this->stripe->createRecoveryBalanceIntent($booking, (string) $payment->stripe_customer_id,
                        $link->amount_cents, $link->currency, 'recovery-balance-'.$link->id.'-'.($intentId ?: 'first'));
                    $payment->update(['stripe_overage_payment_intent_id' => $intent['id']]);
                } else {
                    $payment = $this->payments->prepareOnSessionAuthorizationForAmount($booking->fresh(), $link->amount_cents,
                        'payment-recovery:'.$link->fingerprint.':'.($intentId ?: 'first'), allowNewPaymentMethod: true);
                    $intent = $this->stripe->retrievePaymentIntent($payment->stripe_payment_intent_id);
                }
            }
            $this->verifyIntent($link->fresh(), $intent);
            if (in_array($intent['status'], ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
                // This consent applies only to a confirmation begun on the updated page.
                // Previously completed recovery links never acquire permission retroactively.
                if (! $link->default_card_consented_at || $link->stripe_payment_intent_id !== $intent['id']) {
                    $current = $this->stripe->defaultPaymentMethodForCustomer($intent['customer_id']);
                    $link->update(['default_card_consented_at' => now(), 'previous_default_payment_method_id' => $current['id'] ?? null]);
                }
                if (($intent['setup_future_usage'] ?? '') !== 'off_session') {
                    $this->stripe->prepareRecoveryCardForFuturePayments($intent['id']);
                    // A replayed idempotent update can contain an old status; always read the live intent.
                    $intent = $this->stripe->retrievePaymentIntent($intent['id']);
                }
                $this->verifyIntent($link->fresh(), $intent);
            }
            $link->update(['stripe_payment_intent_id' => $intent['id']]);
            if ($intent['status'] === 'requires_capture') {
                return $this->sync($link);
            }

            return ['state' => 'confirm', 'clientSecret' => $intent['client_secret'], 'needsAuthentication' => $intent['status'] === 'requires_action'];
        });
    }

    private function verifyIntent(PaymentRecoveryLink $link, array $intent, bool $checkAmount = true): void
    {
        $payment = $link->booking->payment;
        if (($intent['customer_id'] ?? '') !== $payment->stripe_customer_id
            || strtolower($intent['currency'] ?? '') !== $link->currency
            || ($checkAmount && (int) ($intent['amount'] ?? 0) !== $link->amount_cents)) {
            throw new PaymentException('This payment could not be verified. Please contact LoLo.');
        }
    }

    public function sync(PaymentRecoveryLink $link): array
    {
        if (! $link->stripe_payment_intent_id || ! $link->consented_at || ! $link->usable()) {
            return ['state' => $this->state($link), 'defaultCardSaved' => (bool) $link->default_card_saved_at];
        }
        $payment = $link->booking->payment;
        if ($link->stripe_payment_intent_id !== ($link->purpose === 'balance' ? $payment?->stripe_overage_payment_intent_id : $payment?->stripe_payment_intent_id)) {
            return ['state' => 'ready'];
        }
        $intent = $this->stripe->retrievePaymentIntent($link->stripe_payment_intent_id);
        $this->verifyIntent($link, $intent);
        $this->payments->handlePaymentIntentWebhook($intent);
        $this->finish($link->id);

        return ['state' => $this->state($link->fresh()) === 'completed' ? 'completed'
            : (in_array($intent['status'], ['processing', 'requires_capture', 'succeeded']) ? 'processing' : 'ready'),
            'defaultCardSaved' => (bool) $link->fresh()->default_card_saved_at];
    }

    /** Called after the existing signed Stripe webhook has reconciled the payment. */
    public function finishForIntent(string $intentId): void
    {
        PaymentRecoveryLink::where('stripe_payment_intent_id', $intentId)->whereNotNull('consented_at')
            ->whereNull('completed_at')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->each(fn ($link) => $this->finish($link->id));
    }

    private function finish(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $record = PaymentRecoveryLink::findOrFail($id);
            $account = FamilyAccount::lockForUpdate()->findOrFail($record->family_account_id);
            $booking = CareBooking::lockForUpdate()->findOrFail($record->care_booking_id);
            $link = PaymentRecoveryLink::lockForUpdate()->findOrFail($id);
            if (! $link->usable() || ! $link->consented_at || $account->status !== 'active'
                || (int) $booking->family_account_id !== (int) $account->id) {
                return;
            }
            $payment = $booking->payment;
            $currentIntent = $link->purpose === 'balance' ? $payment?->stripe_overage_payment_intent_id : $payment?->stripe_payment_intent_id;
            if ($currentIntent !== $link->stripe_payment_intent_id) {
                return;
            }
            if (! $this->resolved($link, $payment)) {
                try {
                    $this->assertCurrent($link);
                } catch (PaymentException) {
                    $link->update(['revoked_at' => now()]);
                    $this->log($link, 'payment_recovery_link_invalidated');

                    return;
                }
                if ($link->purpose === 'payment' && $payment->status === 'authorized') {
                    $payment = $this->payments->captureForBooking($booking);
                }
            }
            if ($this->resolved($link, $payment)) {
                $this->saveDefaultCard($link, $account);
                $link->update(['completed_at' => now()]);
                if ($link->purpose !== 'authorization' && ! $booking->family_confirmed_at) {
                    $booking->update(['family_confirmed_at' => now()]);
                }
                $this->log($link, 'payment_recovery_completed');
            }
        });
    }

    private function defaultCardPending(PaymentRecoveryLink $link): bool
    {
        return $link->default_card_consented_at && ! $link->default_card_saved_at && ! $link->default_card_superseded_at;
    }

    private function saveDefaultCard(PaymentRecoveryLink $link, FamilyAccount $account): void
    {
        if (! $this->defaultCardPending($link)) {
            return;
        }
        // Retrieve Stripe's current state; neither browser input nor an old webhook chooses the card.
        $intent = $this->stripe->retrievePaymentIntent($link->stripe_payment_intent_id);
        $this->verifyIntent($link, $intent);
        if (($intent['id'] ?? '') !== $link->stripe_payment_intent_id
            || ! in_array($intent['status'] ?? '', ['requires_capture', 'succeeded'], true)
            || ($intent['setup_future_usage'] ?? '') !== 'off_session'
            || ($intent['customer_id'] ?? '') !== $account->stripe_customer_id) {
            throw new PaymentException('Unable to verify your default card. Please check payment status again.');
        }
        $methodId = (string) ($intent['payment_method_id'] ?? '');
        $card = $this->stripe->recoveryPaymentMethodSummary($intent['customer_id'], $methodId);
        $current = $this->stripe->defaultPaymentMethodForCustomer($intent['customer_id']);
        if (($current['id'] ?? null) !== $link->previous_default_payment_method_id && ($current['id'] ?? null) !== $methodId) {
            // A newer billing choice wins over a delayed recovery callback.
            $link->update(['default_card_superseded_at' => now()]);
            $this->log($link, 'payment_recovery_default_card_superseded');

            return;
        }
        if (($current['id'] ?? null) !== $methodId) {
            $this->stripe->setRecoveryDefaultPaymentMethod($intent['customer_id'], $methodId, $intent['id']);
        }
        app(FamilyPaymentSetupService::class)->recordSummary($account, $card);
        $link->update(['default_card_saved_at' => now()]);
        $this->log($link, 'payment_recovery_default_card_saved');
    }

    public function revoke(User $actor, PaymentRecoveryLink $link): void
    {
        CustomerCareAccess::authorize($actor);
        DB::transaction(function () use ($actor, $link): void {
            CareBooking::whereKey($link->care_booking_id)->lockForUpdate()->firstOrFail();
            $link->refresh()->update(['revoked_at' => now()]);
            $this->log($link, 'payment_recovery_link_revoked', $actor->id);
        });
    }

    private function log(PaymentRecoveryLink $link, string $action, ?int $actor = null): void
    {
        FamilyAccountActivityLog::create(['family_account_id' => $link->family_account_id, 'actor_user_id' => $actor,
            'action' => $action, 'metadata' => ['care_booking_id' => $link->care_booking_id, 'recovery_link_id' => $link->id,
                'amount_cents' => $link->amount_cents, 'purpose' => $link->purpose]]);
    }
}
