<?php

namespace App\Support;

use App\Models\CareBooking;
use App\Models\CarePlan;
use App\Models\CarePricingAgreement;
use App\Models\CareRequest;
use App\Models\ContinuousCoveragePlan;
use App\Models\User;

class MarketplacePricing
{
    /**
     * @return array<string, mixed>
     */
    public function currentSnapshotAttributes(?CareBooking $booking = null, bool $includeCaregiverOverride = true): array
    {
        $attributes = [
            'pricing_version' => $this->currentVersion(),
            'family_care_rate_cents' => $this->familyCareHourlyCents(),
            'family_processing_fee_rate_cents' => $this->familyProcessingFeeHourlyCents(),
            'caregiver_gross_rate_cents' => $this->caregiverGrossHourlyCents(),
            'caregiver_fee_policy' => (string) config(
                'marketplace.pricing_v2.caregiver_fee_policy',
                'successful_charge_balance_transaction'
            ),
            'pricing_snapshotted_at' => now(),
        ];

        if ($booking?->family_account_id && $booking->caregiver_user_id) {
            $agreement = $this->agreementForBooking($booking);
            if ($agreement?->appliesToBooking($booking)) {
                $attributes = array_merge($attributes, $agreement->snapshotAttributes());
            }
        }

        return $booking && $includeCaregiverOverride
            ? app(CaregiverCompensation::class)->apply($booking, $attributes)
            : $attributes;
    }

    public function agreementForPair(int $familyAccountId, int $caregiverUserId, bool $includeCareAssistance = true): ?CarePricingAgreement
    {
        return CarePricingAgreement::query()
            ->where('family_account_id', $familyAccountId)
            ->where(fn ($query) => $query->where('all_caregivers', true)->orWhere('caregiver_user_id', $caregiverUserId))
            ->where('active', true)
            ->when(! $includeCareAssistance, fn ($query) => $query->whereNull('program'))
            ->orderByRaw('CASE WHEN all_caregivers = 1 THEN 0 ELSE 1 END')
            ->first();
    }

    public function activeCareAssistance(int $familyAccountId): ?CarePricingAgreement
    {
        return CarePricingAgreement::query()->where('family_account_id', $familyAccountId)
            ->where('program', CarePricingAgreement::CARE_ASSISTANCE)->where('active', true)->first();
    }

    public function agreementForWork(CareRequest|CarePlan|ContinuousCoveragePlan $work, int $caregiverUserId): ?CarePricingAgreement
    {
        if (! $work->exists && ! array_key_exists('care_assistance_pricing_agreement_id', $work->getAttributes())) {
            return $this->agreementForPair((int) $work->family_account_id, $caregiverUserId);
        }
        if ($work->exists && (! array_key_exists('care_assistance_pricing_agreement_id', $work->getAttributes()) || ! $work->family_account_id)) {
            $work = $work->newQuery()->findOrFail($work->id);
        }
        if ($work->care_assistance_pricing_agreement_id) {
            // Ended enrollment still honors the terms of already posted/accepted work.
            return CarePricingAgreement::query()->whereKey($work->care_assistance_pricing_agreement_id)
                ->where('family_account_id', $work->family_account_id)
                ->where('program', CarePricingAgreement::CARE_ASSISTANCE)->firstOrFail();
        }

        return $this->agreementForPair((int) $work->family_account_id, $caregiverUserId, includeCareAssistance: false);
    }

    public function agreementForBooking(CareBooking $booking): ?CarePricingAgreement
    {
        if (($booking->care_request_id || $booking->relationLoaded('careRequest')) && $booking->careRequest) {
            return $this->agreementForWork($booking->careRequest, (int) $booking->caregiver_user_id);
        }
        if (($booking->care_plan_id || $booking->relationLoaded('carePlan')) && $booking->carePlan) {
            return $this->agreementForWork($booking->carePlan, (int) $booking->caregiver_user_id);
        }
        if ($booking->exists && $booking->pricing_agreement_id) {
            $saved = CarePricingAgreement::query()->whereKey($booking->pricing_agreement_id)
                ->where('family_account_id', $booking->family_account_id)->where('program', CarePricingAgreement::CARE_ASSISTANCE)->first();
            if ($saved) {
                return $saved;
            }
        }

        return $this->agreementForPair((int) $booking->family_account_id, (int) $booking->caregiver_user_id, includeCareAssistance: ! $booking->exists);
    }

    public function quoteForRequest(CareRequest $request, int $caregiverUserId, int $workedMinutes): array
    {
        if ($request->exists && ! $request->family_account_id) {
            $request = $request->newQuery()->findOrFail($request->id);
        }
        $booking = new CareBooking(['family_account_id' => $request->family_account_id, 'caregiver_user_id' => $caregiverUserId]);
        $booking->setRelation('careRequest', $request);
        $booking->forceFill($this->currentSnapshotAttributes($booking));

        return $this->quoteForCurrentBooking($booking, $workedMinutes);
    }

