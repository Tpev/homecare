<?php

namespace App\Console\Commands;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareBookingPaymentOperation;
use App\Models\CareBookingTimeCorrection;
use App\Models\CareHourSettlement;
use App\Models\PaymentRecoveryLink;
use App\Services\Booking\BookingTrustService;
use App\Services\Notifications\MarketplaceNotificationService;
use App\Services\Payments\BookingPaymentService;
use App\Support\MarketplaceEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutoApproveTimesheets extends Command
{
    protected $signature = 'homecare:auto-approve-timesheets {--dry-run : List local candidates without contacting Stripe or reserving an attempt}';

    protected $description = 'Auto-approve new, undisputed timesheets after 24 hours with verified funding.';

    public function handle(BookingPaymentService $payments, BookingTrustService $trust, MarketplaceNotificationService $notifications): int
    {
        $eligible = CareBooking::query()
            ->whereNotNull('auto_approval_enrolled_at')
            ->whereColumn('scheduled_start_at', '>=', 'auto_approval_enrolled_at')
            ->whereColumn('started_at', '>=', 'auto_approval_enrolled_at')
            ->whereColumn('completed_at', '>', 'started_at')
            ->whereColumn('timesheet_submitted_at', '>=', 'completed_at')
            ->where('timesheet_submitted_at', '<=', now()->subHours(24))
            ->where('worked_minutes', '>', 0)
            ->whereIn('status', [CareBooking::STATUS_COMPLETED, CareBooking::STATUS_REVIEWED])
            ->whereNull('family_confirmed_at')
            ->whereNull('cancelled_at')
            ->where('no_show_flag', false)
            ->whereNull('dispute_opened_at')
            ->where('dispute_status', 'none')
            ->whereHas('careRequest', fn ($query) => $query->whereNull('staff_archived_at'))
            ->whereDoesntHave('timeCorrections', fn ($query) => $query->whereIn('status', CareBookingTimeCorrection::activeStatuses()))
            ->whereDoesntHave('corrections')
            ->whereDoesntHave('payoutItem')
            ->whereDoesntHave('careHourSettlement')
            ->whereDoesntHave('events', fn ($query) => $query->where('event_type', 'timesheet_auto_confirmed_after_24h'))
            ->whereDoesntHave('paymentOperations', fn ($query) => $query->where('type', '!=', CareBookingPaymentOperation::TYPE_AUTHORIZATION));

        $pending = (clone $eligible)->whereNull('auto_approval_attempted_at');
        $ids = (clone $pending)->orderBy('timesheet_submitted_at')->orderBy('id')->pluck('id');
        $dryRun = $this->option('dry-run');
        $approved = $failed = $candidates = 0;

        foreach ($ids as $id) {
            try {
                $booking = (clone $pending)->find($id);
                if (! $booking || ! $this->funded($booking, $payments)) {
                    $this->warn('Booking #'.$id.' skipped. Check funding or prior payment activity.');
                    continue;
                }

                if ($dryRun) {
                    $candidates++;
                    $this->line('Booking #'.$id.' submitted '.$booking->timesheet_submitted_at->toDateTimeString());
                    continue;
                }

                // Commit the single-use claim BEFORE contacting Stripe. A timeout, worker crash or
                // rollback after capture must never make this visit eligible for another attempt.
                if ((clone $pending)->whereKey($id)->toBase()->update(['auto_approval_attempted_at' => now()]) !== 1) {
                    continue;
                }

                $confirmed = DB::transaction(function () use ($eligible, $id, $payments, $trust): ?CareBooking {
                    $locked = (clone $eligible)->whereKey($id)->lockForUpdate()->first();
                    if (! $locked) {
                        return null;
                    }
                    $locked->setRelation('payment', $locked->payment()->lockForUpdate()->first());
                    $locked->setRelation('careHourFunding', $locked->careHourFunding()->lockForUpdate()->first());
                    if (! $this->funded($locked, $payments)) {
                        throw new PaymentException('Funding changed. Review this visit manually.');
                    }

                    $result = $payments->captureForBooking($locked, automatic: true);
                    if ($result instanceof CareHourSettlement && (int) $result->card_minutes > 0) {
                        // Roll back before the settlement's after-commit provider callback can run.
                        throw new PaymentException('Available prepaid minutes no longer cover the visit.');
                    }
                    $locked->forceFill(['family_confirmed_at' => now()])->save();
                    $trust->recordEvent($locked, null, 'system', 'timesheet_auto_confirmed_after_24h', [
                        'timesheet_submitted_at' => $locked->timesheet_submitted_at->toIso8601String(),
                        'auto_approved_after_hours' => 24,
                    ]);

                    return $locked;
                });
            } catch (Throwable $exception) {
                $failed++;
                $message = $exception instanceof PaymentException ? $exception->userMessage : 'Unexpected visit processing error.';
                Log::warning('timesheet.auto_approval_failed', [
                    'care_booking_id' => $id,
                    'exception' => $exception::class,
                    'reason' => $message,
                ]);
                $this->warn('Booking #'.$id.' needs manual review: '.$message);
                continue;
            }

            if ($confirmed) {
                $approved++;
                $this->line('Auto-approved booking #'.$id.'.');
                try {
                    $this->afterApproval($confirmed, $trust, $notifications);
                } catch (Throwable $e) {
                    Log::warning('timesheet.auto_approval_followup_failed', ['care_booking_id' => $id, 'exception' => $e::class]);
                    $this->warn('Booking #'.$id.' approved. Follow-up failed.');
                }
            }
        }

        $this->info($dryRun ? $candidates.' local candidate(s). Stripe was not contacted.' : 'Auto-approved '.$approved.' timesheet(s).');
        if ($failed > 0) {
            $this->warn($failed.' timesheet(s) still need payment/support attention.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function funded(CareBooking $booking, BookingPaymentService $payments): bool
    {
        $payment = $booking->payment;
        $customer = $booking->familyAccount?->stripe_customer_id;
        $blocked = config('services.stripe.manual_invoice_only_customers', []);
        if (! $booking->family_account_id || in_array($customer, $blocked, true) || in_array($booking->family?->stripe_customer_id, $blocked, true)
            || in_array($payment?->stripe_customer_id, $blocked, true)
            || CareBooking::whereKeyNot($booking->id)->where('family_account_id', $booking->family_account_id)
                ->where('caregiver_user_id', $booking->caregiver_user_id)->whereNull('cancelled_at')
                ->where('started_at', '<', $booking->completed_at)->where('completed_at', '>', $booking->started_at)->exists()
            || PaymentRecoveryLink::where('care_booking_id', $booking->id)->whereNull('revoked_at')
                ->whereNull('completed_at')->where('expires_at', '>', now())->exists()) {
            return false;
        }

        if ($funding = $booking->careHourFunding) {
            // Mixed funding or a shortfall can trigger another card charge. Require review.
            return ! $payment && $funding->committed_at && $funding->status === 'ready'
                && $funding->account?->family_account_id === $booking->family_account_id
                && ! $funding->shortfall_cents && $funding->reserved_minutes >= $booking->worked_minutes
                && ! $funding->operations()->exists();
        }

        return $payment && $payment->status === CareBookingPayment::STATUS_AUTHORIZED
            && ! $payment->hasPrepaidVisitHold() && ! $payments->canRetryAuthorization($booking)
            && $customer && $customer === $payment->stripe_customer_id
            && $payment->family_account_id === $booking->family_account_id
            && $payment->caregiver_user_id === $booking->caregiver_user_id
            && $payment->stripe_payment_intent_id && $payment->stripe_payment_method_id
            && $payment->amount_authorized_cents > 0
            && ! $payment->amount_captured_cents && ! $payment->captured_at && ! $payment->amount_refunded_cents
            && ! $payment->stripe_transfer_id && ! $payment->transferred_at && ! $payment->stripe_primary_charge_id
            && ! $payment->stripe_overage_charge_id && ! $payment->stripe_overage_payment_intent_id
            && ! $payment->overage_pending_cents && ! $payment->amount_overage_cents
            && ! $payment->attempts()->where(function ($query) use ($payment) {
                $query->whereNotNull('captured_at')->orWhere('status', CareBookingPayment::STATUS_CAPTURED)
                    ->orWhere(fn ($other) => $other->where('is_active', true)
                        ->where('stripe_payment_intent_id', '!=', $payment->stripe_payment_intent_id));
            })->exists();
    }

    private function afterApproval(CareBooking $freshBooking, BookingTrustService $trust, MarketplaceNotificationService $notifications): void
    {
        $freshBooking->refresh();
        $trust->recomputeReliabilityForBooking($freshBooking);

        foreach ([
            [$freshBooking->family, route('family.requests.show', $freshBooking->care_request_id), 'Your visit timesheet was approved automatically after 24 hours.'],
            [$freshBooking->caregiver, route('care-requests.apply', $freshBooking->care_request_id), 'Your timesheet was approved automatically after 24 hours.'],
        ] as [$recipient, $url, $body]) {
            if (! $recipient) {
                continue;
            }
            $notifications->notify(
                recipients: $recipient,
                eventKey: MarketplaceEvent::TIMESHEET_AUTO_APPROVED,
                title: 'Timesheet approved',
                body: $body,
                url: $url,
                payload: ['care_booking_id' => $freshBooking->id],
                subject: $freshBooking,
                dedupeKey: 'timesheet-auto-approved:booking-'.$freshBooking->id.'-user-'.$recipient->id
            );
        }
    }
}
