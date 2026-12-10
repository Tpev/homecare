<?php

namespace App\Livewire\CustomerCare;

use App\Exceptions\Payments\PaymentException;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Services\Booking\StaffCaregiverRemovalService;
use App\Services\CustomerCare\CaregiverPayService;
use App\Services\CustomerCare\ManagedCareService;
use App\Services\CustomerCare\StaffRequestEditor;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class RequestActions extends Component
{
    #[Locked]
    public int $requestId;

    #[Locked]
    public ?int $bookingId = null;

    #[Locked]
    public string $version = '';

    #[Locked]
    public string $payVersion = '';

    public string $caregiverHourlyRate = '';

    public string $panel = '';

    public string $scope = 'visit';

    public string $note = '';

    public array $form = [];

    public function mount(int $careRequest): void
    {
        $this->requestId = $careRequest;
        $this->requestItem();
        if (request()->boolean('edit')) {
            $this->edit();
        }
    }

    public function hydrate(): void
    {
        $this->requestItem();
    }

    public function edit(): void
    {
        $request = $this->requestItem();
        $editor = app(StaffRequestEditor::class);
        $this->form = $editor->form($request);
        $this->version = $editor->version($request);
        $payTarget = $request->isRecurring() ? $request : ($request->booking ?? $request);
        $this->caregiverHourlyRate = $payTarget->caregiver_pay_override_cents === null ? '' : number_format($payTarget->caregiver_pay_override_cents / 100, 2, '.', '');
        $this->payVersion = app(CaregiverPayService::class)->version($payTarget);
        $this->bookingId = null;
        $this->panel = 'edit';
        $this->resetValidation();
    }

    #[On('customer-care-edit-visit')]
    public function editVisit(int $bookingId): void
    {
        $booking = $this->booking($bookingId);
        $this->bookingId = $bookingId;
        $this->scope = 'visit';
        $this->panel = 'schedule';
        $this->form = ['start' => $booking->scheduled_start_at->format('Y-m-d\TH:i'), 'end' => $booking->scheduled_end_at->format('Y-m-d\TH:i'),
            'slots' => $booking->carePlan?->weeklyScheduleSlots() ?? [],
            'starts_on' => $booking->carePlan?->starts_on?->toDateString(), 'ends_on' => $booking->carePlan?->ends_on?->toDateString()];
        $this->resetValidation();
    }

    #[On('customer-care-remove-caregiver')]
    public function startRemoval(int $bookingId): void
    {
        $this->booking($bookingId);
        $this->bookingId = $bookingId;
        $this->scope = 'visit';
        $this->note = '';
        $this->panel = 'remove';
        $this->resetValidation();
    }

    public function addDay(): void
    {
        foreach (range(0, 6) as $day) {
            if (! in_array($day, array_column($this->form['slots'] ?? [], 'day'))) {
                $this->form['slots'][] = ['day' => $day, 'start_time' => '09:00', 'end_time' => '12:00'];

                return;
            }
        }
    }

    public function removeDay(int $index): void
    {
        unset($this->form['slots'][$index]);
        $this->form['slots'] = array_values($this->form['slots']);
    }

    public function save(): void
    {
        $request = $this->requestItem();
        try {
            if ($this->panel === 'edit') {
                DB::transaction(function () use ($request): void {
                    $payTarget = $request->isRecurring() ? $request : ($request->booking ?? $request);
                    $savedAmount = $payTarget->caregiver_pay_override_cents === null ? '' : number_format($payTarget->caregiver_pay_override_cents / 100, 2, '.', '');
                    if ($this->caregiverHourlyRate !== $savedAmount) {
                        app(CaregiverPayService::class)->save(auth()->user(), $payTarget,
                            $this->caregiverHourlyRate === '' ? null : $this->caregiverHourlyRate,
                            $this->payVersion, 'Updated in Edit request.');
                    }
                    app(StaffRequestEditor::class)->save(auth()->user(), $request, $this->form, $this->version);
                });
            } elseif ($this->panel === 'schedule' && $this->bookingId) {
                app(StaffRequestEditor::class)->reschedule(auth()->user(), $request, $this->bookingId, $this->scope, $this->form);
            } else {
                abort(422);
            }
        } catch (PaymentException $exception) {
            $this->addError('edit', $exception->userMessage);

            return;
        }
        // Navigation polling must not consume the result before the destination loads.
        session()->put('customer_care_result.'.$this->requestId, ['status' => 'Changes saved.']);
        $this->redirect(route('customer-care.show', ['careRequest' => $this->requestId,
            ...($this->bookingId ? ['panel' => 'visits', 'booking' => $this->bookingId] : [])]), navigate: true);
    }

    public function removeCaregiver(): void
    {
        $request = $this->requestItem();
        abort_unless($this->panel === 'remove' && $this->bookingId, 422);
        try {
            $replacement = app(StaffCaregiverRemovalService::class)->remove(auth()->user(), $request, $this->bookingId, $this->scope, $this->note, endActive: true);
        } catch (PaymentException $exception) {
            $this->addError('caregiverRemoval', $exception->userMessage);

            return;
        }
        app(ManagedCareService::class)->audit(auth()->user(), $request, 'caregiver_removed', $this->note ?: null,
            ['booking_id' => $this->bookingId, 'scope' => $this->scope, 'replacement_care_request_id' => $replacement->id]);
        $remainingCare = $this->booking($this->bookingId)->events()->where('event_type', StaffCaregiverRemovalService::EVENT)->first()?->payload['remaining_care_request_id'] ?? null;
        session()->put('customer_care_result.'.$replacement->id, [
            'status' => $replacement->staff_managed ? 'Caregiver removed. Needs caregiver — find a replacement below.' : 'Caregiver removed. Job reopened.',
            'remaining_care_request_id' => $remainingCare,
        ]);
        $this->redirect(route('customer-care.show', ['careRequest' => $replacement->id, 'tab' => 'caregivers']), navigate: true);
    }

    public function close(): void
    {
        $this->panel = '';
        $this->resetValidation();
    }

    private function requestItem(): CareRequest
    {
        abort_unless(auth()->user(), 403);
        \App\Services\CustomerCare\CustomerCareAccess::authorize(auth()->user());
        abort_unless(auth()->user()->fresh()?->canAccessCareRequests(), 403);
        $request = CareRequest::findOrFail($this->requestId);
        app(StaffRequestEditor::class)->authorize(auth()->user(), $request);

        return $request;
    }

    private function booking(int $id): \App\Models\CareBooking
    {
        return app(StaffCaregiverRemovalService::class)->bookingsForRequest($this->requestItem())->with('caregiver', 'carePlan')->findOrFail($id);
    }

    public function render()
    {
        $request = $this->requestItem();
        $bookings = app(StaffCaregiverRemovalService::class)->bookingsForRequest($request)
            ->whereNull('replacement_released_at')->whereIn('status', ['scheduled', 'in_progress', 'paused'])
            ->where('scheduled_end_at', '>', now())->with('caregiver')->orderBy('scheduled_start_at')->get();

        return view('livewire.customer-care.request-actions', ['requestItem' => $request, 'bookings' => $bookings,
            'canChangeType' => ! $request->booking && ! \App\Models\CarePlan::forSourceRequest($request)->whereIn('status', ['active', 'payment_attention', 'paused'])->exists(),
            'selectedBooking' => $this->bookingId ? $this->booking($this->bookingId) : null, 'tasks' => CareTask::orderBy('name')->get()]);
    }
}