    public function quoteForPlan(CarePlan|ContinuousCoveragePlan $plan, int $caregiverUserId, int $workedMinutes): array
    {
        $booking = new CareBooking(['family_account_id' => $plan->family_account_id, 'caregiver_user_id' => $caregiverUserId]);
        $booking->setRelation('carePlan', $plan);
        $booking->forceFill($this->currentSnapshotAttributes($booking));

        return $this->quoteForCurrentBooking($booking, $workedMinutes);
    }

    public function estimateAgreementForFamily(int $familyAccountId): ?CarePricingAgreement
    {
        $agreements = CarePricingAgreement::query()->where('family_account_id', $familyAccountId)
            ->where('active', true)->with('caregiver:id,name')
            ->orderByRaw('CASE WHEN all_caregivers = 1 THEN 0 ELSE 1 END')->limit(2)->get();

        return $agreements->first()?->all_caregivers || $agreements->count() === 1 ? $agreements->first() : null;
    }

    /** The caregiver's earnings are independent of the family's rate or request budget. */
    public function caregiverQuoteForRequest(CareRequest $request, int $caregiverUserId): array
    {
        return $this->quoteForRequest($request, $caregiverUserId, 60);
    }

    public function caregiverRateForBooking(CareBooking $booking): float
    {
        return ($booking->caregiver_gross_rate_cents
            ?? $this->currentSnapshotAttributes($booking)['caregiver_gross_rate_cents']) / 100;
    }

    public function caregiverProcessingFeeCents(CareBooking $booking, int $stripeProcessingFeeCents): int
    {
        return $booking->caregiver_fee_policy === CarePricingAgreement::PLATFORM_PAYS_PROCESSING
            ? 0
            : max(0, $stripeProcessingFeeCents);
    }

    public function hasUnappliedAgreement(CareBooking $booking): bool
    {
        if (! $booking->family_account_id || ! $booking->caregiver_user_id) {
            return false;
        }

        $agreement = $this->agreementForBooking($booking);
        if (! $agreement?->appliesToBooking($booking)) {
            return false;
        }
        if ($agreement->all_caregivers || $agreement->program === CarePricingAgreement::CARE_ASSISTANCE) {
            $expected = $agreement->snapshotAttributes();
            if ($booking->caregiver_pay_key || $booking->caregiver_pay_override_cents !== null) {
                unset($expected['caregiver_gross_rate_cents']);
            }

            return $booking->only(array_keys($expected)) != $expected;
        }

        return ! $booking->pricing_agreement_id;
    }

    /** @return array<string, mixed> */
    public function quoteForPair(int $familyAccountId, int $caregiverUserId, int $workedMinutes): array
    {
        $booking = new CareBooking([
            'family_account_id' => $familyAccountId,
            'caregiver_user_id' => $caregiverUserId,
        ]);
        $booking->forceFill($this->currentSnapshotAttributes($booking));

        return $this->quoteForCurrentBooking($booking, $workedMinutes);
    }

    public function currentPricingEnabled(): bool
    {
        return (bool) config('marketplace.pricing_v2.enabled', true);
    }

    public function currentVersion(): string
    {
        return (string) config('marketplace.pricing_v2.version', '2026-08-v2');
    }

    public function familyCareHourlyCents(): int
    {
        return max(0, (int) config('marketplace.pricing_v2.family_care_hourly_cents', 3000));
    }

    public function familyProcessingFeeHourlyCents(): int
    {
        return max(0, (int) config('marketplace.pricing_v2.family_processing_fee_hourly_cents', 100));
    }

    public function caregiverGrossHourlyCents(): int
    {
        return max(0, (int) config('marketplace.pricing_v2.caregiver_gross_hourly_cents', 2700));
    }

    public function usesCurrentPricing(CareBooking $booking): bool
    {
        return (string) $booking->pricing_version === $this->currentVersion()
            || ($booking->caregiver_pay_key && filled($booking->pricing_version))
            || ($booking->pricing_agreement_id && filled($booking->pricing_version));
    }

    public function ensureCurrentSnapshot(CareBooking $booking): CareBooking
    {
        if ($this->usesCurrentPricing($booking)) {
            return $booking;
        }

        if (! $this->currentPricingEnabled()) {
            return $booking;
        }

        $booking->forceFill($this->currentSnapshotAttributes($booking))->saveQuietly();

        return $booking->refresh();
    }

