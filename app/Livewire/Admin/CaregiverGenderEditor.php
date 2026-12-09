<?php

namespace App\Livewire\Admin;

use App\Models\CaregiverProfile;
use App\Services\Admin\CaregiverGenderService;
use App\Support\CaregiverDemographics;
use App\Support\StaffAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class CaregiverGenderEditor extends Component
{
    #[Locked]
    public int $caregiverUserId;

    #[Locked]
    public ?string $expectedGender = null;

    public string $gender = '';

    public string $notice = '';

    public function boot(): void
    {
        $actor = auth()->user()?->fresh();
        abort_unless($actor?->isAdministrator() && StaffAccess::allowsUser($actor), 403);
    }

    public function mount(int $caregiverUserId): void
    {
        $this->caregiverUserId = $caregiverUserId;
        $this->loadGender();
    }

    public function saveGender(CaregiverGenderService $service): void
    {
        $profile = $service->update(auth()->user(), $this->caregiverUserId, $this->gender, $this->expectedGender);
        $this->expectedGender = $profile->gender;
        $this->gender = $profile->gender ?? '';
        $this->resetValidation();
        $this->notice = 'Gender saved.';
    }

    public function reloadGender(): void
    {
        $this->loadGender();
        $this->resetValidation();
        $this->notice = 'Current details loaded.';
    }

    public function updatedGender(): void
    {
        $this->notice = '';
    }

    public function render(): View
    {
        $profile = $this->profile();

        return view('livewire.admin.caregiver-gender-editor', [
            'genderOptions' => CaregiverDemographics::genderOptions(),
            'age' => $profile->age(),
        ]);
    }

    private function loadGender(): void
    {
        $this->expectedGender = $this->profile()->gender;
        $this->gender = $this->expectedGender ?? '';
    }

    private function profile(): CaregiverProfile
    {
        return CaregiverProfile::query()->with('user')
            ->where('user_id', $this->caregiverUserId)
            ->whereHas('user', fn ($query) => $query->where('role', 'caregiver'))
            ->firstOrFail();
    }
}
