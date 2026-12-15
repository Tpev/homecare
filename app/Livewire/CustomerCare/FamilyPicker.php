<?php

namespace App\Livewire\CustomerCare;

use App\Models\FamilyAccount;
use App\Models\User;
use App\Services\CustomerCare\CustomerCareAccess;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

class FamilyPicker extends Component
{
    use WithoutUrlPagination, WithPagination;

    #[Locked]
    public ?bool $createRequest = null;

    public string $search = '';

    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
        CustomerCareAccess::authorize(auth()->user());
    }

    public function mount(): void
    {
        $lookup = request()->query('family');
        // Older Care Assistance links used a bare email search. The board's
        // search form always supplies a status and should stay on that tab.
        if ($lookup === null && array_keys(request()->query()) === ['search']) {
            $lookup = filter_var(request()->query('search'), FILTER_VALIDATE_EMAIL);
        }

        if (is_string($lookup) && trim($lookup) !== '' && ! old('family_picker')) {
            $this->createRequest = false;
            $this->search = mb_substr(trim($lookup), 0, 120);
        }
    }

    public function open(bool $create): void
    {
        $this->createRequest = $create;
        $this->reset('search');
        $this->resetPage('families');
    }

    public function updatedSearch(): void
    {
        $this->resetPage('families');
    }

    public function render(): View
    {
        if ($this->createRequest === null) {
            return view('livewire.customer-care.family-picker', ['families' => null]);
        }

        $search = mb_substr(trim($this->search), 0, 120);
        $term = '%'.addcslashes($search, '%_\\').'%';
        $digits = preg_match('/^[+\d\s().-]+$/', $search) ? preg_replace('/\D/', '', $search) : '';
        $families = User::query()
            ->where('role', 'family')->whereNull('access_revoked_at')
            // Legacy owners without memberships are provisioned on their first visit.
            ->where(fn ($users) => $users
                ->whereHas('activeFamilyAccountMembership.familyAccount', fn ($account) => $account->where('status', FamilyAccount::STATUS_ACTIVE))
                ->orWhere(fn ($legacy) => $legacy->whereDoesntHave('familyAccountMemberships')
                    ->whereDoesntHave('ownedFamilyAccount', fn ($account) => $account->where('status', FamilyAccount::STATUS_CLOSED))))
            ->when($search !== '', fn ($users) => $users->where(fn ($match) => $match
                ->where('name', 'like', $term)->orWhere('email', $search)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term)
                ->when($digits !== '', fn ($phones) => $phones->orWhere('sms_phone', 'like', '%'.$digits.'%'))))
            ->with([
                'activeFamilyAccountMembership:id,user_id,family_account_id',
                'activeFamilyAccountMembership.familyAccount:id',
                'activeFamilyAccountMembership.familyAccount.careAssistance:id,family_account_id',
                'ownedFamilyAccount:id,owner_user_id',
                'ownedFamilyAccount.careAssistance:id,family_account_id',
            ])
            ->orderBy('name')->orderBy('id')
            ->simplePaginate(6, ['id', 'name', 'email', 'phone'], 'families');

        return view('livewire.customer-care.family-picker', compact('families'));
    }
}
