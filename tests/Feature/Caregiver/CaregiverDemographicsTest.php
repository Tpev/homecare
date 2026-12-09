<?php

namespace Tests\Feature\Caregiver;

use App\Livewire\Auth\CaregiverRegister;
use App\Livewire\Caregiver\OnboardingWizard;
use App\Livewire\Caregiver\ProfileEditor;
use App\Models\CaregiverProfile;
use App\Models\Language;
use App\Models\Skill;
use App\Models\User;
use App\Support\CaregiverDemographics;
use App\Support\CaregiverOnboardingState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CaregiverDemographicsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        $this->travelTo(now()->setDate(2026, 12, 9)->startOfDay());
    }

    public function test_age_uses_birthdays_and_safely_hides_missing_or_invalid_dates(): void
    {
        $this->assertSame(34, CaregiverDemographics::age('1992-12-09'));
        $this->assertSame(34, CaregiverDemographics::age('1992-12-09 00:00:00'));
        $this->assertSame(33, CaregiverDemographics::age('1992-12-10'));
        $this->assertSame(18, CaregiverDemographics::age('2008-12-09'));
        foreach ([null, '', 'not a date', '2000-02-31', '2027-01-01', '2008-12-10', '0000-00-00'] as $date) {
            $this->assertNull(CaregiverDemographics::age($date));
        }
        $this->travel(1)->day();
        $this->assertSame(34, CaregiverDemographics::age('1992-12-10'));
    }

    public function test_new_registration_enrolls_only_the_new_profile_in_demographics_collection(): void
    {
        [, $legacy] = $this->caregiver();
        Livewire::test(CaregiverRegister::class)
            ->set('name', 'New Caregiver')->set('email', 'new-details@example.test')
            ->set('city', 'Raleigh')->set('state', 'NC')
            ->set('password', 'password')->set('password_confirmation', 'password')
            ->set('accept_terms', true)->set('accept_independent_contractor', true)
            ->call('register')->assertHasNoErrors();
        $new = User::where('email', 'new-details@example.test')->firstOrFail()->caregiverProfile;
        $this->assertTrue($new->requiresDemographics());
        $this->assertNull($new->gender);
        $this->assertNull($legacy->fresh()->demographics_schema_version);
        $this->assertFalse($legacy->fresh()->requiresDemographics());
    }

    public function test_new_onboarding_requires_gender_and_accepts_explicit_nondisclosure(): void
    {
        [$user, $profile] = $this->caregiver('draft', ['demographics_schema_version' => CaregiverDemographics::SCHEMA_VERSION]);
        $component = Livewire::actingAs($user)->test(OnboardingWizard::class);
        $component->call('nextStep')->assertHasErrors(['gender']);
        $this->assertFalse(app(CaregiverOnboardingState::class)->build($user)['ready_for_review']);
        $component->call('submitForReview')->assertHasErrors(['gender']);
        $component->set('step', 1)->set('gender', 'prefer_not_to_say')->call('nextStep')
            ->assertHasNoErrors()->assertSet('step', 2);
        $this->assertSame('prefer_not_to_say', $profile->fresh()->gender);
        $this->assertSame('Prefer not to say', $profile->fresh()->genderLabel());
        $this->assertTrue($profile->fresh()->demographicsAreAnswered());
        $this->assertTrue(app(CaregiverOnboardingState::class)->build($user)['ready_for_review']);
    }

    public function test_legacy_draft_and_review_profiles_keep_their_existing_requirements(): void
    {
        foreach (['draft', 'under_review'] as $status) {
            [$user, $profile] = $this->caregiver($status);
            $state = app(CaregiverOnboardingState::class)->build($user);
            $this->assertTrue($state['ready_for_review']);
            $this->assertSame(3, $state['required_total']);
            Livewire::actingAs($user)->test(OnboardingWizard::class)->call('nextStep')->assertHasNoErrors();
            $this->assertNull($profile->fresh()->gender);
            $this->assertSame($status, $profile->fresh()->status);
        }
    }

    public function test_existing_active_profile_can_save_without_demographics_and_then_add_them(): void
    {
        [$user, $profile] = $this->caregiver('active', [], null);
        $component = Livewire::actingAs($user)->test(ProfileEditor::class)
            ->assertSet('gender', '')->assertSet('date_of_birth', '')
            ->call('save')->assertHasNoErrors();
        $this->assertNull($user->fresh()->date_of_birth);
        $this->assertSame('active', $profile->fresh()->status);
        $component->set('gender', 'female')->set('date_of_birth', '1992-12-09')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('female', $profile->fresh()->gender);
        $this->assertSame(34, $profile->fresh()->age());
        $this->assertSame('active', $profile->fresh()->status);
        $this->assertTrue($profile->fresh()->screening_legacy_access);
    }

    public function test_bad_gender_underage_and_future_dates_are_rejected_without_changing_profile(): void
    {
        [$user, $profile] = $this->caregiver('active');
        $component = Livewire::actingAs($user)->test(ProfileEditor::class);
        $component->set('gender', 'unknown')->call('save')->assertHasErrors(['gender']);
        foreach (['2027-01-01', '2008-12-10', '1800-01-01', 'not a date'] as $date) {
            $component->set('gender', 'female')->set('date_of_birth', $date)->call('save')->assertHasErrors(['date_of_birth']);
        }
        $this->assertNull($profile->fresh()->gender);
        $this->assertSame('1990-05-10', $user->fresh()->date_of_birth->format('Y-m-d'));
    }

    public function test_unrelated_save_preserves_current_admin_backfill_and_birthdate(): void
    {
        [$user, $profile] = $this->caregiver('active');
        $component = Livewire::actingAs($user)->test(ProfileEditor::class);
        $profile->update(['gender' => 'male']);
        DB::table('users')->where('id', $user->id)->update(['date_of_birth' => '1985-01-02']);
        $component->set('bio', str_repeat('Updated biography. ', 4))->call('save')->assertHasNoErrors()
            ->assertSet('gender', 'male')->assertSet('date_of_birth', '1985-01-02');
        $this->assertSame('male', $profile->fresh()->gender);
        $this->assertSame('1985-01-02', $user->fresh()->date_of_birth->format('Y-m-d'));
    }

    public function test_gender_editor_does_not_change_other_profiles_and_rechecks_current_access(): void
    {
        [$user, $profile] = $this->caregiver('active');
        [, $other] = $this->caregiver('active', ['gender' => 'male']);
        $component = Livewire::actingAs($user)->test(ProfileEditor::class)
            ->set('gender', 'female')->call('save')->assertHasNoErrors();
        $this->assertSame('male', $other->fresh()->gender);
        $component->set('gender', 'male');
        $user->forceFill(['access_revoked_at' => now()])->save();
        $component->call('save')->assertForbidden();
        $this->assertSame('female', $profile->fresh()->gender);
    }

    public function test_bad_historical_birthdate_does_not_break_editor_or_get_cleared_on_unrelated_save(): void
    {
        [$user, $profile] = $this->caregiver('active');
        DB::table('users')->where('id', $user->id)->update(['date_of_birth' => 'invalid historical date']);
        $this->assertNull($profile->fresh()->age());
        Livewire::actingAs($user->fresh())->test(ProfileEditor::class)->assertSet('date_of_birth', '')
            ->set('gender', 'prefer_not_to_say')->call('save')->assertHasNoErrors();
        $this->assertSame('invalid historical date', DB::table('users')->where('id', $user->id)->value('date_of_birth'));
    }

    public function test_unchanged_legacy_future_underage_or_old_birthdate_does_not_block_other_edits(): void
    {
        foreach (['2027-01-01', '2015-01-01', '1800-01-01'] as $birthDate) {
            [$user, $profile] = $this->caregiver('active', [], $birthDate);
            Livewire::actingAs($user)->test(ProfileEditor::class)
                ->assertSet('date_of_birth', '')
                ->set('bio', str_repeat('Updated biography. ', 4))->call('save')->assertHasNoErrors();
            $this->assertSame($birthDate, $user->fresh()->date_of_birth->format('Y-m-d'));
            $this->assertNull($profile->fresh()->age());
            $this->assertSame('active', $profile->fresh()->status);
        }
    }

    private function caregiver(string $status = 'active', array $overrides = [], ?string $birthDate = '1990-05-10'): array
    {
        $user = User::factory()->create(['role' => 'caregiver', 'date_of_birth' => $birthDate, 'city' => 'Raleigh', 'state' => 'NC']);
        $profile = CaregiverProfile::create(array_replace([
            'user_id' => $user->id, 'status' => $status, 'bio' => str_repeat('Experienced and thoughtful caregiver. ', 3),
            'years_experience' => 4, 'service_area_zip' => '27601', 'service_radius_miles' => 10,
            'identity_verification_status' => 'approved', 'identity_verified_at' => now(),
            'screening_legacy_access' => true, 'screening_legacy_at' => now(),
        ], $overrides));
        $skill = Skill::firstOrCreate(['name' => 'Companionship'], ['slug' => 'companionship']);
        $language = Language::firstOrCreate(['name' => 'English']);
        $profile->skills()->sync([$skill->id]);
        $profile->languages()->sync([$language->id]);
        $profile->availabilities()->create(['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '17:00']);

        return [$user, $profile];
    }
}
