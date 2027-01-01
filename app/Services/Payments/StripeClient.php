<?php

namespace App\Services\Payments;

use App\Exceptions\Payments\PaymentActionRequiredException;
use App\Exceptions\Payments\PaymentException;
use App\Models\CareBooking;
use App\Models\CaregiverProfile;
use App\Models\FamilyAccount;
use App\Models\User;
use App\Services\FamilyAccounts\FamilyAccountContext;
use RuntimeException;
use Stripe\ErrorObject;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\StripeClient as StripeSdk;
use Stripe\Webhook;
use Throwable;

class StripeClient
{
    private ?StripeSdk $client = null;

    public function isBypass(): bool
    {
        return (bool) config('services.stripe.bypass', false);
    }

    public function currency(): string
    {
        return strtolower((string) config('services.stripe.currency', 'usd'));
    }

    public function ensureFamilyCustomer(User $family): string
    {
        return $this->ensureFamilyAccountCustomer($this->familyAccount($family), $family);
    }

    public function ensureFamilyAccountCustomer(FamilyAccount $account, ?User $family = null): string
    {
        $owner = $account->owner;
        $family ??= $owner;
        if (! $family || ! $owner || $owner->role !== 'family') {
            throw new PaymentException('A family account is required for billing.');
        }

        if (! $account->stripe_customer_id && $owner?->stripe_customer_id) {
            $account->forceFill(['stripe_customer_id' => $owner->stripe_customer_id])->save();
        }

        if ($this->isBypass()) {
            if (! $account->stripe_customer_id) {
                $account->forceFill([
                    'stripe_customer_id' => 'cus_bypass_account_'.$account->id,
                ])->save();
            }

            if ($owner && ! $owner->stripe_customer_id) {
                $owner->forceFill(['stripe_customer_id' => $account->stripe_customer_id])->save();
            }

            return (string) $account->stripe_customer_id;
        }

        if ($account->stripe_customer_id) {
            return (string) $account->stripe_customer_id;
        }

        try {
            $customer = $this->client()->customers->create([
                'email' => $owner?->email ?? $family->email,
                'name' => $owner?->name ?? $family->name,
                'metadata' => [
                    'family_account_id' => (string) $account->id,
                    'owner_user_id' => (string) $account->owner_user_id,
                    'created_by_user_id' => (string) $family->id,
                ],
            ], $this->requestOptions('family-customer:account-'.$account->id));
        } catch (Throwable $e) {
            throw new PaymentException(
                'Unable to initialize billing profile right now. Please try again.',
                $e->getMessage()
            );
        }

        $account->forceFill([
            'stripe_customer_id' => (string) $customer->id,
        ])->save();

        if ($owner && ! $owner->stripe_customer_id) {
            $owner->forceFill(['stripe_customer_id' => (string) $customer->id])->save();
        }

        return (string) $customer->id;
    }

    /**
     * @return array{id:string, type?:string, brand:string, last4:?string, exp_month:?int, exp_year:?int}|null
     */
    public function defaultPaymentMethodForCustomer(string $customerId): ?array
    {
        if ($customerId === '' || $this->usesManualInvoicesOnly($customerId)) {
            return null;
        }

        if ($this->isBypass()) {
            return [
                'id' => 'pm_bypass_'.$customerId,
                'brand' => 'visa',
                'last4' => '4242',
                'exp_month' => 12,
                'exp_year' => (int) now()->addYears(3)->format('Y'),
            ];
        }

        try {
            $customer = $this->client()->customers->retrieve(
                $customerId,
                ['expand' => ['invoice_settings.default_payment_method']]
            );
        } catch (Throwable $e) {
            throw new PaymentException(
                'Unable to load billing method right now.',
                $e->getMessage()
            );
        }

        $defaultPm = $customer->invoice_settings?->default_payment_method ?? null;
        if (! $defaultPm) {
            return null;
        }

        if (is_string($defaultPm)) {
            try {
                $defaultPm = $this->client()->paymentMethods->retrieve($defaultPm);
            } catch (Throwable $e) {
                throw new PaymentException('Unable to load billing method right now.', $e->getMessage());
            }
        }

        // Link is reusable for both on-session authorization and later off-session payments.
        // Its underlying card details are not exposed as a card PaymentMethod.
        if (($defaultPm->type ?? null) === 'link') {
            return [
                'id' => (string) $defaultPm->id,
                'type' => 'link',
                'brand' => 'link',
                'last4' => null,
                'exp_month' => null,
                'exp_year' => null,
            ];
        }

        if (! $defaultPm || ($defaultPm->type ?? null) !== 'card' || ! $defaultPm->card) {
            return null;
        }

        return [
            'id' => (string) $defaultPm->id,
            'brand' => (string) $defaultPm->card->brand,
            'last4' => (string) $defaultPm->card->last4,
            'exp_month' => (int) $defaultPm->card->exp_month,
            'exp_year' => (int) $defaultPm->card->exp_year,
        ];
    }

    public function createFamilySetupCheckoutSession(User $family, string $successUrl, string $cancelUrl): string
    {
        $account = $this->familyAccount($family);
        $customerId = $this->ensureFamilyCustomer($family);

        if ($this->isBypass()) {
            return str_replace('{CHECKOUT_SESSION_ID}', 'bypass-session-'.$account->id, $successUrl);
        }

        try {
            $session = $this->client()->checkout->sessions->create([
                'mode' => 'setup',
                // Dynamic payment methods require a currency even when no payment is collected.
                'currency' => $this->currency(),
                'customer' => $customerId,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'metadata' => [
                    'family_account_id' => (string) $account->id,
                    'family_user_id' => (string) $account->owner_user_id,
                    'acting_user_id' => (string) $family->id,
                ],
                'setup_intent_data' => [
                    'metadata' => [
                        'family_account_id' => (string) $account->id,
                        'family_user_id' => (string) $account->owner_user_id,
                        'acting_user_id' => (string) $family->id,
                    ],
                ],
            ], $this->requestOptions('billing-setup:account-'.$account->id.':actor-'.$family->id.':'.(string) \Illuminate\Support\Str::uuid()));
        } catch (Throwable $e) {
            throw new PaymentException(
                'Unable to open card setup right now. Please try again.',
                $e->getMessage()
            );
        }

        $url = (string) ($session->url ?? '');
        if ($url === '') {
            throw new PaymentException('Unable to start billing setup right now.');
        }

        return $url;
    }

    public function syncFamilySetupCheckoutSession(User $family, string $sessionId): void
    {
        $account = $this->familyAccount($family);

        if ($sessionId === '') {
            return;
        }

        if ($this->isBypass()) {
            $this->ensureFamilyCustomer($family);

            return;
        }

        try {
            $session = $this->client()->checkout->sessions->retrieve($sessionId, [
                'expand' => ['setup_intent'],
            ]);
        } catch (Throwable $e) {
            throw new PaymentException('Unable to verify billing setup session.', $e->getMessage());
        }

        if ((string) ($session->mode ?? '') !== 'setup') {
            throw new PaymentException('Invalid billing setup session.');
        }

        // Guest links have their own expiry/revocation checks and must never use
        // the ordinary logged-in return path to bypass those checks.
        if (! empty($session->metadata['onboarding_payment_link_id'])) {
            throw new PaymentException('Please use the original payment setup link to check this session.');
        }

        if ((string) ($session->status ?? '') !== 'complete') {
            throw new PaymentException('Card setup is not completed yet.');
        }

        $metadataAccountId = (int) ($session->metadata['family_account_id'] ?? 0);
        $metadataUserId = (int) ($session->metadata['family_user_id'] ?? 0);
        if (($metadataAccountId > 0 && $metadataAccountId !== (int) $account->id)
            || ($metadataAccountId < 1 && $metadataUserId > 0 && $metadataUserId !== (int) $account->owner_user_id)) {
            throw new PaymentException('This billing session does not belong to your account.');
        }

        $customerId = (string) ($session->customer ?? '');
        if ($customerId === '') {
            throw new PaymentException('Billing session did not return a customer.');
        }
        $accountCustomerId = trim((string) $account->stripe_customer_id);
        if ($accountCustomerId !== '' && ! hash_equals($accountCustomerId, $customerId)) {
            throw new PaymentException('This billing session does not belong to your account.');
        }

        if (! $account->stripe_customer_id) {
            $account->forceFill(['stripe_customer_id' => $customerId])->save();
        }
        if (! $account->owner?->stripe_customer_id) {
            $account->owner?->forceFill(['stripe_customer_id' => $customerId])->save();
        }

        $setupIntent = $session->setup_intent;
        if (is_string($setupIntent) && $setupIntent !== '') {
            $setupIntent = $this->client()->setupIntents->retrieve($setupIntent);
        }
        if ((string) ($setupIntent->status ?? '') !== 'succeeded') {
            throw new PaymentException('Card setup is not completed yet.');
        }

        $paymentMethodId = (string) ($setupIntent->payment_method ?? '');
        if ($paymentMethodId === '') {
            throw new PaymentException('No card method was attached during setup.');
        }

        try {
            $this->client()->customers->update($customerId, [
                'invoice_settings' => [
                    'default_payment_method' => $paymentMethodId,
                ],
            ], $this->requestOptions('billing-default-payment:account-'.$account->id.'-session-'.$sessionId));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to finalize card setup.', $e->getMessage());
        }
    }

