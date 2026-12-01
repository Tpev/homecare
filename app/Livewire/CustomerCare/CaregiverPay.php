<?php

namespace App\Livewire\CustomerCare;

use App\Models\CareBooking;
use App\Models\CareRequest;
use App\Models\ContinuousCoverageShift;
use App\Services\CustomerCare\CaregiverPayService;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class CaregiverPay extends Component
{
    #[Locked]
    public ?int $requestId = null;

    #[Locked]
    public int $familyId;

    #[Locked]
    public ?int $bookingId = null;

    #[Locked]
    public ?int $shiftId = null;

    #[Locked]
    public string $version = '';

    public bool $open = false;

    public string $amount = '';

    public string $note = '';

    public function mount(?int $careRequest = null, ?int $familyAccount = null): void
    {
        $this->requestId = $careRequest;
        $this->familyId = $careRequest ? (int) CareRequest::findOrFail($careRequest)->family_account_id : (int) $familyAccount;
        $this->authorizeStaff();
    }

    public function hydrate(): void
    {
        $this->authorizeStaff();
    }

    #[On('customer-care-caregiver-pay')]
    public function edit(int $bookingId = 0, int $shiftId = 0): void
    {
        $this->authorizeStaff();
        $this->bookingId = $bookingId ?: null;
        $this->shiftId = $shiftId ?: null;
        if ($shiftId) {
            $shift = ContinuousCoverageShift::whereHas('plan', fn ($q) => $q->where('family_account_id', $this->familyId))->findOrFail($shiftId);
            $this->bookingId = $shift->care_booking_id;
        } elseif (! $bookingId && $this->requestId) {
            $this->bookingId = CareRequest::findOrFail($this->requestId)->booking?->id;
        }
        $target = $this->target();
        $this->amount = $target->caregiver_pay_override_cents === null ? '' : number_format($target->caregiver_pay_override_cents / 100, 2, '.', '');
        $this->version = app(CaregiverPayService::class)->version($target);
        $this->note = '';
        $this->resetValidation();
        $this->open = true;
    }

    public function standard(): void
    {
        $this->amount = '';
        $this->resetValidation();
    }

    public function save(): void
    {
        abort_unless($this->open, 422);
        $target = app(CaregiverPayService::class)->save(auth()->user(), $this->target(), $this->amount === '' ? null : $this->amount, $this->version, $this->note);
        $requestId = $this->requestId ?: ($target instanceof CareBooking ? $target->care_request_id : null);
        if ($requestId) {
            session()->put('customer_care_result.'.$requestId, ['status' => 'Caregiver pay saved. Family pricing is unchanged.']);
            $url = route('customer-care.show', ['careRequest' => $requestId, ...($this->bookingId ? ['panel' => 'visits'] : [])]);
            $this->redirect($url.($this->bookingId ? '#visit-'.$this->bookingId : ''), navigate: true);
        } else {
            $this->open = false;
            session()->flash('status', 'Caregiver pay saved. Family pricing is unchanged.');
            $owner = \App\Models\FamilyAccount::findOrFail($this->familyId)->owner_user_id;
            $this->redirect(route('customer-care.customer', $owner), navigate: true);
        }
    }

    private function authorizeStaff(): void
    {
        abort_unless(auth()->user(), 403);
        app(CaregiverPayService::class)->authorize(auth()->user());
    }

    private function target(): Model
    {
        $this->authorizeStaff();
        if ($this->bookingId) {
            return CareBooking::where('family_account_id', $this->familyId)->findOrFail($this->bookingId);
        }
        if ($this->shiftId) {
            return ContinuousCoverageShift::whereHas('plan', fn ($q) => $q->where('family_account_id', $this->familyId))->findOrFail($this->shiftId);
        }

        return CareRequest::where('family_account_id', $this->familyId)->findOrFail($this->requestId);
    }

    public function render()
    {
        $request = $this->requestId ? CareRequest::findOrFail($this->requestId) : null;
        $target = $this->open ? $this->target() : null;
        $service = app(CaregiverPayService::class);
        $current = $target ? $service->quote($target) : null;
        $readOnly = $target instanceof CareBooking && (! in_array($target->status, ['scheduled', 'in_progress', 'paused'])
            || $target->replacement_released_at || ! app(\App\Support\MarketplacePricing::class)->usesCurrentPricing($target)
            || $target->careHourSettlement()->exists() || $target->paymentOperations()->whereIn('type', ['charge', 'earning', 'transfer', 'refund'])->exists());
        $valid = $this->amount === '' || (preg_match('/^\d{1,7}(\.\d{1,2})?$/', $this->amount) && (float) $this->amount > 0);
        $quote = $target ? ($valid && ! $readOnly ? $service->quote($target, $this->amount === '' ? null : (int) round((float) $this->amount * 100), true) : $current) : null;
        $history = $target?->caregiver_pay_key ? \Illuminate\Support\Facades\DB::table('caregiver_pay_changes')
            ->leftJoin('users', 'users.id', '=', 'caregiver_pay_changes.actor_user_id')->where('caregiver_pay_key', $target->caregiver_pay_key)
            ->orderByDesc('caregiver_pay_changes.id')->limit(10)->get(['caregiver_pay_changes.*', 'users.name as actor_name']) : collect();

        return view('livewire.customer-care.caregiver-pay', compact('request', 'target', 'current', 'quote', 'history', 'readOnly'));
    }
}
