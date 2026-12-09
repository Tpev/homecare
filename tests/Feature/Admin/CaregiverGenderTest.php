<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\CaregiverCrm;
use App\Livewire\Admin\CaregiverGenderEditor;
use App\Livewire\Admin\UserShow;
use App\Models\CaregiverModerationLog;
use App\Models\CaregiverProfile;
use App\Models\User;
use App\Services\Admin\CaregiverGenderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CaregiverGenderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_admin_backfills_gender_and_logs_only_that_change_without_changing_account_state(): void
    {
        $profile = $this->caregiver(['status' => 'active', 'screening_legacy_access' => true]);
        // A legacy missing default must not be silently repaired by this action.
        DB::table('caregiver_profiles')->where('id', $profile->id)->update(['insurance_status' => '']);
        $profile->refresh();
        $before = $profile->getAttributes();
        $userBefore = $profile->user->getAttributes();

        Livewire::actingAs($this->admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id])
            ->assertSet('gender', '')->assertSee('35 years old')
            ->set('gender', 'female')->call('saveGender')->assertHasNoErrors()
            ->assertSet('expectedGender', 'female')->assertSee('Gender saved.');

        $profile->refresh();
        $this->assertSame('female', $profile->gender);
        foreach ($before as $field => $value) {
            if (! in_array($field, ['gender', 'updated_at'], true)) {
                $this->assertSame($value, $profile->getAttributes()[$field], $field);
            }
        }
        $this->assertSame($userBefore, $profile->user->fresh()->getAttributes());
        $log = CaregiverModerationLog::sole();
        $this->assertSame($this->admin->id, $log->actor_user_id);
        $this->assertSame($profile->id, $log->caregiver_profile_id);
        $this->assertSame('gender_updated', $log->action);
        $this->assertSame(['previous_gender' => null, 'gender' => 'female'], $log->meta);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_explicit_decline_and_unanswered_are_distinct_and_noop_saves_do_not_add_history(): void
    {
        $profile = $this->caregiver();
        $service = app(CaregiverGenderService::class);
        $service->update($this->admin, $profile->user_id, 'prefer_not_to_say', null);
        $this->assertSame('Prefer not to say', $profile->fresh()->genderLabel());
        $service->update($this->admin, $profile->user_id, 'prefer_not_to_say', 'prefer_not_to_say');
        $this->assertDatabaseCount('caregiver_moderation_logs', 1);
        $service->update($this->admin, $profile->user_id, '', 'prefer_not_to_say');
        $this->assertNull($profile->fresh()->gender);
        $this->assertDatabaseCount('caregiver_moderation_logs', 2);
    }

    public static function statuses(): array
    {
        return [['draft'], ['under_review'], ['active'], ['suspended'], ['rejected']];
    }

    #[DataProvider('statuses')]
    public function test_admin_account_page_offers_editor_for_all_existing_profile_statuses(string $status): void
    {
        $profile = $this->caregiver(['status' => $status]);
        Livewire::actingAs($this->admin)->test(UserShow::class, ['user' => $profile->user])
            ->assertSeeLivewire(CaregiverGenderEditor::class)->assertSee('Existing Fullname');
        Livewire::actingAs($this->admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id])
            ->set('gender', 'male')->call('saveGender')->assertHasNoErrors();
        $this->assertSame($status, $profile->fresh()->status);
    }

    public function test_editor_is_in_admin_crm_and_not_exposed_to_sdrs(): void
    {
        $profile = $this->caregiver(['status' => 'active', 'screening_legacy_access' => true]);
        Livewire::actingAs($this->admin)->test(CaregiverCrm::class)->call('openCaregiver', $profile->user_id)
            ->assertSeeLivewire(CaregiverGenderEditor::class)->assertSee('Existing Fullname');
        $sdr = User::factory()->create(['role' => 'sdr']);
        Livewire::actingAs($sdr)->test(CaregiverCrm::class)->call('openCaregiver', $profile->user_id)
            ->assertDontSeeLivewire(CaregiverGenderEditor::class);
        Livewire::actingAs($sdr)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id])->assertForbidden();
    }

    public function test_invalid_gender_is_rejected_without_changes(): void
    {
        $profile = $this->caregiver();
        Livewire::actingAs($this->admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id])
            ->set('gender', 'guessed')->call('saveGender')->assertHasErrors(['gender']);
        $this->assertNull($profile->fresh()->gender);
        $this->assertDatabaseCount('caregiver_moderation_logs', 0);
    }

    public function test_stale_admin_form_cannot_overwrite_caregiver_change_and_can_reload(): void
    {
        $profile = $this->caregiver();
        $component = Livewire::actingAs($this->admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id]);
        $profile->update(['gender' => 'prefer_not_to_say']);
        $component->set('gender', 'female')->call('saveGender')->assertHasErrors(['genderConflict']);
        $this->assertSame('prefer_not_to_say', $profile->fresh()->gender);
        $this->assertDatabaseCount('caregiver_moderation_logs', 0);
        $component->call('reloadGender')->assertHasNoErrors()->assertSet('gender', 'prefer_not_to_say')
            ->set('gender', 'female')->call('saveGender')->assertHasNoErrors();
        $this->assertSame('female', $profile->fresh()->gender);
    }

    public function test_editor_rechecks_admin_role_and_staff_access_before_updates(): void
    {
        $profile = $this->caregiver();
        foreach (['role', 'revoked', 'blocked_email'] as $case) {
            $admin = User::factory()->create(['role' => 'admin']);
            $component = Livewire::actingAs($admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id])->set('gender', 'female');
            if ($case === 'role') {
                User::query()->whereKey($admin->id)->update(['role' => 'sdr']);
            } elseif ($case === 'revoked') {
                $admin->forceFill(['access_revoked_at' => now()])->save();
            } else {
                DB::table('staff_access_blocks')->insert(['kind' => 'email', 'value' => strtolower($admin->email), 'reason' => 'Admin gender access test', 'created_at' => now(), 'updated_at' => now()]);
            }
            $component->call('saveGender')->assertForbidden();
        }
        $this->assertNull($profile->fresh()->gender);
        $this->assertDatabaseCount('caregiver_moderation_logs', 0);
    }

    public function test_service_rejects_nonadmin_and_changed_target_role(): void
    {
        $profile = $this->caregiver();
        $sdr = User::factory()->create(['role' => 'sdr']);
        $service = app(CaregiverGenderService::class);
        foreach ([[$sdr, false], [$this->admin, true]] as [$actor, $changeTarget]) {
            if ($changeTarget) {
                $profile->user->update(['role' => 'family']);
            }
            try {
                $service->update($actor, $profile->user_id, 'male', null);
                $this->fail('Unauthorized gender update succeeded.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertNull($profile->fresh()->gender);
        $this->assertDatabaseCount('caregiver_moderation_logs', 0);
    }

    public function test_selection_and_original_gender_cannot_be_forged(): void
    {
        $profile = $this->caregiver();
        foreach (['caregiverUserId' => $profile->user_id + 1, 'expectedGender' => 'female'] as $field => $value) {
            $component = Livewire::actingAs($this->admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id]);
            try {
                $component->set($field, $value);
                $this->fail('Locked field was updated.');
            } catch (CannotUpdateLockedPropertyException $exception) {
                $this->assertStringContainsString($field, $exception->getMessage());
            }
        }
    }

    public function test_missing_age_renders_without_exposing_date_of_birth(): void
    {
        $profile = $this->caregiver();
        $birthday = $profile->user->date_of_birth->toDateString();
        Livewire::actingAs($this->admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id])
            ->assertSee('35 years old')->assertDontSee($birthday);
        $profile->user->update(['date_of_birth' => null]);
        Livewire::actingAs($this->admin)->test(CaregiverGenderEditor::class, ['caregiverUserId' => $profile->user_id])
            ->assertSee('Not provided')->assertDontSee('years old');
    }

    private function caregiver(array $overrides = []): CaregiverProfile
    {
        $user = User::factory()->create(['role' => 'caregiver', 'name' => 'Existing Fullname', 'date_of_birth' => now()->subYears(35)->subDay()->toDateString()]);

        return CaregiverProfile::create(array_replace([
            'user_id' => $user->id, 'status' => 'draft', 'gender' => null,
            'bio' => 'Experienced caregiver helping families with daily routines and companionship.',
        ], $overrides));
    }
}
