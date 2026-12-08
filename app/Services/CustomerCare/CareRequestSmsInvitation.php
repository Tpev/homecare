<?php

namespace App\Services\CustomerCare;

use App\Models\CarePricingAgreement;
use App\Models\CareRequest;
use App\Models\User;
use App\Services\Messaging\TwilioSmsClient;
use App\Support\MarketplacePricing;
use App\Support\WeeklySchedule;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CareRequestSmsInvitation
{
    public function request(User $actor, int $requestId): CareRequest
    {
        CustomerCareAccess::authorize($actor);
        $request = CareRequest::findOrFail($requestId);
        abort_unless($request->staff_managed && ! $request->staff_archived_at, 403);

        return $request;
    }

    /** Build the text and a fingerprint of exactly the details reviewed by staff. */
    public function preview(User $actor, int $requestId, int $caregiverId): array
    {
        $request = $this->request($actor, $requestId);
        if ($request->status !== CareRequest::STATUS_OPEN || ! $request->isAcceptingApplications()
            || ($request->isRecurring() && $request->recurring_ends_on?->lt(today()))
            || $request->applications()->where('status', 'hired')->exists()) {
            $this->stop('This request is no longer accepting caregivers.');
        }

        $caregiver = User::with('caregiverProfile')->findOrFail($caregiverId);
        if ($caregiver->role !== 'caregiver' || $caregiver->access_revoked_at
            || ! $caregiver->caregiverProfile?->isReadyForInvitation()
            || ! $caregiver->caregiverProfile->is_accepting_new_clients) {
            $this->stop('This caregiver is currently unavailable for new invitations.');
        }
        $phone = TwilioSmsClient::validPhone($caregiver->phone);
        if (! $phone) {
            $this->stop('Add a valid phone number to this caregiver before sending an SMS invitation.');
        }
        if (! $caregiver->sms_opt_in
            || ($caregiver->sms_opt_in_phone && TwilioSmsClient::validPhone($caregiver->sms_opt_in_phone) !== $phone)
            || app(CareRosterEvidence::class)->optedOut($caregiver)) {
            $this->stop('This caregiver does not have current SMS consent for this number.');
        }

        // Existing shifts deliberately do not restrict this informational outreach.
        if ($request->isRecurring()) {
            $slots = $request->recurringScheduleSlots();
            $minutes = array_sum(array_map(WeeklySchedule::durationMinutes(...), $slots));
            $schedule = str_replace([' · ', '–'], [' ', '-'], WeeklySchedule::label($slots));
            $start = $request->recurring_starts_on?->format('M j, Y') ?? 'To be confirmed';
            if ($request->recurring_starts_on?->lt(today())) {
                $start .= ' (ongoing care)';
            }
            $end = $request->recurring_ends_on ? "\nThrough: ".$request->recurring_ends_on->format('M j, Y') : '';
        } else {
            $startsAt = $request->requested_start_at;
            $endsAt = $request->requested_end_at;
            if (! $startsAt || ! $endsAt || $startsAt->isPast() || $endsAt->lte($startsAt)) {
                $this->stop('Update the request with a future start and end time before sending an SMS invitation.');
            }
            $minutes = (int) $startsAt->diffInMinutes($endsAt);
            $schedule = $startsAt->format('D, M j, g:i A').' - '.$endsAt->format($startsAt->isSameDay($endsAt) ? 'g:i A' : 'D, M j, g:i A');
            $start = $startsAt->format('M j, Y');
            $end = '';
        }
        if ($minutes <= 0) {
            $this->stop('Add the requested days and hours before sending an SMS invitation.');
        }

        $hours = rtrim(rtrim(number_format($minutes / 60, 2, '.', ''), '0'), '.');
        $quote = app(MarketplacePricing::class)->quoteForRequest($request, $caregiverId, $minutes);
        $rate = '$'.number_format($quote['caregiver_gross_rate_cents'] / 100, 2);
        $earnings = '$'.number_format($quote['caregiver_gross_amount_cents'] / 100, 2);
        $period = $request->isRecurring() ? '/week' : ' for this visit';
        $feeNote = $quote['caregiver_fee_policy'] === CarePricingAgreement::PLATFORM_PAYS_PROCESSING
            ? 'LoLo covers payment processing costs.' : 'Before payment processing costs.';
        $tasks = $request->tasks()->orderBy('care_tasks.name')->pluck('care_tasks.name')->implode(', ');
        $tasks = $tasks ?: 'To be confirmed with the family';
        $location = collect([$request->city, $request->state])->filter()->implode(', ') ?: 'Location to be confirmed';
        $kind = $request->isRecurring() ? 'recurring care' : 'care';
        $firstName = Str::before(trim($caregiver->name), ' ');
        $timezone = match (config('app.timezone')) {
            'America/New_York', 'US/Eastern' => 'Eastern Time',
            'America/Chicago', 'US/Central' => 'Central Time',
            'America/Denver', 'US/Mountain' => 'Mountain Time',
            'America/Los_Angeles', 'US/Pacific' => 'Pacific Time',
            default => str_replace('_', ' ', config('app.timezone')),
        };
        $body = "Hi {$firstName}, this is the LoLo team! We have a {$kind} opportunity in {$location}:\n\n"
            ."Schedule: {$schedule} ({$hours} hours".($request->isRecurring() ? '/week' : '').")\n"
            ."Times: {$timezone}\nStart date: {$start}{$end}\nTasks: {$tasks}\n"
            ."Pay: {$rate}/hour - estimated {$earnings}{$period}. {$feeNote}\n\n"
            .'Interested and available? Reply YES if interested, or NO if this opportunity does not work for you.';

        return ['name' => $caregiver->name, 'phone' => $phone, 'body' => $body,
            'fingerprint' => hash('sha256', json_encode([$requestId, $caregiverId, $phone, $body], JSON_THROW_ON_ERROR))];
    }

    private function stop(string $message): never
    {
        throw ValidationException::withMessages(['smsBody' => $message]);
    }
}
