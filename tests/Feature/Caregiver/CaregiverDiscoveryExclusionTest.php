<?php

namespace Tests\Feature\Caregiver;

use App\Livewire\Caregiver\BrowseCaregivers;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\Language;
use App\Models\Skill;
use App\Models\User;
use App\Services\Marketplace\CaregiverInvitationDiscoveryService;
use App\Services\Matching\CaregiverSuggestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class CaregiverDiscoveryExclusionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['marketplace.caregiver_prelaunch_mode' => false]);
    }

    public function test_homepage_replaces_the_excluded_caregiver_before_limiting_featured_profiles(): void
    {
        $this->charles();
        foreach (range(1, 3) as $number) {
            $this->caregiver('Visible Caregiver '.$number);
        }

        $this->get(route('landing'))
            ->assertOk()
            ->assertViewHas('featuredCaregivers', fn (Collection $profiles): bool => $profiles->count() === 3)
            ->assertSeeText('Visible 1.')
            ->assertSeeText('Visible 2.')
            ->assertSeeText('Visible 3.')
            ->assertDontSee('Charles Petrini-Poli')
            ->assertDontSee('charles-petrini-poli-17');
    }

    public function test_search_includes_charles_but_respects_directory_exclusions_before_pagination(): void
    {
        $charles = $this->charles();
        $excluded = $this->caregiver('Charles Hidden');
        config()->push('marketplace.caregiver_discovery_excluded_slugs', $excluded->slug);
        foreach (range(1, 12) as $number) {
            $this->caregiver('Charles Neighbor '.$number);
        }

        Livewire::test(BrowseCaregivers::class)
            ->assertViewHas('caregivers', fn (LengthAwarePaginator $profiles): bool => $profiles->total() === 13 && $profiles->count() === 12)
            ->set('search', 'Charles')
            ->set('trust', 'top')
            ->set('sort', 'top')
            ->assertViewHas('caregivers', fn (LengthAwarePaginator $profiles): bool => $profiles->total() === 13 && $profiles->count() === 12)
            ->assertSee($charles->slug)
            ->set('search', 'Charles Petrini-Poli')
            ->assertViewHas('caregivers', fn (LengthAwarePaginator $profiles): bool => $profiles->total() === 1 && $profiles->first()->is($charles))
            ->assertSee('Charles P.')
            ->set('search', 'Charles Hidden')
            ->assertViewHas('caregivers', fn (LengthAwarePaginator $profiles): bool => $profiles->total() === 0);
    }

    public function test_homepage_exclusion_keeps_charles_in_invitation_search_and_recommendations(): void
    {
        $family = User::factory()->create(['role' => 'family']);
        $charles = $this->charles();
        $neighbor = $this->caregiver('Charles Neighbor');
        $request = CareRequest::query()->create([
            'family_user_id' => $family->id,
            'title' => 'Discovery exclusion request',
            'status' => CareRequest::STATUS_OPEN,
            'request_type' => CareRequest::TYPE_ONE_TIME,
            'requested_start_at' => now()->addDays(2)->setTime(9, 0),
            'requested_end_at' => now()->addDays(2)->setTime(12, 0),
            'address_line1' => '123 Example Street',
            'city' => 'Raleigh',
            'state' => 'NC',
            'zip' => '27601',
        ]);
        $discovery = app(CaregiverInvitationDiscoveryService::class);
        $suggestions = app(CaregiverSuggestionService::class);

        $expected = [$charles->user_id, $neighbor->user_id];
        $this->assertEqualsCanonicalizing($expected, $discovery->search($request, $family, 'Charles')->pluck('user_id')->all());
        $this->assertEqualsCanonicalizing($expected, $suggestions->topMatchesForRequest($request)->pluck('user_id')->all());
        $this->assertNotNull($discovery->caregiver($request, $family, $charles->user_id));

        $this->get(route('caregivers.show', ['slug' => $charles->slug]))
            ->assertOk()
            ->assertSeeText('Charles P.');
        $this->assertSame('active', $charles->fresh()->status);

        config()->push('marketplace.caregiver_discovery_excluded_slugs', $neighbor->slug);

        $this->assertSame([$charles->user_id], $discovery->search($request, $family, 'Charles')->pluck('user_id')->all());
        $this->assertSame([$charles->user_id], $suggestions->topMatchesForRequest($request)->pluck('user_id')->all());
        $this->assertNull($discovery->caregiver($request, $family, $neighbor->user_id));
    }

    public function test_missing_slugs_are_generated_without_loading_the_user_and_existing_urls_stay_stable(): void
    {
        $user = User::factory()->create(['role' => 'caregiver', 'name' => 'New Caregiver']);
        $base = 'new-caregiver-'.$user->id;
        $this->caregiver('Existing URL owner', ['slug' => $base]);

        $profile = new CaregiverProfile(['user_id' => $user->id, 'slug' => '   ']);
        $this->assertFalse($profile->relationLoaded('user'));
        $profile->save();
        $this->assertSame($base.'-2', $profile->slug);
        $user->update(['name' => 'Changed Name']);
        $profile->update(['bio' => 'Updated profile']);
        $this->assertSame($base.'-2', $profile->fresh()->slug);
    }

    public function test_directory_survives_missing_urls_and_migration_restores_profiles_without_changing_other_data(): void
    {
        $profiles = collect();
        foreach ([null, '', '   '] as $index => $slug) {
            $profile = $this->caregiver('Missing URL '.$index);
            DB::table('caregiver_profiles')->where('id', $profile->id)->update(['slug' => $slug]);
            $profiles->push($profile->fresh());
        }
        $blockedSlug = 'missing-url-0-'.$profiles->first()->user_id;
        $visible = $this->caregiver('Existing URL owner', ['slug' => $blockedSlug]);
        $original = DB::table('caregiver_profiles')->orderBy('id')->get()->keyBy('id');

        Livewire::test(BrowseCaregivers::class)->assertOk()
            ->assertViewHas('caregivers', fn (LengthAwarePaginator $result): bool => $result->total() === 1)
            ->assertSee('Existing O.');
        $this->assertNull($profiles->first()->fresh()->slug);

        $migration = require database_path('migrations/2026_10_30_190000_backfill_missing_caregiver_profile_slugs.php');
        $migration->up();
        $slugs = CaregiverProfile::orderBy('id')->pluck('slug')->all();
        $migration->up();
        $this->assertSame($slugs, CaregiverProfile::orderBy('id')->pluck('slug')->all());
        $this->assertSame($blockedSlug, $visible->fresh()->slug);
        $this->assertSame($blockedSlug.'-2', $profiles->first()->fresh()->slug);
        foreach ($original as $id => $before) {
            $after = DB::table('caregiver_profiles')->where('id', $id)->first();
            unset($before->slug, $after->slug);
            $this->assertEquals($before, $after);
        }
        Livewire::test(BrowseCaregivers::class)->assertOk()
            ->assertViewHas('caregivers', fn (LengthAwarePaginator $result): bool => $result->total() === 4);
        foreach ($profiles as $profile) {
            $this->get(route('caregivers.show', ['slug' => $profile->fresh()->slug]))->assertOk();
        }
    }

    private function charles(): CaregiverProfile
    {
        return $this->caregiver('Charles Petrini-Poli', [
            'slug' => 'charles-petrini-poli-17',
            'average_rating' => 5,
            'reviews_count' => 100,
        ]);
    }

    private function caregiver(string $name, array $overrides = []): CaregiverProfile
    {
        $user = User::factory()->create([
            'role' => 'caregiver',
            'name' => $name,
            'city' => 'Raleigh',
            'state' => 'NC',
        ]);
        $profile = CaregiverProfile::query()->create(array_merge([
            'user_id' => $user->id,
            'slug' => str($name)->slug().'-'.$user->id,
            'status' => 'active',
            'screening_initial_approved_at' => now(),
            'bio' => 'Companionship and reliable everyday support.',
            'platform_hourly_rate' => 30,
            'years_experience' => 5,
            'service_area_zip' => '27601',
            'service_radius_miles' => 20,
            'is_accepting_new_clients' => true,
            'identity_verified_at' => now(),
            'identity_verification_status' => 'approved',
            'top_caregiver' => true,
            'average_rating' => 4.5,
            'reviews_count' => 5,
        ], $overrides));
        $profile->skills()->attach(Skill::query()->firstOrCreate(['name' => 'Companionship']));
        $profile->languages()->attach(Language::query()->firstOrCreate(['name' => 'English']));
        foreach (range(0, 6) as $day) {
            $profile->availabilities()->create([
                'day_of_week' => $day,
                'start_time' => '00:00',
                'end_time' => '23:59',
            ]);
        }

        return $profile;
    }
}
