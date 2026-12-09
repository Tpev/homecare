<?php

namespace Tests\Feature\Caregiver;

use App\Livewire\Caregiver\ShowCaregiver;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\Language;
use App\Models\Skill;
use App\Models\User;
use App\Services\Marketplace\CaregiverInvitationDiscoveryService;
use App\Support\CaregiverPublicIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CaregiverPublicDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        config(['marketplace.caregiver_prelaunch_mode' => false]);
        Carbon::setTestNow('2026-12-09 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_public_directory_profile_and_homepage_use_short_names_without_exposing_birthdate(): void
    {
        $profile = $this->profile();
        foreach ([route('caregivers.search'), route('caregivers.show', $profile->slug), route('landing')] as $url) {
            $response = $this->get($url)->assertOk()->assertSeeText('Sarah J.')
                ->assertDontSee('Sarah Johnson')->assertDontSee('1992-12-10');
            $this->assertStringNotContainsString('date_of_birth', $response->getContent());
        }
        $this->get(route('caregivers.show', $profile->slug))->assertOk()
            ->assertSee('<title>Sarah J. — Raleigh, NC caregiver | LoLo Care</title>', false)
            ->assertSee('Female · 33 years old')->assertSee('alt="Sarah J."', false);
        $this->assertSame('Sarah Johnson', $profile->user->fresh()->name);
        $this->assertSame('1992-12-10', $profile->user->fresh()->date_of_birth->toDateString());
        $this->assertSame('caregiver-example-'.$profile->id, $profile->fresh()->slug);
    }

    public function test_existing_missing_and_declined_details_are_omitted_and_do_not_hide_profile(): void
    {
        $profile = $this->profile(null, null);
        $this->get(route('caregivers.show', $profile->slug))->assertOk()
            ->assertSeeText('Sarah J.')->assertDontSee('years old')->assertDontSee('Not provided');
        $profile->update(['gender' => 'prefer_not_to_say']);
        $this->get(route('caregivers.search'))->assertOk()
            ->assertSeeText('Sarah J.')->assertDontSee('Prefer not to say')->assertDontSee('years old');
        $this->assertSame('active', $profile->fresh()->status);
        $this->assertSame('', CaregiverPublicIdentity::demographics($profile));
    }

    public function test_age_changes_on_birthday_without_rewriting_profile_and_invalid_dates_are_hidden(): void
    {
        $profile = $this->profile('male');
        $this->assertSame('Male · 33 years old', CaregiverPublicIdentity::demographics($profile));
        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->assertSame('Male · 34 years old', CaregiverPublicIdentity::demographics($profile));
        foreach (['2030-01-01', '2020-01-01', 'not-a-date'] as $date) {
            DB::table('users')->where('id', $profile->user_id)->update(['date_of_birth' => $date]);
            $this->get(route('caregivers.show', $profile->slug))->assertOk()
                ->assertSee('Male')->assertDontSee('years old')->assertDontSee($date);
        }
    }

    public function test_profile_livewire_updates_keep_birthdate_private(): void
    {
        $profile = $this->profile();
        $family = User::factory()->create(['role' => 'family']);
        Livewire::actingAs($family)->test(ShowCaregiver::class, ['slug' => $profile->slug])
            ->assertSee('Female · 33 years old')->assertDontSee('1992-12-10')
            ->call('toggleFavorite')->assertSet('isFavorite', true)
            ->assertSee('Sarah J.')->assertDontSee('Sarah Johnson')->assertDontSee('1992-12-10');
        $this->assertDatabaseHas('family_caregiver_favorites', ['caregiver_user_id' => $profile->user_id]);
    }

    public function test_discovery_dtos_include_derived_details_but_not_birthdate(): void
    {
        $profile = $this->profile();
        $family = User::factory()->create(['role' => 'family']);
        $request = CareRequest::create([
            'family_user_id' => $family->id, 'title' => 'Example care request', 'status' => CareRequest::STATUS_OPEN,
            'request_type' => CareRequest::TYPE_ONE_TIME, 'requested_start_at' => now()->addDays(2),
            'requested_end_at' => now()->addDays(2)->addHours(3), 'address_line1' => '123 Example Street',
            'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
        ]);
        $card = app(CaregiverInvitationDiscoveryService::class)->caregiver($request, $family, $profile->user_id);
        $this->assertSame('Female · 33 years old', $card['personal_details']);
        $this->assertArrayNotHasKey('date_of_birth', $card);
        $this->assertStringNotContainsString('1992-12-10', json_encode($card));
        $this->actingAs($family)->get(route('caregivers.show', ['slug' => $profile->slug, 'careRequest' => $request->id]))
            ->assertOk()->assertSee('Sarah J.')->assertDontSee('Sarah Johnson')->assertDontSee('1992-12-10');
    }

    private function profile(?string $gender = 'female', ?string $birthDate = '1992-12-10'): CaregiverProfile
    {
        $user = User::factory()->create([
            'role' => 'caregiver', 'name' => 'Sarah Johnson', 'city' => 'Raleigh', 'state' => 'NC', 'date_of_birth' => $birthDate,
        ]);
        $profile = CaregiverProfile::create([
            'user_id' => $user->id, 'gender' => $gender, 'status' => 'active', 'screening_initial_approved_at' => now(),
            'bio' => 'Reliable companionship and thoughtful everyday support at home. I enjoy helping families with meals, errands and daily routines.',
            'platform_hourly_rate' => 30, 'years_experience' => 5, 'service_area_zip' => '27601', 'service_radius_miles' => 20,
            'is_accepting_new_clients' => true, 'identity_verified_at' => now(), 'identity_verification_status' => 'approved',
            'profile_photo_path' => 'caregiver-profiles/example-photo.jpg',
        ]);
        $profile->update(['slug' => 'caregiver-example-'.$profile->id]);
        $profile->skills()->attach(Skill::firstOrCreate(['name' => 'Companionship']));
        $profile->languages()->attach(Language::firstOrCreate(['name' => 'English']));
        foreach (range(0, 6) as $day) {
            $profile->availabilities()->create(['day_of_week' => $day, 'start_time' => '00:00', 'end_time' => '23:59']);
        }

        return $profile;
    }
}
