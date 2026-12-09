<?php

namespace App\Services\Admin;

use App\Models\CaregiverModerationLog;
use App\Models\CaregiverProfile;
use App\Models\User;
use App\Support\CaregiverDemographics;
use App\Support\StaffAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CaregiverGenderService
{
    public function update(User $actor, int $caregiverUserId, ?string $gender, ?string $expectedGender): CaregiverProfile
    {
        $actor = $actor->fresh();
        abort_unless($actor?->isAdministrator() && StaffAccess::allowsUser($actor), 403);
        $gender = $gender === '' ? null : $gender;
        Validator::make(['gender' => $gender], [
            'gender' => ['nullable', Rule::in(array_keys(CaregiverDemographics::genderOptions()))],
        ])->validate();

        return DB::transaction(function () use ($actor, $caregiverUserId, $gender, $expectedGender): CaregiverProfile {
            $profile = CaregiverProfile::query()->where('user_id', $caregiverUserId)->lockForUpdate()->firstOrFail();
            $caregiver = User::query()->lockForUpdate()->findOrFail($caregiverUserId);
            abort_unless($caregiver->role === 'caregiver', 403);

            if ($profile->gender !== $expectedGender) {
                throw ValidationException::withMessages([
                    'genderConflict' => 'This caregiver’s gender changed since you opened the profile. Reload the current details before saving.',
                ]);
            }
            if ($profile->gender === $gender) {
                return $profile;
            }

            $previous = $profile->gender;
            // This correction must not run unrelated profile-save defaults or
            // alter approval, screening, pricing, or onboarding state.
            CaregiverProfile::query()->whereKey($profile->id)->update(['gender' => $gender]);
            $profile->refresh();
            CaregiverModerationLog::create([
                'caregiver_profile_id' => $profile->id,
                'actor_user_id' => $actor->id,
                'action' => 'gender_updated',
                'note' => 'Administrator updated caregiver gender.',
                'meta' => ['previous_gender' => $previous, 'gender' => $gender],
            ]);

            return $profile;
        }, 3);
    }
}