    /**
     * @return array{
     *   pricing_version:string,worked_minutes:int,hourly_rate:float,subtotal_cents:int,
     *   platform_fee_percent:float,platform_fee_cents:int,total_charge_cents:int,
     *   caregiver_amount_cents:int,family_care_rate_cents:int,
     *   family_processing_fee_rate_cents:int,caregiver_gross_rate_cents:int,
     *   family_care_amount_cents:int,family_processing_fee_cents:int,
     *   caregiver_gross_amount_cents:int,stripe_processing_fee_cents:int
     * }
     */
    public function currentQuoteForMinutes(int $workedMinutes, int $stripeProcessingFeeCents = 0): array
    {
        $workedMinutes = max(1, $workedMinutes);
        $familyCare = $this->prorateHourlyCents($this->familyCareHourlyCents(), $workedMinutes);
        $familyProcessingFee = $this->prorateHourlyCents($this->familyProcessingFeeHourlyCents(), $workedMinutes);
        $caregiverGross = $this->prorateHourlyCents($this->caregiverGrossHourlyCents(), $workedMinutes);
        $stripeProcessingFeeCents = max(0, $stripeProcessingFeeCents);
        $total = $familyCare + $familyProcessingFee;
        $platformMargin = max(0, $total - $caregiverGross);

        return [
            'pricing_version' => $this->currentVersion(),
            'worked_minutes' => $workedMinutes,
            'hourly_rate' => $this->familyCareHourlyCents() / 100,
            'subtotal_cents' => $familyCare,
            'platform_fee_percent' => 0.0,
            'platform_fee_cents' => $platformMargin,
            'total_charge_cents' => $total,
            'caregiver_amount_cents' => max(0, $caregiverGross - $stripeProcessingFeeCents),
            'family_care_rate_cents' => $this->familyCareHourlyCents(),
            'family_processing_fee_rate_cents' => $this->familyProcessingFeeHourlyCents(),
            'caregiver_gross_rate_cents' => $this->caregiverGrossHourlyCents(),
            'family_care_amount_cents' => $familyCare,
            'family_processing_fee_cents' => $familyProcessingFee,
            'caregiver_gross_amount_cents' => $caregiverGross,
            'stripe_processing_fee_cents' => $stripeProcessingFeeCents,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function quoteForCurrentBooking(CareBooking $booking, int $workedMinutes, int $stripeProcessingFeeCents = 0): array
    {
        $workedMinutes = max(1, $workedMinutes);
        $familyCareRate = max(0, (int) ($booking->family_care_rate_cents ?? $this->familyCareHourlyCents()));
        $familyFeeRate = max(0, (int) ($booking->family_processing_fee_rate_cents ?? $this->familyProcessingFeeHourlyCents()));
        $caregiverGrossRate = max(0, (int) ($booking->caregiver_gross_rate_cents ?? $this->caregiverGrossHourlyCents()));
        $familyMinutes = $workedMinutes;
        if ($workedMinutes === \App\Services\Payments\LynVisitCredit::MINUTES
            && \App\Services\Payments\LynVisitCredit::receipt($booking)) {
            $familyMinutes -= 60;
        }
        $familyCare = $this->prorateHourlyCents($familyCareRate, $familyMinutes);
        $familyFee = $this->prorateHourlyCents($familyFeeRate, $familyMinutes);
        $caregiverGross = $this->prorateHourlyCents($caregiverGrossRate, $workedMinutes);
        $total = $familyCare + $familyFee;
        $stripeProcessingFeeCents = max(0, $stripeProcessingFeeCents);

        return [
            'pricing_version' => (string) ($booking->pricing_version ?: $this->currentVersion()),
            'pricing_agreement_id' => $booking->pricing_agreement_id,
            'caregiver_fee_policy' => $booking->caregiver_fee_policy,
            'worked_minutes' => $workedMinutes,
            ...($familyMinutes < $workedMinutes ? ['complimentary_minutes' => $workedMinutes - $familyMinutes] : []),
            'hourly_rate' => $familyCareRate / 100,
            'subtotal_cents' => $familyCare,
            'platform_fee_percent' => 0.0,
            'platform_fee_cents' => max(0, $total - $caregiverGross),
            'platform_margin_cents' => $total - max(0, $caregiverGross - $this->caregiverProcessingFeeCents($booking, $stripeProcessingFeeCents)) - $stripeProcessingFeeCents,
            'platform_contribution_cents' => max(0, max(0, $caregiverGross - $this->caregiverProcessingFeeCents($booking, $stripeProcessingFeeCents)) + $stripeProcessingFeeCents - $total),
            'total_charge_cents' => $total,
            'caregiver_amount_cents' => max(0, $caregiverGross - $this->caregiverProcessingFeeCents($booking, $stripeProcessingFeeCents)),
            'caregiver_processing_fee_cents' => $this->caregiverProcessingFeeCents($booking, $stripeProcessingFeeCents),
            'family_care_rate_cents' => $familyCareRate,
            'family_processing_fee_rate_cents' => $familyFeeRate,
            'caregiver_gross_rate_cents' => $caregiverGrossRate,
            'family_care_amount_cents' => $familyCare,
            'family_processing_fee_cents' => $familyFee,
            'caregiver_gross_amount_cents' => $caregiverGross,
            'stripe_processing_fee_cents' => $stripeProcessingFeeCents,
        ];
    }

    public function prorateHourlyCents(int $hourlyCents, int $minutes): int
    {
        return (int) round((max(0, $hourlyCents) * max(0, $minutes)) / 60, 0, PHP_ROUND_HALF_UP);
    }

    /**
     * @return array<string, array{label:string,rate:float}>
     */
    public function tiers(): array
    {
        /** @var array<string, array{label:string,rate:float}> $tiers */
        $tiers = config('marketplace.pricing_tiers', []);

        return $tiers;
    }

    public function defaultTier(): string
    {
        $default = (string) config('marketplace.default_pricing_tier', 'standard');

        if (array_key_exists($default, $this->tiers())) {
            return $default;
        }

        return array_key_first($this->tiers()) ?? 'standard';
    }

    public function normalizeTier(?string $tier): string
    {
        $tier = (string) $tier;

        if ($tier !== '' && array_key_exists($tier, $this->tiers())) {
            return $tier;
        }

        return $this->defaultTier();
    }

    public function rateForTier(?string $tier): float
    {
        $tier = $this->normalizeTier($tier);
        $rate = data_get($this->tiers(), $tier.'.rate');

        return is_numeric($rate) ? (float) $rate : 30.00;
    }

    public function labelForTier(?string $tier): string
    {
        $tier = $this->normalizeTier($tier);

        return (string) data_get($this->tiers(), $tier.'.label', ucfirst($tier));
    }

    /**
     * @return array<string, mixed>
     */
    public function familyPricingOverrideForEmail(?string $email): array
    {
        $email = strtolower(trim((string) $email));
        if ($email === '') {
            return [];
        }

        $overrides = config('marketplace.family_pricing_overrides', []);
        if (! is_array($overrides)) {
            return [];
        }

        foreach ($overrides as $configuredEmail => $override) {
            if (
                strtolower(trim((string) $configuredEmail)) === $email
                && is_array($override)
            ) {
                return $override;
            }
        }

        return [];
    }

    public function hourlyRateForFamilyEmail(?string $email, float $fallback): float
    {
        $overrideRate = data_get($this->familyPricingOverrideForEmail($email), 'hourly_rate');

        if (is_numeric($overrideRate) && (float) $overrideRate > 0) {
            return round((float) $overrideRate, 2);
        }

        return round(max(0, $fallback), 2);
    }

    public function hourlyRateForFamily(?User $family, float $fallback): float
    {
        if ($family?->role === 'family') {
            $familyId = app(\App\Services\FamilyAccounts\FamilyAccountContext::class)->membershipFor($family, false)?->family_account_id;
            if ($familyId && ($agreement = $this->activeCareAssistance((int) $familyId))) {
                return $agreement->family_care_rate_cents / 100;
            }
        }

        return $this->hourlyRateForFamilyEmail($family?->email, $fallback);
    }

    public function hourlyRateForRequest(CareRequest $request, float $fallback): float
    {
        $agreement = $this->agreementForWork($request, 0);

        return $agreement ? $agreement->family_care_rate_cents / 100 : $this->hourlyRateForFamilyEmail($request->family?->email, $fallback);
    }

    public function hourlyRateForBooking(CareBooking $booking, float $fallback): float
    {
        return $booking->family_care_rate_cents !== null ? $booking->family_care_rate_cents / 100
            : ($booking->careRequest ? $this->hourlyRateForRequest($booking->careRequest, $fallback) : $this->hourlyRateForFamilyEmail($booking->family?->email, $fallback));
    }

    public function platformFeePercentForFamilyEmail(?string $email, float $fallback): float
    {
        $override = $this->familyPricingOverrideForEmail($email);

        if (array_key_exists('platform_fee_percent', $override)) {
            return max(0, (float) $override['platform_fee_percent']);
        }

        return max(0, $fallback);
    }

    public function platformFeePercentForFamily(?User $family, float $fallback): float
    {
        return $this->platformFeePercentForFamilyEmail($family?->email, $fallback);
    }

    public function platformFeePercentForBooking(CareBooking $booking, float $fallback): float
    {
        return $this->platformFeePercentForFamily($booking->family, $fallback);
    }
}
