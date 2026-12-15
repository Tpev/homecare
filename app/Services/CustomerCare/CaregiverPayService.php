<?php

namespace App\Services\CustomerCare;

use App\Models\CareBooking;
use App\Models\CarePricingAgreement;
use App\Models\CareRequest;
use App\Models\ContinuousCoverageShift;
use App\Models\User;
use App\Support\CaregiverCompensation;
use App\Support\MarketplacePricing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CaregiverPayService
{
    public static function amountRules(): array
    {
        return ['nullable', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'numeric', 'gt:0'];
    }

    /** Save the initial offer atomically, before publishing notifications can observe it. */
    public function createRequest(User $actor, CareRequest $request, ?string $amount): CareRequest
    {
        CustomerCareAccess::authorize($actor);
        abort_if($request->exists, 422);
        Validator::make(['caregiver_hourly_rate' => $amount], ['caregiver_hourly_rate' => self::amountRules()])->validate();
        $cents = $amount === null || $amount === '' ? null : (int) round((float) $amount * 100);
        if ($cents !== null) {
            $this->authorize($actor);
        }

        return DB::transaction(function () use ($actor, $request, $cents): CareRequest {
            $request->save();
            if ($cents === null) {
                return $request;
            }
            $before = $this->quote($request);
            $after = $this->quote($request, $cents, true);
            if ($after['caregiver_gross_amount_cents'] > 2147483647) {
                throw ValidationException::withMessages(['caregiver_hourly_rate' => 'This amount exceeds the payment ledger limit for this visit.']);
            }
            $request->forceFill(['caregiver_pay_override_cents' => $cents, 'caregiver_pay_revision' => 1,
                'caregiver_pay_key' => (string) Str::uuid()])->saveQuietly();
            $this->recordChange($actor, $request, $request, $before, $after, $cents, 'Set when creating the request.');

            return $request;
        });
    }

    public function authorize(User $actor): void
    {
        CustomerCareAccess::authorize($actor);
        abort_unless($actor->fresh()?->canAccessCareRequests(), 403);
    }

    /**
     * Gross cents for a page of positions with their current booking loaded.
     * Match quote() for unassigned work in bulk. A recurring position advertises
     * the series rate, independently of incentives on individual visits.
     *
     * @param  Collection<int, CareRequest>  $requests
     * @return array<int, int|null>
     */
    public function hourlyOffers(Collection $requests): array
    {
        $standard = app(MarketplacePricing::class)->caregiverGrossHourlyCents();
        $accountRates = CarePricingAgreement::query()
            ->whereIn('family_account_id', $requests->pluck('family_account_id')->unique())
            ->where('all_caregivers', true)->where('active', true)->whereNull('program')
            ->pluck('caregiver_gross_rate_cents', 'family_account_id');

        $offers = [];
        foreach ($requests as $request) {
            $booking = $request->isRecurring() ? null : $request->booking;
            if ($booking) {
                // Legacy bookings may predate rate snapshots. Current pricing
                // cannot tell us what was agreed when the visit was booked.
                $offers[$request->id] = $booking->caregiver_gross_rate_cents ?? $booking->caregiver_pay_override_cents;

                continue;
            }
            $rate = $request->caregiver_pay_override_cents;
            if ($rate === null && $request->isCareAssistance()) {
                // Posted work retains its agreement even after enrollment ends.
                $agreement = $request->careAssistancePricingAgreement;
                if ($agreement?->family_account_id === $request->family_account_id && $agreement?->program === CarePricingAgreement::CARE_ASSISTANCE) {
                    $rate = $agreement->caregiver_gross_rate_cents;
                }
            } elseif ($rate === null) {
                $rate = $accountRates->get($request->family_account_id, $standard);
            }
            $offers[$request->id] = $rate;
        }

        return $offers;
    }

    public function quote(Model $target, ?int $override = null, bool $preview = false): array
    {
        $pricing = app(MarketplacePricing::class);
        if ($target instanceof CareBooking) {
            $booking = clone $target;
            $standard = $pricing->currentSnapshotAttributes($booking, false);
            if ($preview) {
                $booking->caregiver_gross_rate_cents = $override ?? $standard['caregiver_gross_rate_cents'];
            }
            $minutes = max(1, (int) ($booking->expected_minutes ?: $booking->scheduled_start_at?->diffInMinutes($booking->scheduled_end_at)));
        } elseif ($target instanceof ContinuousCoverageShift) {
            $booking = new CareBooking(['family_account_id' => $target->plan->family_account_id,
                'caregiver_user_id' => $target->assigned_caregiver_user_id ?: 0]);
            $booking->setRelation('carePlan', $target->plan);
            $standard = $pricing->currentSnapshotAttributes($booking, false);
            if (! $preview && $target->assignedCaregiver) {
                return app(\App\Services\ContinuousCoverage\ContinuousCoveragePricingService::class)->quoteForShift($target, $target->assignedCaregiver)
                    + ['standard_rate_cents' => $standard['caregiver_gross_rate_cents']];
            }
            $booking->forceFill($standard);
            $booking->caregiver_gross_rate_cents = ($preview ? $override : $target->caregiver_pay_override_cents) ?? $standard['caregiver_gross_rate_cents'];
            $minutes = max(1, (int) $target->scheduled_minutes);
        } else {
            $booking = new CareBooking(['family_account_id' => $target->family_account_id, 'caregiver_user_id' => 0]);
            $booking->setRelation('careRequest', $target);
            $standard = $pricing->currentSnapshotAttributes($booking, false);
            // An unassigned request has no caregiver id; resolve its family-wide terms explicitly.
            $standard = array_replace($standard, $pricing->agreementForWork($target, 0)?->snapshotAttributes() ?? []);
            $booking->forceFill($standard);
            $booking->caregiver_gross_rate_cents = ($preview ? $override : $target->caregiver_pay_override_cents) ?? $standard['caregiver_gross_rate_cents'];
            $minutes = $target->requested_start_at && $target->requested_end_at
                ? max(1, (int) $target->requested_start_at->diffInMinutes($target->requested_end_at)) : 60;
            if ($target->isRecurring()) {
                $minutes = max(1, (int) collect($target->recurringScheduleSlots())->max(fn ($slot) => \Carbon\Carbon::parse($slot['start_time'])->diffInMinutes(\Carbon\Carbon::parse($slot['end_time']))));
            }
        }

        return $pricing->quoteForCurrentBooking($booking, $minutes) + ['standard_rate_cents' => $standard['caregiver_gross_rate_cents']];
    }

    public function version(Model $target): string
    {
        $target = $target->fresh();

        return hash('sha256', json_encode([$target->getAttributes(), $this->quote($target)], JSON_THROW_ON_ERROR));
    }

    public function save(User $actor, Model $target, ?string $amount, string $version, string $note = ''): Model
    {
        $this->authorize($actor);
        Validator::make(['amount' => $amount, 'note' => $note], [
            'amount' => self::amountRules(), 'note' => 'nullable|string|max:1000',
        ])->validate();
        $cents = $amount === null || $amount === '' ? null : (int) round((float) $amount * 100);
        abort_unless(in_array($target::class, [CareRequest::class, CareBooking::class, ContinuousCoverageShift::class], true), 422);

        return DB::transaction(function () use ($actor, $target, $cents, $version, $note) {
            $target = $target->newQuery()->lockForUpdate()->findOrFail($target->id);
            $this->authorize($actor);
            $this->ensure(hash_equals($this->version($target), $version), 'This shift or its price changed. Close and reopen Caregiver pay to review the latest terms.');
            $before = $this->quote($target);
            $after = $this->quote($target, $cents, true);
            $this->ensure($after['caregiver_gross_amount_cents'] <= 2147483647, 'This amount exceeds the payment ledger limit for this visit.');
            $request = $target instanceof CareRequest ? $target : ($target instanceof CareBooking ? $target->careRequest : null);
            $this->ensure(! $request?->staff_archived_at, 'This request is archived.');
            if ($target instanceof CareBooking) {
                $this->ensure(in_array($target->status, ['scheduled', 'in_progress', 'paused']) && ! $target->replacement_released_at,
                    'Completed, cancelled or settling visits keep their recorded pay.');
                $this->ensure(app(MarketplacePricing::class)->usesCurrentPricing($target), 'This historical booking keeps its original payment terms.');
                $payment = $target->payment()->lockForUpdate()->first();
                $this->ensure(! $target->careHourSettlement()->exists() && (! $payment || (! $payment->amount_captured_cents && ! $payment->transferred_at
                    && ! $payment->operations()->whereIn('type', ['charge', 'earning', 'transfer', 'refund'])->exists())),
                    'Payment settlement has started. This visit keeps its recorded pay.');
                $this->ensure($after['caregiver_gross_rate_cents'] >= $before['caregiver_gross_rate_cents'], 'Accepted caregiver pay cannot be reduced.');
            } elseif ($target instanceof CareRequest) {
                $this->ensure(in_array($target->status, ['draft', 'open']) && ! $target->booking, 'Open the assigned visit to change its caregiver pay.');
                // Freeze old offers before changing the advertised price, including pre-migration offers.
                foreach ([$target->applications()->whereIn('status', ['applied', 'shortlisted']), $target->invitations()->whereIn('status', ['pending', 'accepted'])] as $offers) {
                    foreach ($offers->lockForUpdate()->get() as $offer) {
                        app(CaregiverCompensation::class)->snapshotOffer($offer);
                        $offer->saveQuietly();
                    }
                }
            } else {
                $this->ensure(! $target->care_booking_id, 'Open the assigned visit to change its caregiver pay.');
                $this->ensure($target->scheduled_end_at->isFuture() && ! in_array($target->status, ['completed', 'cancelled']), 'This shift has ended.');
                if ($target->caregiver_accepted_at) {
                    $this->ensure($after['caregiver_gross_rate_cents'] >= $before['caregiver_gross_rate_cents'], 'Accepted caregiver pay cannot be reduced.');
                }
                foreach ($target->offers()->whereIn('status', ['pending', 'accepted'])->whereNull('caregiver_accepted_rate_cents')->lockForUpdate()->get() as $offer) {
                    $quote = app(\App\Services\ContinuousCoverage\ContinuousCoveragePricingService::class)->quoteForShift($target, $offer->caregiver);
                    $offer->forceFill(['caregiver_accepted_rate_cents' => $quote['caregiver_gross_rate_cents'],
                        'caregiver_accepted_fee_policy' => $quote['caregiver_fee_policy'], 'caregiver_pay_revision' => (int) $target->caregiver_pay_revision])->saveQuietly();
                }
            }
            $oldOverride = $target->caregiver_pay_override_cents === null ? null : (int) $target->caregiver_pay_override_cents;
            if ($oldOverride === $cents) {
                return $target;
            }
            $target->forceFill(['caregiver_pay_override_cents' => $cents, 'caregiver_pay_revision' => (int) $target->caregiver_pay_revision + 1,
                'caregiver_pay_key' => $target->caregiver_pay_key ?: (string) Str::uuid()]);
            if ($target instanceof CareBooking) {
                $target->forceFill(['caregiver_gross_rate_cents' => $after['caregiver_gross_rate_cents'],
                    'agreement_snapshot' => array_replace($target->agreement_snapshot ?? [], ['caregiver_compensation' => [
                        'gross_hourly_cents' => $after['caregiver_gross_rate_cents'], 'fee_policy' => $target->caregiver_fee_policy,
                        'currency' => 'usd', 'revision' => $target->caregiver_pay_revision]])]);
            }
            $target->save();
            $this->recordChange($actor, $target, $request, $before, $after, $cents, $note);
            DB::afterCommit(fn () => $this->notify($target));

            return $target->fresh();
        }, 3);
    }

    private function recordChange(User $actor, Model $target, ?CareRequest $request, array $before, array $after, ?int $cents, string $note): void
    {
        DB::table('caregiver_pay_changes')->insert(['caregiver_pay_key' => $target->caregiver_pay_key,
            'target_type' => $target->getMorphClass(), 'target_id' => $target->id, 'actor_user_id' => $actor->id,
            'previous_rate_cents' => $before['caregiver_gross_rate_cents'], 'rate_cents' => $after['caregiver_gross_rate_cents'],
            'override_cents' => $cents, 'revision' => $target->caregiver_pay_revision, 'currency' => 'usd', 'note' => $note ?: null,
            'created_at' => now(), 'updated_at' => now()]);
        if ($request) {
            app(ManagedCareService::class)->audit($actor, $request, 'caregiver_pay_updated', $note ?: null,
                ['target_type' => $target->getMorphClass(), 'target_id' => $target->id, 'rate_cents' => $after['caregiver_gross_rate_cents'],
                    'previous_rate_cents' => $before['caregiver_gross_rate_cents'], 'family_price_unchanged' => true]);
        }
    }

    private function notify(Model $target): void
    {
        $caregivers = $target instanceof CareBooking ? collect([$target->caregiver])
            : ($target instanceof ContinuousCoverageShift ? User::whereIn('id', $target->offers()->whereIn('status', ['pending', 'accepted'])
                ->pluck('caregiver_user_id')->push($target->assigned_caregiver_user_id)->filter())->get()
                : User::whereIn('id', $target->applications()->whereIn('status', ['applied', 'shortlisted'])->pluck('caregiver_user_id')
                    ->merge($target->invitations()->whereIn('status', ['pending', 'accepted'])->pluck('caregiver_user_id')))->get());
        foreach ($caregivers->filter()->unique('id') as $caregiver) {
            $rate = $target instanceof CareRequest
                ? app(MarketplacePricing::class)->caregiverQuoteForRequest($target, $caregiver->id)['caregiver_gross_rate_cents']
                : ($target instanceof ContinuousCoverageShift
                    ? app(\App\Services\ContinuousCoverage\ContinuousCoveragePricingService::class)->quoteForShift($target, $caregiver)['caregiver_gross_rate_cents']
                    : $this->quote($target)['caregiver_gross_rate_cents']);
            app(\App\Services\Notifications\MarketplaceNotificationService::class)->notify(
                recipients: $caregiver, eventKey: \App\Support\MarketplaceEvent::CAREGIVER_PAY_UPDATED,
                title: 'Caregiver pay updated', body: 'Your gross hourly rate for this shift is $'.number_format($rate / 100, 2).'. Your existing processing fee policy still applies.',
                url: $target instanceof ContinuousCoverageShift ? route('caregiver.continuous-coverage.index') : route('care-requests.apply', $target instanceof CareRequest ? $target->id : $target->care_request_id),
                subject: $target, payload: ['caregiver_gross_rate_cents' => $rate],
                dedupeKey: 'caregiver-pay:'.$target->getTable().':'.$target->id.':'.$target->caregiver_pay_revision.':'.$caregiver->id);
        }
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['amount' => $message]);
        }
    }
}
