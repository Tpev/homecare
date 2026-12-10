<?php

namespace App\Support;

use App\Models\CareBooking;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\CareRequestInvitation;
use Illuminate\Database\Eloquent\Model;

/** Caregiver-only terms. Family prices and funding eligibility are never overridden. */
class CaregiverCompensation
{
    public const FAMILY_REQUEST_RATE_CENTS = 2400;

    /** Set the offer once, before invitations or applications can observe the request. */
    public function initializeFamilyRequest(CareRequest $request): void
    {
        if ($request->staff_managed || $request->is_system_generated || $request->care_plan_id
            || $request->caregiver_pay_override_cents !== null || $request->caregiver_pay_key
            || ! $request->created_by_user_id) {
            return;
        }
        $creator = \App\Models\User::find($request->created_by_user_id);
        if ($creator?->role !== 'family' || $creator->isAdministrator()) {
            return;
        }
        $request->forceFill(['caregiver_pay_override_cents' => self::FAMILY_REQUEST_RATE_CENTS,
            'caregiver_pay_revision' => 1, 'caregiver_pay_key' => (string) \Illuminate\Support\Str::uuid()]);
    }

    public function apply(CareBooking $booking, array $standard): array
    {
        $standardRate = (int) $standard['caregiver_gross_rate_cents'];
        $request = $booking->careRequest;
        if (! $request && $booking->carePlan instanceof \App\Models\CarePlan) {
            $source = $booking->carePlan->sourceCareRequest;
            if ($source?->isRecurring()) {
                $request = $source;
            }
        }
        if ($request?->exists && ! array_key_exists('caregiver_pay_override_cents', $request->getAttributes())) {
            $request = $request->fresh();
        }
        $rate = $booking->caregiver_pay_override_cents ?? $request?->caregiver_pay_override_cents;
        $accepted = $booking->care_request_application_id
            ? $booking->application
            : ($request?->exists && $booking->caregiver_user_id ? $request->applications()
                ->where('caregiver_user_id', $booking->caregiver_user_id)
                ->whereIn('status', ['applied', 'shortlisted', 'hired'])->first() : null);
        $invitation = $request?->exists && $booking->caregiver_user_id
            ? $request->invitations()->where('caregiver_user_id', $booking->caregiver_user_id)
                ->whereIn('status', ['pending', 'accepted'])->orderByDesc('caregiver_accepted_rate_cents')->first() : null;
        $standard['caregiver_gross_rate_cents'] = max((int) ($rate ?? $standard['caregiver_gross_rate_cents']),
            (int) $accepted?->caregiver_accepted_rate_cents, (int) $invitation?->caregiver_accepted_rate_cents);
        if ($policy = $accepted?->caregiver_accepted_fee_policy ?: $invitation?->caregiver_accepted_fee_policy) {
            $standard['caregiver_fee_policy'] = $policy;
        }
        if ($booking->caregiver_pay_override_cents !== null || $request?->caregiver_pay_key || $accepted?->caregiver_accepted_rate_cents !== null) {
            $standard['caregiver_pay_override_cents'] = $rate !== null || $standard['caregiver_gross_rate_cents'] !== $standardRate
                ? $standard['caregiver_gross_rate_cents'] : null;
            $standard['caregiver_pay_revision'] = (int) ($booking->caregiver_pay_revision ?: $request?->caregiver_pay_revision);
            $standard['caregiver_pay_key'] = $booking->caregiver_pay_key ?? $request?->caregiver_pay_key;
        }

        return $standard;
    }

    /** Persist the actual offer, not the legacy proposed_rate (which sometimes meant family price). */
    public function snapshotOffer(CareRequestApplication|CareRequestInvitation $offer): void
    {
        if ($offer->caregiver_accepted_rate_cents !== null || ! $offer->care_request_id) {
            return;
        }
        $request = CareRequest::query()->lockForUpdate()->findOrFail($offer->care_request_id);
        $quote = app(MarketplacePricing::class)->caregiverQuoteForRequest($request, (int) $offer->caregiver_user_id);
        $offer->forceFill([
            'caregiver_accepted_rate_cents' => $quote['caregiver_gross_rate_cents'],
            'caregiver_accepted_fee_policy' => $quote['caregiver_fee_policy'],
            'caregiver_pay_revision' => (int) $request->caregiver_pay_revision,
        ]);
    }

    public function copyShiftTerms(Model $from, Model $to): void
    {
        $to->forceFill($from->only(['caregiver_pay_override_cents', 'caregiver_pay_revision', 'caregiver_pay_key']));
    }

    public function inheritRecurringTerms(CareRequest $request, \App\Models\CarePlan $plan): void
    {
        $source = $plan->sourceCareRequest;
        if (! $source?->isRecurring() || $source->caregiver_pay_override_cents === null) {
            return;
        }
        // Each dated visit has independent history; its later incentives never change the series.
        $request->forceFill(['caregiver_pay_override_cents' => $source->caregiver_pay_override_cents,
            'caregiver_pay_revision' => 1, 'caregiver_pay_key' => (string) \Illuminate\Support\Str::uuid()])->saveQuietly();
        $original = \Illuminate\Support\Facades\DB::table('caregiver_pay_changes')
            ->where('caregiver_pay_key', $source->caregiver_pay_key)->orderBy('id')->first();
        if ($original) {
            \Illuminate\Support\Facades\DB::table('caregiver_pay_changes')->insert(array_replace((array) $original, [
                'id' => null, 'caregiver_pay_key' => $request->caregiver_pay_key,
                'target_type' => $request->getMorphClass(), 'target_id' => $request->id,
                'rate_cents' => $request->caregiver_pay_override_cents, 'override_cents' => $request->caregiver_pay_override_cents,
                'revision' => 1, 'note' => 'Starting rate inherited from recurring request #'.$source->id.'.',
                'created_at' => now(), 'updated_at' => now(),
            ]));
        }
    }

    public function restoreRescheduledTerms(CareBooking $booking, \App\Models\CarePlan $plan): void
    {
        if ($booking->plan_visit_kind !== 'regular') {
            return;
        }
        $local = $booking->scheduled_start_at->copy()->setTimezone($plan->timezone);
        $previous = $plan->generatedBookings()->whereKeyNot($booking->id)->whereNotNull('caregiver_pay_key')
            ->whereNull('replacement_released_at')->where('status', 'cancelled')
            ->whereIn('cancellation_reason', ['Schedule changed by the care team.', 'Schedule changed with caregiver approval.'])
            ->whereBetween('scheduled_start_at', [$local->copy()->startOfDay()->setTimezone(config('app.timezone')),
                $local->copy()->endOfDay()->setTimezone(config('app.timezone'))])->latest('id')->first();
        if (! $previous) {
            return;
        }
        $this->copyShiftTerms($previous->careRequest, $booking->careRequest);
        $booking->careRequest->saveQuietly();
        $this->copyShiftTerms($previous, $booking);
        $booking->forceFill($previous->only(['caregiver_gross_rate_cents', 'caregiver_fee_policy']))->saveQuietly();
        $booking->application->forceFill(['caregiver_accepted_rate_cents' => $booking->caregiver_gross_rate_cents,
            'caregiver_accepted_fee_policy' => $booking->caregiver_fee_policy])->saveQuietly();
    }
}
