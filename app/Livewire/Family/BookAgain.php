<?php

namespace App\Livewire\Family;

use App\Models\CareBooking;
use App\Models\CareRecipientProfile;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\CareRequestInvitation;
use App\Models\User;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Services\Notifications\MarketplaceNotificationService;
use App\Support\CaregiverPrelaunch;
use App\Support\FunnelTracker;
use App\Support\MarketplaceEvent;
use App\Support\MarketplacePricing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class BookAgain extends Component
{
    protected const STAFF_WORKSPACE = false;

    #[Locked]
    public CareRequest $sourceRequest;

    #[Locked]
    public int $originalCaregiverId;

    public string $visitDate = '';

    public string $startTime = '';

    public string $durationMinutes = '120';

    public string $message = '';

    public bool $careProfileUpdateAvailable = false;

    public bool $useLatestCareProfile = false;

    public string $careProfileName = '';

    /**
     * @var list<array{label:string,value:string}>
     */
    public array $durationOptions = [];

    protected function familyContextUser(): User
    {
        return auth()->user();
    }

    protected function loadSource(int $careRequest, bool $lock = false): void
    {
        $this->sourceRequest = CareRequest::query()
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->with([
                'family',
                'recipient',
                'thirdPartyContact',
                'tasks',
                'booking' => fn ($query) => $query->when($lock, fn ($query) => $query->lockForUpdate()),
                'applications.caregiver.caregiverProfile',
            ])
            ->findOrFail($careRequest);

        $family = $this->familyContextUser();
        abort_unless($family->role === 'family' && app(FamilyAccountContext::class)->canAccessRecord($family, $this->sourceRequest), 403);
        abort_unless($this->sourceIsEligible(), 404);
    }

    public function mount(int $careRequest): void
    {
        $this->loadSource($careRequest);
        $hiredApplication = $this->hiredApplication();
        $this->originalCaregiverId = (int) $hiredApplication->caregiver_user_id;
        $caregiverName = trim((string) ($hiredApplication?->caregiver?->name ?? 'your caregiver'));

        if ($hiredApplication?->caregiver && ! CaregiverPrelaunch::familyCanProceedWithCaregiver(
            $hiredApplication->caregiver->email,
            $this->sourceRequest,
            (int) $hiredApplication->caregiver_user_id,
        )) {
            abort(404);
        }

        $this->durationOptions = $this->buildDurationOptions();

        $start = $this->defaultNextStart();
        $this->visitDate = $start->toDateString();
        $this->startTime = $start->format('H:i');
        $this->durationMinutes = (string) $this->defaultDurationMinutes();
        $this->message = 'Hi '.$this->firstName($caregiverName).(static::STAFF_WORKSPACE
            ? ', would you be available to help again?'
            : ', we would like to book you again for one more visit.');

        $attachedProfile = $this->sourceRequest->recipient?->careRecipientProfile;
        if ($attachedProfile) {
            $this->careProfileName = $attachedProfile->displayName();
            $this->careProfileUpdateAvailable = $attachedProfile->isReady()
                && (int) $attachedProfile->latest_ready_version_id !== (int) $this->sourceRequest->recipient?->care_recipient_profile_version_id;
        }
    }

    public function sendOneTimeInvite(): void
    {
        $this->sendInvite();
    }

    /** @return array<string, mixed> */
    protected function scheduleAttributes(Carbon $start, Carbon $end): array
    {
        return [
            'request_type' => CareRequest::TYPE_ONE_TIME,
            'requested_start_at' => $start,
            'requested_end_at' => $end,
            'time_expectations' => 'One visit on '.$start->format('M d, Y').' from '.$start->format('g:i A').' to '.$end->format('g:i A').'.',
        ];
    }

    protected function sendInvite(): void
    {
        $this->validate([
            'visitDate' => ['required', 'date', 'after_or_equal:today'],
            'startTime' => ['required', 'date_format:H:i'],
            'durationMinutes' => ['required', 'integer', Rule::in(range(60, 720, 30))],
            'message' => ['nullable', 'string', 'max:1000'],
            'useLatestCareProfile' => ['boolean'],
        ]);

        $start = $this->parseStart();
        if (! $start || $start->lte(now())) {
            throw ValidationException::withMessages([
                'visitDate' => 'Choose a future date and time.',
            ]);
        }

        $schedule = $this->scheduleAttributes($start, $start->copy()->addMinutes((int) $this->durationMinutes));
        $newRequest = DB::transaction(function () use ($schedule): CareRequest {
            $this->loadSource($this->sourceRequest->id, lock: true);
            $application = $this->hiredApplication();
            $caregiver = $application->caregiver;
            abort_unless($caregiver && $caregiver->id === $this->originalCaregiverId
                && (int) $this->sourceRequest->booking->caregiver_user_id === $this->originalCaregiverId, 409);

            if ($caregiver->role !== 'caregiver' || $caregiver->access_revoked_at) {
                throw ValidationException::withMessages(['caregiver' => 'This caregiver is no longer available.']);
            }
            if (! CaregiverPrelaunch::familyCanProceedWithCaregiver($caregiver->email, $this->sourceRequest, $caregiver->id)) {
                throw ValidationException::withMessages(['caregiver' => CaregiverPrelaunch::familyHireMessage()]);
            }

            return $this->createRebooking($application, $schedule);
        }, 3);

        if ($newRequest->wasRecentlyCreated) {
            $this->notifyCaregiver($newRequest);
        }

        $kind = $newRequest->isRecurring() ? 'Weekly' : 'One-time';
        session()->flash('status', $kind.' invite sent to '.$this->hiredApplication()->caregiver->name.'.');
        $this->redirect(route(static::STAFF_WORKSPACE ? 'customer-care.show' : 'family.requests.show', $newRequest->id, false), navigate: true);
    }

    /** Called with the source request and visit locked. */
    protected function createRebooking(CareRequestApplication $hiredApplication, array $schedule): CareRequest
    {
        $source = $this->sourceRequest;
        $family = $this->familyContextUser();
        $ownership = app(FamilyAccountContext::class)->ownershipAttributes($family);
        $recipientName = trim((string) ($source->recipient?->full_name ?? ''));
        $recipientName = $recipientName !== '' ? $recipientName : 'the care recipient';
        $hourlyRate = app(MarketplacePricing::class)->hourlyRateForFamily(
            $family,
            (float) config('marketplace.family_estimate_hourly_rate', 30.00)
        );
        $agreement = app(MarketplacePricing::class)->agreementForPair(
            (int) $ownership['family_account_id'], (int) $hiredApplication->caregiver_user_id,
        );
        if ($agreement) {
            $hourlyRate = $agreement->family_care_rate_cents / 100;
        }

        $newRequest = CareRequest::query()->create([
            ...$ownership,
            ...$schedule,
            'created_by_user_id' => auth()->id(),
            'title' => ($schedule['request_type'] === CareRequest::TYPE_RECURRING ? 'Recurring' : 'One-time').' care for '.$recipientName,
            'additional_info' => $source->additional_info,
            'scope_of_work' => $source->scope_of_work,
            'home_access_notes' => $source->home_access_notes,
            'preferred_response_hours' => $source->preferred_response_hours ?: CareRequestInvitation::SLA_HOURS,
            'status' => CareRequest::STATUS_OPEN,
            'budget_min' => $hourlyRate,
            'budget_max' => $hourlyRate,
            'address_line1' => $source->address_line1,
            'address_line2' => $source->address_line2,
            'city' => $source->city,
            'state' => $source->state,
            'zip' => $source->zip,
            'lat' => $source->lat,
            'lng' => $source->lng,
        ]);

        if ($source->recipient) {
            $recipientAttributes = $source->recipient->only([
                'recipient_is_requester',
                'full_name',
                'date_of_birth',
                'gender',
                'mobility_level',
                'relationship_to_family',
                'care_notes',
                'care_recipient_profile_id',
                'care_recipient_profile_version_id',
            ]);
            if ($this->useLatestCareProfile && $source->recipient->care_recipient_profile_id) {
                $account = app(FamilyAccountContext::class)->account($family);
                $profile = CareRecipientProfile::query()
                    ->forFamilyAccount($account)
                    ->where('status', CareRecipientProfile::STATUS_READY)
                    ->whereNotNull('latest_ready_version_id')
                    ->findOrFail($source->recipient->care_recipient_profile_id);
                $recipientAttributes['care_recipient_profile_version_id'] = $profile->latest_ready_version_id;
            }
            $newRequest->recipient()->create($recipientAttributes);
        }

        if ($source->thirdPartyContact) {
            $newRequest->thirdPartyContact()->create($source->thirdPartyContact->only([
                'full_name',
                'relationship_to_recipient',
                'phone',
                'email',
            ]));
        }

        $taskPayload = $source->tasks
            ->mapWithKeys(fn ($task) => [$task->id => ['task_note' => $task->pivot?->task_note]])
            ->all();
        $newRequest->tasks()->sync($taskPayload);

        app(\App\Services\Screening\CaregiverWorkEligibility::class)->assertUserCanStartNewWork((int) $hiredApplication->caregiver_user_id);
        CareRequestInvitation::query()->create([
            'care_request_id' => $newRequest->id,
            ...$ownership,
            'invited_by_user_id' => auth()->id(),
            'caregiver_user_id' => $hiredApplication->caregiver_user_id,
            'status' => CareRequestInvitation::STATUS_PENDING,
            'message' => trim($this->message) ?: 'We would like to book you again.',
            'expires_at' => CareRequestInvitation::expirationFor($newRequest),
        ]);

        return $newRequest;
    }

    private function notifyCaregiver(CareRequest $newRequest): void
    {
        $invitation = $newRequest->invitations()->latest('id')->first();
        $caregiver = $this->hiredApplication()->caregiver;

        app(MarketplaceNotificationService::class)->notify(
            recipients: $caregiver,
            eventKey: MarketplaceEvent::INVITATION_RECEIVED,
            title: $this->familyContextUser()->name.' wants to book you again',
            body: 'Review the new date, time, location, and care details before you respond.',
            url: route('caregiver.invitations.index'),
            payload: ['care_request_id' => $newRequest->id],
            subject: $invitation,
            dedupeKey: 'book-again-invite:request-'.$newRequest->id.'-caregiver-'.$caregiver->id
        );

        FunnelTracker::track('care_request_book_again_invite_sent', auth()->user(), $newRequest, [
            'source_request_id' => $this->sourceRequest->id,
            'caregiver_user_id' => $caregiver->id,
        ]);
    }

    public function render()
    {
        $hiredApplication = $this->hiredApplication();

        return view('livewire.family.book-again', [
            'staffWorkspace' => static::STAFF_WORKSPACE,
            'hiredApplication' => $hiredApplication,
            'bookAgainQuote' => app(MarketplacePricing::class)->quoteForPair(
                (int) $this->sourceRequest->family_account_id,
                (int) $hiredApplication?->caregiver_user_id,
                max(1, (int) $this->durationMinutes),
            ),
            'caregiverName' => trim((string) ($hiredApplication?->caregiver?->name ?? 'Your caregiver')),
            'caregiverFirstName' => $this->firstName((string) ($hiredApplication?->caregiver?->name ?? 'caregiver')),
        ]);
    }

    protected function sourceIsEligible(): bool
    {
        if ($this->sourceRequest->care_plan_id) {
            return false;
        }

        $booking = $this->sourceRequest->booking;
        $application = $this->hiredApplication();

        return $booking
            && $application?->caregiver
            && (int) $application->caregiver_user_id === (int) $booking->caregiver_user_id
            && in_array((string) $booking->status, [
                CareBooking::STATUS_COMPLETED,
                CareBooking::STATUS_REVIEWED,
            ], true)
            && ($booking->family_confirmed_at || $booking->status === CareBooking::STATUS_REVIEWED);
    }

    private function hiredApplication(): ?CareRequestApplication
    {
        $booking = $this->sourceRequest->booking;
        if ($booking?->care_request_application_id) {
            return $this->sourceRequest->applications->firstWhere('id', $booking->care_request_application_id);
        }

        return $this->sourceRequest->applications->firstWhere('status', CareRequestApplication::STATUS_HIRED);
    }

    private function defaultNextStart(): Carbon
    {
        $reference = $this->sourceRequest->booking?->scheduled_start_at
            ?: $this->sourceRequest->requested_start_at
            ?: now()->addDay()->setTime(9, 0);

        $start = Carbon::parse($reference)->copy()->addWeek();
        while ($start->lte(now())) {
            $start->addWeek();
        }

        return $start;
    }

    private function defaultDurationMinutes(): int
    {
        $booking = $this->sourceRequest->booking;
        $minutes = null;

        if ($booking?->scheduled_start_at && $booking?->scheduled_end_at) {
            $minutes = (int) $booking->scheduled_start_at->diffInMinutes($booking->scheduled_end_at, false);
        }

        if (($minutes ?? 0) <= 0 && (int) ($booking?->worked_minutes ?? 0) > 0) {
            $minutes = (int) $booking->worked_minutes;
        }

        $minutes = max(60, min(720, (int) ($minutes ?: 120)));

        return (int) (round($minutes / 30) * 30);
    }

    /**
     * @return list<array{label:string,value:string}>
     */
    private function buildDurationOptions(): array
    {
        return collect(range(60, 720, 30))
            ->map(fn (int $minutes): array => [
                'value' => (string) $minutes,
                'label' => intdiv($minutes, 60).'h'.($minutes % 60 ? ' '.($minutes % 60).'m' : ''),
            ])
            ->all();
    }

    private function parseStart(): ?Carbon
    {
        try {
            return Carbon::createFromFormat(
                'Y-m-d H:i',
                trim($this->visitDate).' '.trim($this->startTime),
                config('app.timezone')
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function firstName(string $name): string
    {
        $name = trim($name);

        return $name !== '' ? (string) str($name)->before(' ') : 'caregiver';
    }
}
