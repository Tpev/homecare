<?php

namespace App\Livewire\CustomerCare;

use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\User;
use App\Services\CustomerCare\CustomerCareAccess;
use App\Services\CustomerCare\ManagedCareService;
use App\Support\WeeklySchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;

#[Layout('layouts.app')]
class BookAgain extends \App\Livewire\Family\BookAgain
{
    protected const STAFF_WORKSPACE = true;

    #[Locked]
    public string $requestKey;

    #[Locked]
    public int $sourceBookingId;

    #[Locked]
    public int $sourceAccountId;

    public bool $weekly = false;

    public array $weekdays = [];

    public string $endsOn = '';

    public function mount(int $careRequest): void
    {
        parent::mount($careRequest);
        $this->requestKey = (string) Str::uuid();
        $this->sourceBookingId = $this->sourceRequest->booking->id;
        $this->sourceAccountId = (int) $this->sourceRequest->family_account_id;
    }

    public function hydrate(): void
    {
        $this->loadSource($this->sourceRequest->id);
    }

    protected function familyContextUser(): User
    {
        CustomerCareAccess::authorize(auth()->user());
        $source = $this->sourceRequest;
        abort_unless($source->staff_managed && ! $source->staff_archived_at
            && $source->family?->role === 'family' && ! $source->family->access_revoked_at, 403);
        if (isset($this->sourceAccountId)) {
            abort_unless((int) $source->family_account_id === $this->sourceAccountId, 403);
        }

        return $source->family;
    }

    protected function sourceIsEligible(): bool
    {
        $booking = $this->sourceRequest->booking;

        return parent::sourceIsEligible()
            && $booking->family_confirmed_at && $booking->dispute_status !== 'open'
            && (int) $booking->family_account_id === (int) $this->sourceRequest->family_account_id
            && (int) $booking->family_user_id === (int) $this->sourceRequest->family_user_id
            && (! isset($this->sourceBookingId) || ($booking->id === $this->sourceBookingId
                && (int) $booking->caregiver_user_id === $this->originalCaregiverId));
    }

    public function updatedWeekly(): void
    {
        $this->resetValidation();
        $this->updatedVisitDate();
    }

    public function updatedVisitDate(): void
    {
        if ($this->weekly && count($this->weekdays) <= 1 && Carbon::canBeCreatedFromFormat($this->visitDate, 'Y-m-d')) {
            $this->weekdays = [(string) Carbon::createFromFormat('Y-m-d', $this->visitDate)->dayOfWeek];
        }
    }

    public function sendOneTimeInvite(): void
    {
        $this->validate(['weekly' => ['declined']]);
        $this->sendInvite();
    }

    public function sendWeeklyInvite(): void
    {
        $this->validate(['weekly' => ['accepted']]);
        $this->sendInvite();
    }

    protected function scheduleAttributes(Carbon $start, Carbon $end): array
    {
        if (! $this->weekly) {
            return parent::scheduleAttributes($start, $end);
        }

        $this->validate([
            'weekdays' => ['required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'distinct', 'between:0,6'],
            'endsOn' => ['nullable', 'date_format:Y-m-d', 'after:visitDate'],
        ]);
        if (! $end->isSameDay($start) || $end->format('H:i') <= $start->format('H:i')) {
            throw ValidationException::withMessages(['durationMinutes' => 'Weekly visits must end later on the same day.']);
        }

        $slots = WeeklySchedule::normalize(null, $this->weekdays, $start->format('H:i'), $end->format('H:i'));
        if (! WeeklySchedule::forDay($slots, $start->dayOfWeek)) {
            throw ValidationException::withMessages(['weekdays' => 'Include the weekday of the first visit.']);
        }

        return [
            'request_type' => CareRequest::TYPE_RECURRING,
            'recurring_days' => WeeklySchedule::days($slots),
            'recurring_schedule' => $slots,
            'recurring_start_time' => $start->format('H:i'),
            'recurring_end_time' => $end->format('H:i'),
            'recurring_starts_on' => $start->toDateString(),
            'recurring_ends_on' => $this->endsOn ?: null,
            'time_expectations' => WeeklySchedule::label($slots),
        ];
    }

    protected function createRebooking(CareRequestApplication $hiredApplication, array $schedule): CareRequest
    {
        // A retry of this form must return the original request without a second invitation.
        $existing = CareRequest::where('staff_request_key', $this->requestKey)->lockForUpdate()->first();
        if ($existing) {
            abort_unless($existing->staff_managed && (int) $existing->family_account_id === $this->sourceAccountId, 409);

            return $existing;
        }

        $request = parent::createRebooking($hiredApplication, $schedule + [
            'staff_managed' => true,
            'is_private' => true,
            'staff_request_key' => $this->requestKey,
        ]);
        app(ManagedCareService::class)->audit(auth()->user(), $request, 'caregiver_rebooked', metadata: [
            'source_request_id' => $this->sourceRequest->id,
            'source_booking_id' => $this->sourceBookingId,
            'caregiver_user_id' => $this->originalCaregiverId,
            'request_type' => $request->request_type,
        ]);

        return $request;
    }
}