    public function updateFamilyCustomerOwner(FamilyAccount $account, User $owner): void
    {
        $customerId = trim((string) $account->stripe_customer_id);
        if ($customerId === '' || $this->isBypass()) {
            return;
        }

        try {
            $this->client()->customers->update($customerId, [
                'email' => $owner->email,
                'name' => $owner->name,
                'metadata' => [
                    'family_account_id' => (string) $account->id,
                    'owner_user_id' => (string) $owner->id,
                ],
            ]);
        } catch (Throwable $exception) {
            throw new PaymentException(
                'Unable to transfer billing ownership right now. No account changes were made.',
                $exception->getMessage(),
            );
        }
    }

    /** @return array{id:string,url:string,expires_at:int} */
    public function createGuestFamilySetupCheckoutSession(
        FamilyAccount $account,
        int $linkId,
        int $attempt,
        string $successUrl,
        string $cancelUrl,
        int $expiresAt,
    ): array {
        $owner = $account->owner;
        if (! $owner || $owner->role !== 'family') {
            throw new PaymentException('This family account is unavailable.');
        }
        $customerId = $this->ensureFamilyAccountCustomer($account, $owner);
        $metadata = [
            'family_account_id' => (string) $account->id,
            'family_user_id' => (string) $account->owner_user_id,
            'onboarding_payment_link_id' => (string) $linkId,
        ];

        if ($this->isBypass()) {
            return [
                'id' => 'cs_bypass_onboarding_'.$linkId.'_'.$attempt,
                'url' => $successUrl,
                'expires_at' => $expiresAt,
            ];
        }

        try {
            $session = $this->client()->checkout->sessions->create([
                'mode' => 'setup',
                'currency' => $this->currency(),
                'customer' => $customerId,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'expires_at' => $expiresAt,
                'metadata' => $metadata,
                'setup_intent_data' => [
                    // Checkout defaults to off_session and does not accept usage here.
                    'metadata' => $metadata,
                ],
            ], $this->requestOptions('onboarding-setup:'.$linkId.':'.$attempt));
        } catch (Throwable $exception) {
            throw new PaymentException('Unable to open secure payment setup right now. Please try again.', $exception->getMessage());
        }

        if (! $session->id || ! $session->url) {
            throw new PaymentException('Unable to open secure payment setup right now. Please try again.');
        }

        return ['id' => (string) $session->id, 'url' => (string) $session->url, 'expires_at' => (int) $session->expires_at];
    }

    /** @return array<string,mixed> */
    public function retrieveGuestFamilySetupCheckoutSession(string $sessionId): array
    {
        if ($this->isBypass()) {
            // A development bypass is never evidence that a real card was saved.
            throw new PaymentException('Payment setup cannot be verified while Stripe bypass is enabled.');
        }
        try {
            return $this->client()->checkout->sessions->retrieve($sessionId, [
                'expand' => ['setup_intent.payment_method'],
            ])->toArray();
        } catch (Throwable $exception) {
            throw new PaymentException('Unable to verify payment setup right now.', $exception->getMessage());
        }
    }

    public function setGuestFamilyDefaultPaymentMethod(string $customerId, string $paymentMethodId, string $sessionId): void
    {
        if ($this->isBypass()) {
            return;
        }
        try {
            $this->client()->customers->update($customerId, [
                'invoice_settings' => ['default_payment_method' => $paymentMethodId],
            ], $this->requestOptions('onboarding-default:'.$sessionId));
        } catch (Throwable $exception) {
            throw new PaymentException('Unable to finish saving the payment method right now.', $exception->getMessage());
        }
    }

    /** Prepare the customer's on-session confirmation for future recurring charges. */
    public function prepareRecoveryCardForFuturePayments(string $intentId): array
    {
        if ($this->isBypass()) {
            throw new PaymentException('Saving a card is unavailable in this preview.');
        }
        try {
            $intent = $this->client()->paymentIntents->update($intentId, [
                'setup_future_usage' => 'off_session',
            ], $this->requestOptions('recovery-future-use:'.$intentId));

            return $this->paymentIntentPayload($intent);
        } catch (Throwable $exception) {
            throw new PaymentException('Unable to prepare your card for future care payments. Please try again.', $exception->getMessage());
        }
    }

    /** Verify ownership before making a confirmed recovery method the household default. */
    public function recoveryPaymentMethodSummary(string $customerId, string $methodId): array
    {
        if ($this->isBypass() || $methodId === '') {
            throw new PaymentException('Unable to verify the saved card. Please check payment status again.');
        }
        try {
            $method = $this->client()->paymentMethods->retrieve($methodId)->toArray();
        } catch (Throwable $exception) {
            throw new PaymentException('Unable to verify the saved card. Please check payment status again.', $exception->getMessage());
        }
        if (($method['id'] ?? '') !== $methodId || ($method['customer'] ?? '') !== $customerId
            || ! in_array($method['type'] ?? '', ['card', 'link'], true)
            || (($method['type'] ?? '') === 'card' && ! is_array($method['card'] ?? null))) {
            throw new PaymentException('Unable to verify the saved card. Please contact LoLo.');
        }

        return ['id' => $methodId, 'type' => $method['type'], 'brand' => $method['card']['brand'] ?? 'link',
            'last4' => $method['card']['last4'] ?? null, 'exp_month' => $method['card']['exp_month'] ?? null,
            'exp_year' => $method['card']['exp_year'] ?? null];
    }

    public function setRecoveryDefaultPaymentMethod(string $customerId, string $methodId, string $intentId): void
    {
        if ($this->isBypass()) {
            throw new PaymentException('Saving a card is unavailable in this preview.');
        }
        try {
            $this->client()->customers->update($customerId, [
                'invoice_settings' => ['default_payment_method' => $methodId],
            ], $this->requestOptions('recovery-default:'.$intentId.':'.$methodId));
        } catch (Throwable $exception) {
            throw new PaymentException('Your payment is confirmed, but we could not save your default card yet. Please check payment status again.', $exception->getMessage());
        }
    }

    public function expireGuestFamilySetupCheckoutSession(string $sessionId): void
    {
        if ($this->isBypass() || $sessionId === '') {
            return;
        }
        try {
            $session = $this->client()->checkout->sessions->retrieve($sessionId);
            if ($session->status === 'open') {
                $this->client()->checkout->sessions->expire($sessionId, [], $this->requestOptions('onboarding-expire:'.$sessionId));
            }
        } catch (Throwable $exception) {
            throw new PaymentException('The link is revoked, but Stripe could not close the checkout page. It cannot update the family’s billing method.', $exception->getMessage());
        }
    }

    private function familyAccount(User $family): FamilyAccount
    {
        if ($family->role !== 'family') {
            throw new PaymentException('A family account is required for billing.');
        }

        return app(FamilyAccountContext::class)->account($family);
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveCheckoutSession(string $sessionId): array
    {
        if ($sessionId === '') {
            throw new PaymentException('Missing Stripe checkout session id.');
        }

        if ($this->isBypass()) {
            return [
                'id' => $sessionId,
                'mode' => 'setup',
                'status' => 'complete',
                'customer' => null,
                'metadata' => [],
            ];
        }

        try {
            $session = $this->client()->checkout->sessions->retrieve($sessionId);
        } catch (Throwable $e) {
            throw new PaymentException('Unable to retrieve checkout session.', $e->getMessage());
        }

        return json_decode(json_encode($session), true) ?: [];
    }

    public function ensureCaregiverConnectAccount(CaregiverProfile $profile): string
    {
        if ($this->isBypass()) {
            if (! $profile->stripe_connect_account_id) {
                $profile->forceFill([
                    'stripe_connect_account_id' => 'acct_bypass_'.$profile->id,
                ])->save();
            }

            return (string) $profile->stripe_connect_account_id;
        }

        if ($profile->stripe_connect_account_id) {
            return (string) $profile->stripe_connect_account_id;
        }

        try {
            $account = $this->client()->accounts->create([
                'type' => 'express',
                'country' => 'US',
                'email' => (string) $profile->user->email,
                'business_type' => 'individual',
                'capabilities' => [
                    'card_payments' => ['requested' => true],
                    'transfers' => ['requested' => true],
                ],
                'metadata' => [
                    'caregiver_profile_id' => (string) $profile->id,
                    'user_id' => (string) $profile->user_id,
                ],
            ]);
        } catch (Throwable $e) {
            throw new PaymentException(
                'Unable to initialize caregiver payouts right now.',
                $e->getMessage()
            );
        }

        $profile->forceFill([
            'stripe_connect_account_id' => (string) $account->id,
            'stripe_connect_last_synced_at' => now(),
        ])->save();

        return (string) $account->id;
    }

    public function createConnectOnboardingLink(string $accountId, string $refreshUrl, string $returnUrl): string
    {
        if ($this->isBypass()) {
            return $returnUrl;
        }

        try {
            $link = $this->client()->accountLinks->create([
                'account' => $accountId,
                'refresh_url' => $refreshUrl,
                'return_url' => $returnUrl,
                'type' => 'account_onboarding',
            ], $this->requestOptions(
                'connect-onboarding:'.$accountId.':'.(string) \Illuminate\Support\Str::uuid()
            ));
        } catch (Throwable $e) {
            throw new PaymentException(
                'Unable to open payout onboarding right now.',
                $e->getMessage()
            );
        }

        $url = (string) ($link->url ?? '');
        if ($url === '') {
            throw new PaymentException('Unable to open payout onboarding right now.');
        }

        return $url;
    }

    /**
     * @return array{charges_enabled:bool,payouts_enabled:bool,details_submitted:bool}
     */
    public function syncCaregiverConnectAccount(CaregiverProfile $profile): array
    {
        $accountId = $this->ensureCaregiverConnectAccount($profile);

        if ($this->isBypass()) {
            $profile->forceFill([
                'stripe_connect_account_id' => $accountId,
                'stripe_charges_enabled' => true,
                'stripe_payouts_enabled' => true,
                'stripe_connect_onboarding_completed_at' => $profile->stripe_connect_onboarding_completed_at ?: now(),
                'stripe_connect_last_synced_at' => now(),
            ])->save();

            return [
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'details_submitted' => true,
            ];
        }

        try {
            $account = $this->client()->accounts->retrieve($accountId);
        } catch (Throwable $e) {
            throw new PaymentException('Unable to refresh payout status right now.', $e->getMessage());
        }

        $chargesEnabled = (bool) ($account->charges_enabled ?? false);
        $payoutsEnabled = (bool) ($account->payouts_enabled ?? false);
        $detailsSubmitted = (bool) ($account->details_submitted ?? false);

        $profile->forceFill([
            'stripe_connect_account_id' => $accountId,
            'stripe_charges_enabled' => $chargesEnabled,
            'stripe_payouts_enabled' => $payoutsEnabled,
            'stripe_connect_onboarding_completed_at' => ($chargesEnabled && $payoutsEnabled)
                ? ($profile->stripe_connect_onboarding_completed_at ?: now())
                : null,
            'stripe_connect_last_synced_at' => now(),
        ])->save();

        return [
            'charges_enabled' => $chargesEnabled,
            'payouts_enabled' => $payoutsEnabled,
            'details_submitted' => $detailsSubmitted,
        ];
    }

    /**
     * @return array{
     *   payment_intent_id:string,
     *   status:string,
     *   amount:int,
     *   authorization_expires_at:\Carbon\CarbonInterface|null,
     *   failure_message?:string,
     *   client_secret?:string
     * }
     */
    public function createManualAuthorization(
        CareBooking $booking,
        string $customerId,
        string $paymentMethodId,
        int $amountCents,
        string $currency,
        ?string $idempotencyKey = null,
    ): array {
        $this->assertBookingChargesAllowed($customerId);
        if ($this->isBypass()) {
            return [
                'payment_intent_id' => 'pi_bypass_booking_'.$booking->id,
                'status' => PaymentIntent::STATUS_REQUIRES_CAPTURE,
                'amount' => $amountCents,
                'authorization_expires_at' => now()->addDays(6),
            ];
        }

        if ($amountCents <= 0) {
            throw new PaymentException('Unable to authorize payment for this booking amount.');
        }

        try {
            $intent = $this->client()->paymentIntents->create([
                'amount' => $amountCents,
                'currency' => $currency,
                'customer' => $customerId,
                'payment_method' => $paymentMethodId,
                'capture_method' => 'manual',
                'confirm' => true,
                'off_session' => true,
                'description' => 'LoLo Care booking #'.$booking->id,
                'metadata' => [
                    'care_booking_id' => (string) $booking->id,
                    'care_request_id' => (string) $booking->care_request_id,
                    'family_account_id' => (string) $booking->family_account_id,
                    'family_user_id' => (string) $booking->family_user_id,
                    'acting_user_id' => (string) (auth()->id() ?: $booking->family_user_id),
                    'caregiver_user_id' => (string) $booking->caregiver_user_id,
                ],
            ], $this->requestOptions($idempotencyKey));
        } catch (ApiErrorException $e) {
            $errorIntent = $this->extractPaymentIntentFromError($e->getError());
            if ($errorIntent) {
                $intentStatus = (string) ($errorIntent['status'] ?? '');

                return [
                    'payment_intent_id' => (string) ($errorIntent['id'] ?? ''),
                    'status' => $intentStatus,
                    'amount' => (int) ($errorIntent['amount'] ?? $amountCents),
                    'authorization_expires_at' => $this->captureBeforeFromPaymentIntent($errorIntent),
                    'failure_message' => (string) data_get($errorIntent, 'last_payment_error.message', $e->getMessage()),
                    'client_secret' => (string) ($errorIntent['client_secret'] ?? ''),
                ];
            }

            if ($this->isAuthenticationRequiredError($e)) {
                throw new PaymentException(
                    'Card authentication is required. Confirm or replace your card for this visit, then retry authorization.',
                    $e->getMessage()
                );
            }

            throw new PaymentException(
                'Card authorization failed. Confirm or replace your card for this visit, then retry authorization.',
                $e->getMessage()
            );
        }

        $status = (string) $intent->status;
        if (! in_array($status, [PaymentIntent::STATUS_REQUIRES_CAPTURE, PaymentIntent::STATUS_REQUIRES_ACTION], true)) {
            throw new PaymentException(
                'Card authorization needs action. Confirm or replace your card for this visit, then retry authorization.',
                'Unexpected PaymentIntent status: '.$status
            );
        }

        return [
            'payment_intent_id' => (string) $intent->id,
            'status' => $status,
            'amount' => (int) $intent->amount,
            'authorization_expires_at' => $this->captureBeforeFromPaymentIntent(
                json_decode(json_encode($intent), true) ?: []
            ),
            'client_secret' => (string) ($intent->client_secret ?? ''),
        ];
    }

    /**
     * @return array{
     *   payment_intent_id:string,
     *   client_secret:string,
     *   status:string,
     *   amount:int,
     *   authorization_expires_at:\Carbon\CarbonInterface|null
     * }
     */
    public function createManualAuthorizationIntent(
        CareBooking $booking,
        string $customerId,
        string $paymentMethodId,
        int $amountCents,
        string $currency,
        ?string $idempotencyKey = null,
    ): array {
        $this->assertBookingChargesAllowed($customerId);
        if ($this->isBypass()) {
            return [
                'payment_intent_id' => 'pi_bypass_booking_'.$booking->id,
                'client_secret' => 'pi_bypass_booking_'.$booking->id.'_secret_bypass',
                'status' => PaymentIntent::STATUS_REQUIRES_CAPTURE,
                'amount' => $amountCents,
                'authorization_expires_at' => now()->addDays(6),
            ];
        }

        if ($amountCents <= 0) {
            throw new PaymentException('Unable to authorize payment for this booking amount.');
        }

        try {
            $intent = $this->client()->paymentIntents->create([
                'amount' => $amountCents,
                'currency' => $currency,
                'customer' => $customerId,
                'capture_method' => 'manual',
                'confirmation_method' => 'automatic',
                'payment_method_options' => [
                    'card' => [
                        'request_three_d_secure' => 'automatic',
                    ],
                ],
                'description' => 'LoLo Care booking #'.$booking->id,
                'metadata' => [
                    'care_booking_id' => (string) $booking->id,
                    'care_request_id' => (string) $booking->care_request_id,
                    'family_account_id' => (string) $booking->family_account_id,
                    'family_user_id' => (string) $booking->family_user_id,
                    'acting_user_id' => (string) (auth()->id() ?: $booking->family_user_id),
                    'caregiver_user_id' => (string) $booking->caregiver_user_id,
                ],
            ], $this->requestOptions($idempotencyKey));
        } catch (ApiErrorException $e) {
            throw new PaymentException(
                'Unable to start card authorization. Update your card and try hiring again.',
                $e->getMessage()
            );
        }

        return $this->paymentIntentPayload($intent);
    }

    /**
     * @return array<string, mixed>
     */
    public function createRecoveryBalanceIntent(CareBooking $booking, string $customerId, int $amountCents, string $currency, string $key): array
    {
        $this->assertBookingChargesAllowed($customerId);
        if ($this->isBypass()) {
            throw new PaymentException('Secure payment is unavailable in this preview.');
        }
        try {
            $intent = $this->client()->paymentIntents->create([
                'amount' => $amountCents, 'currency' => $currency, 'customer' => $customerId,
                'capture_method' => 'automatic', 'description' => 'LoLo Care visit balance #'.$booking->id,
                'metadata' => ['care_booking_id' => (string) $booking->id, 'family_account_id' => (string) $booking->family_account_id],
            ], $this->requestOptions($key));
        } catch (ApiErrorException $e) {
            throw new PaymentException('Unable to prepare this payment. Please try again.', $e->getMessage());
        }

        return $this->paymentIntentPayload($intent);
    }

    /** @return array<string, mixed> */
    public function retrieveVisitHoldForReview(string $paymentIntentId): array
    {
        if ($this->isBypass()) {
            throw new PaymentException('Cannot verify an expired hold in preview mode.');
        }

        try {
            // Acacia reports expired holds as "automatic", which alone cannot prove expiry.
            // Request the explicit reason on this read only. Keep all money movement on the SDK default.
            $intent = $this->client()->paymentIntents->retrieve($paymentIntentId, [], [
                'stripe_version' => '2026-04-22.dahlia',
            ]);
        } catch (ApiErrorException $e) {
            throw new PaymentException('Unable to verify the previous card hold right now.', $e->getMessage());
        }

        // The general payload mapper defaults missing amounts to zero. Recovery needs positive evidence.
        if ($intent->amount_received !== 0 || $intent->amount_capturable !== 0) {
            throw new PaymentException('The old payment could not be verified as unpaid. Contact LoLo support.');
        }

        return $this->paymentIntentPayload($intent);
    }

    public function retrievePaymentIntent(string $paymentIntentId): array
    {
        if ($this->isBypass()) {
            return [
                'id' => $paymentIntentId,
                'client_secret' => $paymentIntentId.'_secret_bypass',
                'status' => PaymentIntent::STATUS_REQUIRES_CAPTURE,
                'amount' => 100,
            ];
        }

        try {
            $intent = $this->client()->paymentIntents->retrieve($paymentIntentId, [
                'expand' => [
                    'latest_charge.balance_transaction',
                    'latest_charge.refunds.data.balance_transaction',
                ],
            ]);
        } catch (ApiErrorException $e) {
            throw new PaymentException('Unable to verify card authorization right now.', $e->getMessage());
        }

        return $this->paymentIntentPayload($intent);
    }

    /**
     * @return array{id:string,status:string,amount_received:int,latest_charge_id?:string,balance_transaction_id?:string,processing_fee_cents?:int,fee_finalized?:bool}
     */
    public function capturePaymentIntent(string $paymentIntentId, int $amountToCaptureCents, ?string $idempotencyKey = null): array
    {
        if ($this->isBypass()) {
            return array_merge([
                'id' => $paymentIntentId,
                'status' => PaymentIntent::STATUS_SUCCEEDED,
                'amount_received' => max(0, $amountToCaptureCents),
            ], $this->bypassFinancialDetails($paymentIntentId, $amountToCaptureCents));
        }

        if (config('services.stripe.manual_invoice_only_customers', []) !== []) {
            // A previously authorized intent can outlive a billing-policy change.
            // Read its actual owner before attempting capture; a failed lookup must not charge.
            try {
                $owner = $this->client()->paymentIntents->retrieve($paymentIntentId, []);
            } catch (Throwable $e) {
                throw new PaymentException('Unable to verify the payment owner. No capture was attempted.', $e->getMessage());
            }
            if (! is_string($owner->customer) || $owner->customer === '') {
                throw new PaymentException('This authorization has no verified billing account.');
            }
            $this->assertBookingChargesAllowed($owner->customer);
        }

        try {
            $intent = $this->client()->paymentIntents->capture($paymentIntentId, [
                'amount_to_capture' => max(1, $amountToCaptureCents),
            ], $this->requestOptions($idempotencyKey));
        } catch (Throwable $e) {
            throw new PaymentException(
                'Unable to capture payment right now. Please retry in a moment.',
                $e->getMessage()
            );
        }

        if ((string) $intent->status !== PaymentIntent::STATUS_SUCCEEDED) {
            throw new PaymentException(
                'Payment capture did not complete successfully.',
                'Unexpected capture status: '.(string) $intent->status
            );
        }

        try {
            $intent = $this->client()->paymentIntents->retrieve($paymentIntentId, [
                'expand' => [
                    'latest_charge.balance_transaction',
                    'latest_charge.refunds.data.balance_transaction',
                ],
            ]);
        } catch (Throwable) {
            // Capture already succeeded. The reconciliation worker will finalize fees before transfer.
        }

        return array_merge([
            'id' => (string) $intent->id,
            'status' => (string) $intent->status,
            'amount_received' => (int) $intent->amount_received,
        ], $this->financialDetailsFromPaymentIntent($intent));
    }

    public function cancelPaymentIntent(string $paymentIntentId): void
    {
        if ($paymentIntentId === '') {
            return;
        }

        if ($this->isBypass()) {
            return;
        }

        try {
            $this->client()->paymentIntents->cancel($paymentIntentId, [
                'cancellation_reason' => 'requested_by_customer',
            ], $this->requestOptions('cancel-payment-intent:'.$paymentIntentId));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to cancel the payment authorization.', $e->getMessage());
        }
    }

    /**
     * @param  array<string,string>  $metadata
     * @return array{id:string,status:string}
     */
    public function createShiftTransfer(string $destination, int $amount, string $currency, ?string $source, string $group, array $metadata, string $key): array
    {
        KeriMondayPayout::assertAutomaticTransferAllowed($metadata, $group);
        KeriAdrianPayout::assertAutomaticTransferAllowed($metadata, $group);
        if ($this->isBypass()) {
            return ['id' => 'tr_bypass_'.substr(hash('sha256', $key), 0, 18), 'amount' => $amount, 'currency' => $currency,
                'destination' => $destination, 'source_transaction' => $source];
        }
        try {
            return $this->client()->transfers->create(['destination' => $destination, 'amount' => $amount, 'currency' => $currency,
                'transfer_group' => $group, 'metadata' => $metadata, ...($source ? ['source_transaction' => $source] : [])], $this->requestOptions($key))->toArray();
        } catch (\Stripe\Exception\InvalidRequestException $exception) {
            if (in_array($exception->getStripeCode(), ['balance_insufficient', 'insufficient_funds', 'resource_missing', 'account_invalid'], true)) {
                throw new \App\Exceptions\Payments\DefinitiveTransferFailure('Caregiver payment pending. LoLo funding or payout details need attention.', $exception->getMessage());
            }
            throw new PaymentException('Caregiver payment pending. The transfer will be reconciled before retrying.', $exception->getMessage());
        } catch (\Throwable $exception) {
            throw new PaymentException('Caregiver payment pending. The transfer will be reconciled before retrying.', $exception->getMessage());
        }
    }

    /** Recover receipts even if the local transaction rolled back after Stripe succeeded. */
    public function findBookingShiftTransfers(string $group): array
    {
        if ($this->isBypass()) {
            return [];
        }
        try {
            $receipts = [];
            foreach ($this->client()->transfers->all(['transfer_group' => $group, 'limit' => 100])->autoPagingIterator() as $transfer) {
                if (! empty($transfer->metadata['shift_pay_key'])) {
                    $receipts[] = $transfer->toArray();
                }
            }

            return $receipts;
        } catch (\Throwable $exception) {
            throw new PaymentException('Unable to reconcile earlier shift transfers. Earnings remain pending.', $exception->getMessage());
        }
    }

    public function findShiftTransfer(string $destination, string $fingerprint, int $since): ?array
    {
        if ($this->isBypass()) {
            return null;
        }
        try {
            foreach ($this->client()->transfers->all(['destination' => $destination, 'created' => ['gte' => max(0, $since)], 'limit' => 100])->autoPagingIterator() as $transfer) {
                if (($transfer->metadata['shift_pay_key'] ?? '') === $fingerprint) {
                    return $transfer->toArray();
                }
            }

            return null;
        } catch (\Throwable $exception) {
            throw new PaymentException('Unable to verify an earlier caregiver transfer. Earnings remain pending.', $exception->getMessage());
        }
    }

    public function createTransfer(
        string $destinationAccountId,
        int $amountCents,
        string $currency,
        array $metadata = [],
        ?string $idempotencyKey = null,
    ): array {
        KeriMondayPayout::assertAutomaticTransferAllowed($metadata);
        KeriAdrianPayout::assertAutomaticTransferAllowed($metadata);
        if ($amountCents <= 0) {
            throw new PaymentException('Transfer amount must be greater than zero.');
        }

        if ($this->isBypass()) {
            return [
                'id' => 'tr_bypass_'.uniqid(),
                'status' => 'paid',
            ];
        }

        try {
            $transfer = $this->client()->transfers->create([
                'amount' => $amountCents,
                'currency' => $currency,
                'destination' => $destinationAccountId,
                'metadata' => $metadata,
            ], $this->requestOptions($idempotencyKey));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to transfer caregiver payout right now.', $e->getMessage());
        }

        return [
            'id' => (string) $transfer->id,
            'status' => (string) ($transfer->status ?? 'pending'),
        ];
    }

    /**
     * Create a delivery-gated transfer tied to the exact source charge.
     *
     * @param  array<string,string>  $metadata
     * @return array{id:string,status:string,amount:int,source_transaction:string,transfer_group:string}
     */
    public function createTransferForCharge(
        string $destinationAccountId,
        string $sourceChargeId,
        string $transferGroup,
        int $amountCents,
        string $currency,
        array $metadata = [],
        ?string $idempotencyKey = null,
    ): array {
        KeriMondayPayout::assertAutomaticTransferAllowed($metadata, $transferGroup);
        KeriAdrianPayout::assertAutomaticTransferAllowed($metadata, $transferGroup);
        if ($amountCents <= 0 || $sourceChargeId === '' || $transferGroup === '') {
            throw new PaymentException('Transfer source and amount must be valid.');
        }

        if ($this->isBypass()) {
            $suffix = substr(hash('sha256', (string) ($idempotencyKey ?: $sourceChargeId.'|'.$amountCents)), 0, 18);

            return [
                'id' => 'tr_bypass_'.$suffix,
                'status' => 'paid',
                'amount' => $amountCents,
                'source_transaction' => $sourceChargeId,
                'transfer_group' => $transferGroup,
            ];
        }

        try {
            $transfer = $this->client()->transfers->create([
                'amount' => $amountCents,
                'currency' => $currency,
                'destination' => $destinationAccountId,
                'source_transaction' => $sourceChargeId,
                'transfer_group' => $transferGroup,
                'metadata' => $metadata,
            ], $this->requestOptions($idempotencyKey));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to transfer caregiver earnings right now.', $e->getMessage());
        }

        return [
            'id' => (string) $transfer->id,
            'status' => (string) ($transfer->status ?? 'pending'),
            'amount' => (int) ($transfer->amount ?? $amountCents),
            'source_transaction' => (string) ($transfer->source_transaction ?? $sourceChargeId),
            'transfer_group' => (string) ($transfer->transfer_group ?? $transferGroup),
        ];
    }

    /** A package charge can fund many bookings; inherit its group instead of assigning a booking group. */
    public function createPrepaidTransferForCharge(
        string $destinationAccountId,
        string $sourceChargeId,
        int $amountCents,
        string $currency,
        array $metadata,
        string $idempotencyKey,
    ): array {
        KeriMondayPayout::assertAutomaticTransferAllowed($metadata);
        KeriAdrianPayout::assertAutomaticTransferAllowed($metadata);
        if ($amountCents <= 0 || $sourceChargeId === '' || ($metadata['care_hour_domain'] ?? '') !== 'transfer') {
            throw new PaymentException('Prepaid transfer source and amount must be valid.');
        }
        if ($this->isBypass()) {
            return ['id' => 'tr_bypass_'.substr(hash('sha256', $idempotencyKey), 0, 18), 'status' => 'paid',
                'amount' => $amountCents, 'source_transaction' => $sourceChargeId];
        }
        try {
            $transfer = $this->client()->transfers->create([
                'amount' => $amountCents, 'currency' => $currency, 'destination' => $destinationAccountId,
                'source_transaction' => $sourceChargeId, 'metadata' => $metadata,
            ], $this->requestOptions($idempotencyKey));
        } catch (Throwable $exception) {
            throw new PaymentException('Unable to transfer prepaid caregiver earnings right now.', $exception->getMessage());
        }

        return ['id' => (string) $transfer->id, 'status' => (string) ($transfer->status ?? 'pending'),
            'amount' => (int) $transfer->amount, 'source_transaction' => (string) $transfer->source_transaction];
    }

    /** Prepaid-only recovery: locate the original transfer without creating a replacement. */
    public function findPrepaidTransfer(?string $transferId, string $operationId, string $destination, int $createdAfter): ?array
    {
        if ($this->isBypass()) {
            return null;
        }
        $transfer = null;
        if ($transferId) {
            $transfer = $this->client()->transfers->retrieve($transferId, [])->toArray();
        } else {
            foreach ($this->client()->transfers->all(['destination' => $destination, 'created' => ['gte' => max(0, $createdAfter)], 'limit' => 100])->autoPagingIterator() as $candidate) {
                if (($candidate->metadata['care_hour_domain'] ?? '') === 'transfer'
                    && ($candidate->metadata['care_hour_operation_id'] ?? '') === $operationId) {
                    $transfer = $candidate->toArray();
                    break;
                }
            }
        }
        if ($transfer && data_get($transfer, 'reversals.has_more', false)) {
            $reversals = [];
            foreach ($this->client()->transfers->allReversals($transfer['id'], ['limit' => 100])->autoPagingIterator() as $reversal) {
                $reversals[] = $reversal->toArray();
            }
            $transfer['reversals'] = ['data' => $reversals, 'has_more' => false];
        }

        return $transfer;
    }

    /** Prepaid-only recovery of a reversal whose response or webhook may have been lost. */
    public function findPrepaidTransferReversal(string $transferId, string $operationId, ?string $reversalId = null): ?array
    {
        if ($this->isBypass()) {
            return null;
        }
        if ($reversalId) {
            return $this->client()->transfers->retrieveReversal($transferId, $reversalId, [])->toArray();
        }
        foreach ($this->client()->transfers->allReversals($transferId, ['limit' => 100])->autoPagingIterator() as $reversal) {
            if (($reversal->metadata['care_hour_domain'] ?? '') === 'transfer'
                && ($reversal->metadata['care_hour_operation_id'] ?? '') === $operationId) {
                return $reversal->toArray();
            }
        }

        return null;
    }

    /**
     * @param  array<string,string>  $metadata
     * @return array{id:string,status:string,amount_received:int,latest_charge_id?:string,balance_transaction_id?:string,processing_fee_cents?:int,fee_finalized?:bool}
     */
    public function createAndConfirmCharge(
        CareBooking $booking,
        string $customerId,
        string $paymentMethodId,
        int $amountCents,
        string $currency,
        array $metadata = [],
        ?string $idempotencyKey = null,
    ): array {
        $this->assertBookingChargesAllowed($customerId);
        if ($amountCents <= 0) {
            throw new PaymentException('Invalid additional charge amount.');
        }

        if ($this->isBypass()) {
            $intentId = 'pi_bypass_overage_'.$booking->id.'_'.substr(hash('sha256', (string) ($idempotencyKey ?: $amountCents)), 0, 12);

            return array_merge([
                'id' => $intentId,
                'status' => PaymentIntent::STATUS_SUCCEEDED,
                'amount_received' => $amountCents,
            ], $this->bypassFinancialDetails($intentId, $amountCents));
        }

        try {
            $intent = $this->client()->paymentIntents->create([
                'amount' => $amountCents,
                'currency' => $currency,
                'customer' => $customerId,
                'payment_method' => $paymentMethodId,
                'capture_method' => 'automatic',
                'confirm' => true,
                'off_session' => true,
                'description' => 'LoLo Care overage for booking #'.$booking->id,
                'expand' => ['latest_charge.balance_transaction'],
                'metadata' => array_merge($metadata, [
                    'care_booking_id' => (string) $booking->id,
                    'care_request_id' => (string) $booking->care_request_id,
                    'type' => 'booking_overage',
                ]),
            ], $this->requestOptions($idempotencyKey));
        } catch (ApiErrorException $e) {
            if ($this->isAuthenticationRequiredError($e)) {
                $paymentIntent = $this->extractPaymentIntentFromError($e->getError());

                throw new PaymentActionRequiredException(
                    'An additional authorization is required to complete final charges.',
                    $e->getMessage(),
                    paymentIntentId: is_array($paymentIntent) ? (string) ($paymentIntent['id'] ?? '') : null,
                    clientSecret: is_array($paymentIntent) ? (string) ($paymentIntent['client_secret'] ?? '') : null,
                );
            }

            throw new PaymentException(
                'Unable to collect the additional amount for this shift.',
                $e->getMessage()
            );
        } catch (Throwable $e) {
            throw new PaymentException(
                'Unable to collect the additional amount for this shift.',
                $e->getMessage()
            );
        }

        if ((string) $intent->status !== PaymentIntent::STATUS_SUCCEEDED) {
            throw new PaymentActionRequiredException(
                'Additional charge requires action. Ask the family to re-authorize in Billing.',
                'Unexpected overage status: '.(string) $intent->status,
                paymentIntentId: (string) $intent->id,
                clientSecret: (string) ($intent->client_secret ?? ''),
            );
        }

        if (! is_numeric(data_get(json_decode(json_encode($intent), true) ?: [], 'latest_charge.balance_transaction.fee'))) {
            try {
                $intent = $this->client()->paymentIntents->retrieve((string) $intent->id, [
                    'expand' => ['latest_charge.balance_transaction'],
                ]);
            } catch (Throwable) {
                // The charge succeeded. Fee finalization will be retried before funds are released.
            }
        }

        return array_merge([
            'id' => (string) $intent->id,
            'status' => (string) $intent->status,
            'amount_received' => (int) $intent->amount_received,
        ], $this->financialDetailsFromPaymentIntent($intent));
    }

    /**
     * @return array{id:string,status:string,amount:int}
     */
    public function createRefundForCharge(
        string $chargeId,
        int $amountCents,
        string $reason = 'requested_by_customer',
        array $metadata = [],
        ?string $idempotencyKey = null,
    ): array {
        if ($chargeId === '' || $amountCents <= 0) {
            throw new PaymentException('Invalid refund payload.');
        }

        if ($this->isBypass()) {
            return [
                'id' => 're_bypass_'.substr(hash('sha256', (string) ($idempotencyKey ?: $chargeId.'|'.$amountCents)), 0, 18),
                'status' => 'succeeded',
                'amount' => $amountCents,
            ];
        }

        try {
            $refund = $this->client()->refunds->create([
                'charge' => $chargeId,
                'amount' => $amountCents,
                'reason' => $reason,
                'metadata' => $metadata,
            ], $this->requestOptions($idempotencyKey));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to issue refund right now.', $e->getMessage());
        }

        return [
            'id' => (string) $refund->id,
            'status' => (string) ($refund->status ?? 'pending'),
            'amount' => (int) ($refund->amount ?? $amountCents),
        ];
    }

    /**
     * Resolve the accounting meaning of a Stripe Refund from its balance transaction.
     * Stripe uses type=refund for both customer refunds and pre-Basil partial-capture
     * releases, so reporting_category is the only safe discriminator.
     *
     * @param  array<string, mixed>  $refund
     * @return array{classification:string,reporting_category:string,balance_transaction_id:string,fee_impact_cents:?int}
     */
    public function refundFinancialClassification(array $refund): array
    {
        $refundId = (string) ($refund['id'] ?? '');
        $balanceTransaction = $refund['balance_transaction'] ?? null;

        if (! is_array($balanceTransaction) && ! $this->isBypass() && $refundId !== '') {
            try {
                $retrieved = $this->client()->refunds->retrieve($refundId, [
                    'expand' => ['balance_transaction'],
                ]);
                $payload = json_decode(json_encode($retrieved), true) ?: [];
                $balanceTransaction = $payload['balance_transaction'] ?? $balanceTransaction;
            } catch (Throwable $e) {
                throw new PaymentException('Unable to classify the Stripe refund safely yet.', $e->getMessage());
            }
        }

        if (is_string($balanceTransaction) && $balanceTransaction !== '' && ! $this->isBypass()) {
            try {
                $retrieved = $this->client()->balanceTransactions->retrieve($balanceTransaction, []);
                $balanceTransaction = json_decode(json_encode($retrieved), true) ?: [];
            } catch (Throwable $e) {
                throw new PaymentException('Unable to classify the Stripe refund safely yet.', $e->getMessage());
            }
        }

        $reportingCategory = is_array($balanceTransaction)
            ? (string) ($balanceTransaction['reporting_category'] ?? '')
            : '';
        $classification = match ($reportingCategory) {
            'partial_capture_reversal' => 'authorization_release',
            'refund' => 'customer_refund',
            default => 'unknown',
        };
        $feeImpact = is_array($balanceTransaction) && is_numeric($balanceTransaction['fee'] ?? null)
            ? (int) $balanceTransaction['fee']
            : null;

        return [
            'classification' => $classification,
            'reporting_category' => $reportingCategory,
            'balance_transaction_id' => is_array($balanceTransaction)
                ? (string) ($balanceTransaction['id'] ?? '')
                : (is_string($balanceTransaction) ? $balanceTransaction : ''),
            'fee_impact_cents' => $feeImpact,
        ];
    }

    /**
     * @return array{id:string,status:string,amount_received:int,latest_charge_id?:string,balance_transaction_id?:string,processing_fee_cents?:int,fee_finalized?:bool}
     */
    public function retrievePaymentIntentFinancials(string $paymentIntentId, int $fallbackAmountCents = 0): array
    {
        if ($this->isBypass()) {
            return array_merge([
                'id' => $paymentIntentId,
                'status' => PaymentIntent::STATUS_SUCCEEDED,
                'amount_received' => max(0, $fallbackAmountCents),
            ], $this->bypassFinancialDetails($paymentIntentId, $fallbackAmountCents));
        }

        try {
            $intent = $this->client()->paymentIntents->retrieve($paymentIntentId, [
                'expand' => [
                    'latest_charge.balance_transaction',
                    'latest_charge.refunds.data.balance_transaction',
                ],
            ]);
        } catch (Throwable $e) {
            throw new PaymentException('Unable to finalize payment processing fees right now.', $e->getMessage());
        }

        return array_merge([
            'id' => (string) $intent->id,
            'status' => (string) $intent->status,
            'amount_received' => (int) ($intent->amount_received ?? 0),
        ], $this->financialDetailsFromPaymentIntent($intent));
    }

    /** Complete refund history for prepaid care, without changing legacy card accounting. */
    public function retrieveCareHourPaymentFinancials(string $paymentIntentId, int $fallbackAmountCents = 0): array
    {
        if ($this->isBypass()) {
            return $this->retrievePaymentIntentFinancials($paymentIntentId, $fallbackAmountCents);
        }

        try {
            $intent = $this->client()->paymentIntents->retrieve($paymentIntentId, [
                'expand' => ['latest_charge.balance_transaction', 'latest_charge.refunds.data.balance_transaction',
                    'latest_charge.refunds.data.failure_balance_transaction'],
            ]);
            $payload = $intent->toArray();
            $charge = $payload['latest_charge'] ?? null;
            $refunds = [];
            if (is_array($charge)) {
                $refunds = (array) data_get($charge, 'refunds.data', []);
                if ((bool) data_get($charge, 'refunds.has_more', false)) {
                    $refunds = [];
                    foreach ($this->client()->refunds->all([
                        'charge' => $charge['id'], 'limit' => 100,
                        'expand' => ['data.balance_transaction', 'data.failure_balance_transaction'],
                    ])->autoPagingIterator() as $refund) {
                        $refunds[] = $refund->toArray();
                    }
                }
                // Terminal attempts without a balance transaction moved no funds or fees.
                $refunds = array_values(array_filter($refunds, static fn (array $refund): bool => ! (in_array($refund['status'] ?? '', ['failed', 'canceled'], true)
                        && empty($refund['balance_transaction']) && empty($refund['failure_balance_transaction']))));
                $payload['latest_charge']['refunds'] = ['has_more' => false, 'data' => $refunds];
                $intent = PaymentIntent::constructFrom($payload);
            }
        } catch (Throwable $e) {
            throw new PaymentException('Unable to finalize care-hour processing fees right now.', $e->getMessage());
        }

        $financials = $this->financialDetailsFromPaymentIntent($intent);
        $chargeFee = data_get($charge, 'balance_transaction.fee');
        if (is_numeric($chargeFee)) {
            $retainedFee = (int) $chargeFee;
            foreach ($refunds as $refund) {
                $transaction = $refund['balance_transaction'] ?? null;
                if (! is_array($transaction) || ! is_numeric($transaction['fee'] ?? null)
                    || ! in_array($transaction['reporting_category'] ?? '', ['partial_capture_reversal', 'refund'], true)) {
                    $financials['fee_finalized'] = false;

                    continue;
                }
                $refundFee = (int) $transaction['fee'];
                if (in_array($refund['status'] ?? '', ['failed', 'canceled'], true)) {
                    $failure = $refund['failure_balance_transaction'] ?? null;
                    if (! is_array($failure) || ! is_numeric($failure['fee'] ?? null)
                        || empty($failure['id']) || empty($failure['reporting_category'])) {
                        $financials['fee_finalized'] = false;

                        continue;
                    }
                    // A failed refund can reverse a previously returned processing fee.
                    $refundFee += (int) $failure['fee'];
                    $financials['processing_fee_components'][] = [
                        'balance_transaction_id' => (string) $failure['id'],
                        'reporting_category' => (string) $failure['reporting_category'],
                        'fee_cents' => (int) $failure['fee'],
                    ];
                } elseif (in_array($refund['status'] ?? '', ['pending', 'requires_action'], true)) {
                    $financials['fee_finalized'] = false;
                }
                // Recover payment-processing fees net of actual returns, never extra refund costs.
                $retainedFee += min(0, $refundFee);
            }
            $financials['processing_fee_cents'] = max(0, $retainedFee);
        } else {
            // A refund credit alone cannot establish the original payment-processing fee.
            $financials['fee_finalized'] = false;
        }

        // A charge's raw amount_refunded includes the automatic release after a partial
        // capture. Classify complete provider refund history before reporting cash refunds.
        $cashRefunded = 0;
        $authorizationReleased = 0;
        $refundsFinalized = is_array($charge) && isset($charge['amount_refunded']);
        foreach ($refunds as $refund) {
            if (in_array($refund['status'] ?? '', ['failed', 'canceled'], true)) {
                continue;
            }
            $category = data_get($refund, 'balance_transaction.reporting_category');
            if (($refund['status'] ?? '') !== 'succeeded' || ! isset($refund['amount'])
                || ! in_array($category, ['partial_capture_reversal', 'refund'], true)) {
                $refundsFinalized = false;

                continue;
            }
            if ($category === 'partial_capture_reversal') {
                $authorizationReleased += (int) $refund['amount'];
            } else {
                $cashRefunded += (int) $refund['amount'];
            }
        }
        $refundsFinalized = $refundsFinalized && $cashRefunded + $authorizationReleased === (int) ($charge['amount_refunded'] ?? -1);
        $financials['cash_refunded_cents'] = $refundsFinalized ? $cashRefunded : null;
        $financials['authorization_released_cents'] = $refundsFinalized ? $authorizationReleased : null;
        $financials['refund_financials_finalized'] = $refundsFinalized;

        return array_merge([
            'id' => (string) $intent->id,
            'status' => (string) $intent->status,
            'amount_received' => (int) ($intent->amount_received ?? 0),
        ], $financials);
    }

    /**
     * @param  array<string,string>  $metadata
     * @return array{id:string,status:string,amount:int}
     */
    public function createRefund(
        string $paymentIntentId,
        int $amountCents,
        string $reason = 'requested_by_customer',
        array $metadata = [],
        ?string $idempotencyKey = null,
    ): array {
        if ($paymentIntentId === '' || $amountCents <= 0) {
            throw new PaymentException('Invalid refund payload.');
        }

        if ($this->isBypass()) {
            return [
                'id' => 're_bypass_'.uniqid(),
                'status' => 'succeeded',
                'amount' => $amountCents,
            ];
        }

        try {
            $refund = $this->client()->refunds->create([
                'payment_intent' => $paymentIntentId,
                'amount' => $amountCents,
                'reason' => $reason,
                'metadata' => $metadata,
            ], $this->requestOptions($idempotencyKey));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to issue refund right now.', $e->getMessage());
        }

        $status = (string) ($refund->status ?? '');
        if (! in_array($status, ['succeeded', 'pending'], true)) {
            throw new PaymentException('Refund did not complete successfully.', 'Unexpected refund status: '.$status);
        }

        return [
            'id' => (string) $refund->id,
            'status' => $status,
            'amount' => (int) ($refund->amount ?? $amountCents),
        ];
    }

    /**
     * @param  array<string,string>  $metadata
     * @return array{id:string,status:string,amount:int}
     */
    public function createTransferReversal(
        string $transferId,
        int $amountCents,
        array $metadata = [],
        ?string $idempotencyKey = null,
    ): array {
        KeriMondayPayout::assertAutomaticTransferAllowed($metadata, transferId: $transferId);
        KeriAdrianPayout::assertAutomaticTransferAllowed($metadata, transferId: $transferId);
        if ($transferId === '' || $amountCents <= 0) {
            throw new PaymentException('Invalid transfer reversal payload.');
        }

        if ($this->isBypass()) {
            return [
                'id' => 'trr_bypass_'.substr(hash('sha256', (string) ($idempotencyKey ?: $transferId.'|'.$amountCents)), 0, 18),
                'status' => 'succeeded',
                'amount' => $amountCents,
            ];
        }

        try {
            $reversal = $this->client()->transfers->createReversal($transferId, [
                'amount' => $amountCents,
                'metadata' => $metadata,
            ], $this->requestOptions($idempotencyKey));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to reverse caregiver transfer right now.', $e->getMessage());
        }

        return [
            'id' => (string) $reversal->id,
            // Stripe creates TransferReversal objects synchronously and does not
            // expose a lifecycle status field. A successful API response is final.
            'status' => 'succeeded',
            'amount' => (int) ($reversal->amount ?? $amountCents),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function retrieveTransferReversals(string $transferId): array
    {
        if ($transferId === '') {
            return [];
        }
        if ($this->isBypass()) {
            return [];
        }

        try {
            $reversals = $this->client()->transfers->allReversals($transferId, ['limit' => 100]);

            return array_values(array_filter(
                json_decode(json_encode($reversals->data), true) ?: [],
                static fn ($value): bool => is_array($value),
            ));
        } catch (Throwable $e) {
            throw new PaymentException('Unable to reconcile the Stripe transfer reversal safely yet.', $e->getMessage());
        }
    }

    public function availableBalanceCents(?string $currency = null): int
    {
        if ($this->isBypass()) {
            return PHP_INT_MAX;
        }

        $currency = strtolower((string) ($currency ?: $this->currency()));

        try {
            $balance = $this->client()->balance->retrieve();
        } catch (Throwable $e) {
            throw new PaymentException('Unable to retrieve Stripe available balance.', $e->getMessage());
        }

        $total = 0;
        foreach (($balance->available ?? []) as $bucket) {
            if (strtolower((string) ($bucket->currency ?? '')) === $currency) {
                $total += (int) ($bucket->amount ?? 0);
            }
        }

        return $total;
    }

    public function constructWebhookEvent(string $payload, string $signature): Event
    {
        if ($this->isBypass()) {
            $decoded = json_decode($payload, true);
            if (! is_array($decoded)) {
                throw new RuntimeException('Invalid Stripe webhook JSON.');
            }

            return Event::constructFrom($decoded);
        }

        $secrets = $this->webhookSecrets();
        if ($secrets === []) {
            throw new RuntimeException('STRIPE_WEBHOOK_SECRET is not configured.');
        }

        $lastException = null;
        foreach ($secrets as $secret) {
            try {
                return Webhook::constructEvent($payload, $signature, $secret);
            } catch (Throwable $e) {
                $lastException = $e;
            }
        }

        throw $lastException ?: new RuntimeException('Invalid Stripe webhook signature.');
    }

    private function usesManualInvoicesOnly(string $customerId): bool
    {
        return in_array($customerId, config('services.stripe.manual_invoice_only_customers', []), true);
    }

    private function assertBookingChargesAllowed(string $customerId): void
    {
        if ($this->usesManualInvoicesOnly($customerId)) {
            throw new PaymentException('This family pays by manual invoice. Automatic visit charges are disabled. Contact the care team.');
        }
    }

    private function client(): StripeSdk
    {
        if ($this->client) {
            return $this->client;
        }

        $secret = (string) config('services.stripe.secret');
        if ($secret === '') {
            throw new RuntimeException('STRIPE_SECRET is not configured.');
        }

        $this->client = new StripeSdk($secret);

        return $this->client;
    }

    /**
     * @return list<string>
     */
    private function webhookSecrets(): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', (string) config('services.stripe.webhook_secret', ''))),
            fn (string $secret): bool => $secret !== ''
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function requestOptions(?string $idempotencyKey): array
    {
        if (! $idempotencyKey) {
            return [];
        }

        return ['idempotency_key' => $idempotencyKey];
    }

    private function isAuthenticationRequiredError(ApiErrorException $e): bool
    {
        $stripeCode = (string) $e->getStripeCode();

        return in_array($stripeCode, [
            'authentication_required',
            'payment_intent_authentication_failure',
            'invoice_payment_intent_requires_action',
        ], true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractPaymentIntentFromError(?ErrorObject $error): ?array
    {
        if (! $error || ! isset($error->payment_intent)) {
            return null;
        }

        $paymentIntent = $error->payment_intent;
        if (is_string($paymentIntent) || ! $paymentIntent) {
            return null;
        }

        $decoded = json_decode(json_encode($paymentIntent), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentIntentPayload(PaymentIntent $intent): array
    {
        $payload = json_decode(json_encode($intent), true) ?: [];

        return array_merge([
            'payment_intent_id' => (string) $intent->id,
            'id' => (string) $intent->id,
            'client_secret' => (string) ($intent->client_secret ?? ''),
            'status' => (string) $intent->status,
            'amount' => (int) $intent->amount,
            'amount_capturable' => (int) ($intent->amount_capturable ?? 0),
            'cancellation_reason' => $payload['cancellation_reason'] ?? null,
            'capture_method' => $payload['capture_method'] ?? null,
            'care_booking_id' => (int) data_get($payload, 'metadata.care_booking_id', 0),
            'amount_received' => (int) ($intent->amount_received ?? 0),
            'customer_id' => is_array($payload['customer'] ?? null)
                ? (string) ($payload['customer']['id'] ?? '') : (string) ($payload['customer'] ?? ''),
            'payment_method_id' => is_array($payload['payment_method'] ?? null)
                ? (string) ($payload['payment_method']['id'] ?? '') : (string) ($payload['payment_method'] ?? ''),
            'currency' => (string) ($payload['currency'] ?? ''),
            'setup_future_usage' => $payload['setup_future_usage'] ?? null,
            'livemode' => $payload['livemode'] ?? null,
            'authorization_expires_at' => $this->captureBeforeFromPaymentIntent($payload),
            'last_payment_error' => $payload['last_payment_error'] ?? null,
        ], $this->financialDetailsFromPaymentIntent($intent));
    }

    /**
     * @return array{latest_charge_id?:string,balance_transaction_id?:string,processing_fee_cents?:int,processing_fee_components?:array<int,array<string,mixed>>,fee_finalized:bool}
     */
    private function financialDetailsFromPaymentIntent(PaymentIntent $intent): array
    {
        $payload = json_decode(json_encode($intent), true) ?: [];
        $charge = data_get($payload, 'latest_charge');
        $chargeId = is_array($charge) ? (string) ($charge['id'] ?? '') : (is_string($charge) ? $charge : '');
        $balanceTransaction = is_array($charge) ? ($charge['balance_transaction'] ?? null) : null;
        $balanceTransactionId = is_array($balanceTransaction)
            ? (string) ($balanceTransaction['id'] ?? '')
            : (is_string($balanceTransaction) ? $balanceTransaction : '');
        $fee = is_array($balanceTransaction) && is_numeric($balanceTransaction['fee'] ?? null)
            ? (int) $balanceTransaction['fee']
            : null;
        $components = [];
        if ($fee !== null) {
            $components[] = [
                'balance_transaction_id' => $balanceTransactionId,
                'reporting_category' => (string) ($balanceTransaction['reporting_category'] ?? 'charge'),
                'fee_cents' => $fee,
            ];
        }

        $refundList = is_array($charge) && is_array($charge['refunds'] ?? null)
            ? $charge['refunds']
            : [];
        $partialCaptureReleaseCents = 0;
        $refundFinancialsComplete = ! (bool) ($refundList['has_more'] ?? false);
        foreach ((array) ($refundList['data'] ?? []) as $refund) {
            if (! is_array($refund)) {
                $refundFinancialsComplete = false;

                continue;
            }
            $refundBalanceTransaction = $refund['balance_transaction'] ?? null;
            if (! is_array($refundBalanceTransaction)) {
                $refundFinancialsComplete = false;

                continue;
            }
            $reportingCategory = (string) ($refundBalanceTransaction['reporting_category'] ?? '');
            $refundFee = is_numeric($refundBalanceTransaction['fee'] ?? null)
                ? (int) $refundBalanceTransaction['fee']
                : null;
            if ($reportingCategory === '' || $refundFee === null) {
                $refundFinancialsComplete = false;

                continue;
            }
            if (in_array($reportingCategory, ['partial_capture_reversal', 'refund'], true)) {
                $fee = ($fee ?? 0) + $refundFee;
                $components[] = [
                    'balance_transaction_id' => (string) ($refundBalanceTransaction['id'] ?? ''),
                    'reporting_category' => $reportingCategory,
                    'fee_cents' => $refundFee,
                ];
            }
            if ($reportingCategory === 'partial_capture_reversal') {
                $partialCaptureReleaseCents += abs((int) ($refundBalanceTransaction['amount'] ?? $refund['amount'] ?? 0));
            }
        }

        $authorizedCents = max(0, (int) ($payload['amount'] ?? 0));
        $capturedCents = max(0, (int) ($payload['amount_received'] ?? 0));
        $chargeBalanceCents = is_array($balanceTransaction) && is_numeric($balanceTransaction['amount'] ?? null)
            ? abs((int) $balanceTransaction['amount'])
            : 0;
        $requiresLegacyPartialCaptureAdjustment = $authorizedCents > $capturedCents
            && ($chargeBalanceCents === 0 || $chargeBalanceCents > $capturedCents);
        $expectedReleaseCents = max(0, $chargeBalanceCents - $capturedCents);
        $partialCaptureAdjustmentComplete = ! $requiresLegacyPartialCaptureAdjustment
            || ($refundFinancialsComplete && $partialCaptureReleaseCents >= $expectedReleaseCents);
        $feeFinalized = $fee !== null
            && $chargeId !== ''
            && $refundFinancialsComplete
            && $partialCaptureAdjustmentComplete;

        return array_filter([
            'latest_charge_id' => $chargeId !== '' ? $chargeId : null,
            'balance_transaction_id' => $balanceTransactionId !== '' ? $balanceTransactionId : null,
            'processing_fee_cents' => $fee === null ? null : max(0, $fee),
            'processing_fee_components' => $components,
            'fee_finalized' => $feeFinalized,
        ], static fn ($value): bool => $value !== null);
    }

    /**
     * @return array{latest_charge_id:string,balance_transaction_id:string,processing_fee_cents:int,fee_finalized:bool}
     */
    private function bypassFinancialDetails(string $paymentIntentId, int $amountCents): array
    {
        $safeId = substr(hash('sha256', $paymentIntentId), 0, 24);
        $fee = (int) round(max(0, $amountCents) * max(0, (float) config('services.stripe.bypass_processing_fee_percent', 2.9)) / 100);
        if ($amountCents > 0) {
            $fee += max(0, (int) config('services.stripe.bypass_processing_fee_fixed_cents', 30));
        }

        return [
            'latest_charge_id' => 'ch_bypass_'.$safeId,
            'balance_transaction_id' => 'txn_bypass_'.$safeId,
            'processing_fee_cents' => $fee,
            'fee_finalized' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $paymentIntent
     */
    private function captureBeforeFromPaymentIntent(array $paymentIntent): ?\Carbon\CarbonInterface
    {
        $captureBeforeTs = (int) data_get($paymentIntent, 'charges.data.0.payment_method_details.card.capture_before', 0);

        if ($captureBeforeTs <= 0) {
            return null;
        }

        return now()->setTimestamp($captureBeforeTs);
    }
}
