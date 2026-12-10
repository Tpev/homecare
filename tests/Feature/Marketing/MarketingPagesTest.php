<?php

namespace Tests\Feature\Marketing;

use App\Models\CaregiverProfile;
use App\Models\Language;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MarketingPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_pages_render_successfully(): void
    {
        $this->get(route('landing'))->assertOk();
        $this->get(route('landing.get-care'))->assertOk();
        $this->get(route('landing.caregiver'))->assertOk();
        $this->get(route('about'))->assertOk();
        $this->get(route('faq'))->assertOk();
    }

    public function test_marketing_layout_includes_google_analytics(): void
    {
        $this->get(route('landing'))
            ->assertOk()
            ->assertSee('https://www.googletagmanager.com/gtag/js?id=G-WJG3HG6EG6', false)
            ->assertSee("gtag('config', 'G-WJG3HG6EG6');", false);
    }

    public function test_marketing_layout_uses_lolo_site_icons(): void
    {
        $this->get(route('landing'))
            ->assertOk()
            ->assertSee(asset('favicon.ico'), false)
            ->assertSee(asset('images/marketing/lolo/lolo-app-icon.svg'), false)
            ->assertSee(asset('apple-touch-icon.png'), false);
    }

    public function test_landing_starts_care_requests_before_account_creation(): void
    {
        $response = $this->get(route('landing'));

        $response->assertSee(route('landing.request-care.start'), false);
        $response->assertSee(route('caregiver.register'), false);
        $response->assertSee(route('caregivers.search'), false);
        $response->assertSeeText('Caregiver? Join LoLo');
        $response->assertSee('href="#booking">Find care', false);
        $response->assertDontSee('href="'.route('register').'">Find care', false);
        $response->assertSeeText('How often do you need care?');
        $response->assertSee('data-testid="care-request-entry"', false);
        $response->assertSee('name="type" value="one_time"', false);
        $response->assertSee('name="type" value="recurring"', false);
        $response->assertDontSee('data-testid="homepage-care-request"', false);
        $response->assertDontSee('Free to post');
        $response->assertDontSee('Support that fits your life');
        $response->assertDontSee('See available caregivers');
        $response->assertDontSee('autocomplete="new-password"', false);
        $response->assertSee('$30/hr');
        $response->assertSee('data-youtube-id="_nve3ZnFsGM"', false);
        $response->assertSee('https://i.ytimg.com/vi/_nve3ZnFsGM/hqdefault.jpg', false);
        $response->assertDontSee('<iframe', false);
        $response->assertSee('See how LoLo works for families.');
        $response->assertSee(asset('images/marketing/homepage/pexels-kampus-7551643.jpg'), false);
        $response->assertSee(asset('images/marketing/lolo/lolo-wordmark-evergreen.svg'), false);
        $response->assertSee(route('about'), false);
        $response->assertDontSee('profile-float', false);
        $response->assertDontSee('update-float', false);
        $response->assertDontSeeText('Visit summary shared');
        $response->assertDontSeeText('Mom had a great afternoon.');
    }

    public function test_about_page_presents_lolo_values_and_clear_paths_forward(): void
    {
        $this->get(route('about'))
            ->assertOk()
            ->assertSeeText('Care should make life feel more like life.')
            ->assertSeeText('Dignity comes first.')
            ->assertSeeText('Trust lives in the details.')
            ->assertSeeText('Caregivers deserve respect.')
            ->assertSeeText('LoLo provides non-medical home support.')
            ->assertSee(route('register'), false)
            ->assertSee(route('caregiver.register'), false)
            ->assertSee(asset('images/marketing/homepage/human-moment.jpg'), false);
    }

    public function test_homepage_stays_lightweight_and_request_page_loads_interactive_assets(): void
    {
        $this->get(route('landing'))
            ->assertOk()
            ->assertSee('https://www.googletagmanager.com/gtag/js?id=G-WJG3HG6EG6', false)
            ->assertDontSee('livewire/livewire', false)
            ->assertDontSee('/build/assets/homepage-care-request-', false)
            ->assertDontSee('/build/assets/app-', false)
            ->assertDontSee('tallstackui', false);

        $this->get(route('landing.request-care'))
            ->assertOk()
            ->assertSee('livewire/livewire', false)
            ->assertSee('/build/assets/homepage-care-request-', false)
            ->assertDontSee('/build/assets/app-', false)
            ->assertDontSee('Free to post')
            ->assertDontSee('Your account comes last');

        $this->get(route('landing.get-care'))
            ->assertOk()
            ->assertSee('livewire/livewire', false)
            ->assertSee('/build/assets/app-', false);
    }

    public function test_homepage_faq_schema_exactly_matches_the_visible_faq(): void
    {
        $response = $this->get(route('landing'))->assertOk();
        $schemas = $this->structuredData($response);
        $faqSchema = collect($schemas)->firstWhere('@type', 'FAQPage');
        $configuredFaqs = config('marketing.homepage_faqs');

        $this->assertNotNull($faqSchema);
        $this->assertCount(count($configuredFaqs), $faqSchema['mainEntity']);

        foreach ($configuredFaqs as $index => $faq) {
            $response->assertSeeText($faq['question']);
            $response->assertSeeText($faq['answer']);
            $this->assertSame($faq['question'], $faqSchema['mainEntity'][$index]['name']);
            $this->assertSame($faq['answer'], $faqSchema['mainEntity'][$index]['acceptedAnswer']['text']);
        }
    }

    public function test_faq_hub_is_searchable_and_schema_matches_every_visible_answer(): void
    {
        $response = $this->get(route('faq'))->assertOk();
        $configuredFaqs = collect(config('marketing.faq_categories'))
            ->flatMap(fn (array $category): array => $category['faqs'])
            ->values();
        $faqSchema = collect($this->structuredData($response))->firstWhere('@type', 'FAQPage');

        $response
            ->assertSeeText('Questions about care?')
            ->assertSee('id="faq-search"', false)
            ->assertSee('data-faq-category', false)
            ->assertSee('data-faq-item', false)
            ->assertSee(route('register'), false)
            ->assertSee(route('caregiver.register'), false);

        $this->assertNotNull($faqSchema);
        $this->assertCount($configuredFaqs->count(), $faqSchema['mainEntity']);
        $this->assertGreaterThanOrEqual(40, $configuredFaqs->count());

        foreach ($configuredFaqs as $index => $faq) {
            $response->assertSeeText($faq['question']);
            $response->assertSeeText($faq['answer']);
            $this->assertSame($faq['question'], $faqSchema['mainEntity'][$index]['name']);
            $this->assertSame($faq['answer'], $faqSchema['mainEntity'][$index]['acceptedAnswer']['text']);
        }
    }

    public function test_landing_showcases_real_eligible_caregiver_data_only(): void
    {
        $caregiver = User::factory()->create([
            'name' => 'Jordan Actual Caregiver',
            'role' => 'caregiver',
            'city' => 'Raleigh',
            'state' => 'NC',
        ]);
        $profile = CaregiverProfile::query()->create([
            'user_id' => $caregiver->id,
            'slug' => 'jordan-actual-caregiver',
            'status' => 'active',
            'screening_initial_approved_at' => now(),
            'bio' => 'Calm companionship, meal preparation, and reliable daily routines.',
            'platform_hourly_rate' => 32,
            'years_experience' => 8,
            'service_area_zip' => '27601',
            'service_radius_miles' => 20,
            'is_accepting_new_clients' => true,
            'average_rating' => 4.9,
            'reviews_count' => 12,
            'identity_verified_at' => now(),
            'background_check_verified_at' => now(),
            'top_caregiver' => true,
            'insurance_status' => CaregiverProfile::INSURANCE_NO,
        ]);
        $skill = Skill::query()->create(['name' => 'Companionship']);
        $language = Language::query()->create(['name' => 'English']);
        $profile->skills()->attach($skill);
        $profile->languages()->attach($language);
        $profile->availabilities()->create([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '17:00',
        ]);

        $incomplete = User::factory()->create([
            'name' => 'Hidden Incomplete Caregiver',
            'role' => 'caregiver',
        ]);
        CaregiverProfile::query()->create([
            'user_id' => $incomplete->id,
            'slug' => 'hidden-incomplete-caregiver',
            'status' => 'active',
            'bio' => 'This incomplete profile must not leak onto the homepage.',
            'platform_hourly_rate' => 30,
            'years_experience' => 3,
            'is_accepting_new_clients' => true,
        ]);

        $this->get(route('landing'))
            ->assertOk()
            ->assertSeeText('Jordan Actual Caregiver')
            ->assertSeeText('8 years of experience')
            ->assertSeeText('Companionship')
            ->assertSeeText('Raleigh, NC')
            ->assertSeeText('$32/hr')
            ->assertSee(route('caregivers.show', ['slug' => $profile->slug]), false)
            ->assertDontSeeText('Hidden Incomplete Caregiver')
            ->assertDontSeeText('Maria S.')
            ->assertDontSeeText('Angela R.')
            ->assertDontSeeText('Denise T.');
    }

    public function test_landing_does_not_expose_caregivers_during_prelaunch(): void
    {
        config(['marketplace.caregiver_prelaunch_mode' => true]);
        $caregiver = User::factory()->create(['name' => 'Prelaunch Private Caregiver', 'role' => 'caregiver']);
        $profile = CaregiverProfile::query()->create([
            'user_id' => $caregiver->id,
            'slug' => 'prelaunch-private-caregiver',
            'status' => 'active',
            'bio' => 'Complete but hidden while prelaunch is enabled.',
            'platform_hourly_rate' => 30,
            'years_experience' => 4,
            'service_area_zip' => '27601',
            'service_radius_miles' => 20,
            'is_accepting_new_clients' => true,
        ]);
        $skill = Skill::query()->create(['name' => 'Prelaunch companionship']);
        $language = Language::query()->create(['name' => 'Prelaunch English']);
        $profile->skills()->attach($skill);
        $profile->languages()->attach($language);
        $profile->availabilities()->create([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
        ]);

        $this->get(route('landing'))
            ->assertOk()
            ->assertDontSeeText('Prelaunch Private Caregiver')
            ->assertSeeText('Caregiver profiles are being updated.');
    }

    public function test_caregiver_landing_uses_lolo_positioning(): void
    {
        $response = $this->get(route('landing.caregiver'));

        $response->assertOk()
            ->assertSee('Meaningful care work,', false)
            ->assertSee('Create your caregiver profile')
            ->assertSee('Earn $27/hr*', false)
            ->assertSee('Before actual Stripe processing fees on each successful family charge.')
            ->assertSeeText('Tap to claim')
            ->assertSeeText('Tap Start')
            ->assertSeeText('Tap Stop')
            ->assertSeeText('Stripe controls later bank payout timing')
            ->assertSeeText('Can I choose which visits I accept?')
            ->assertSee(route('caregiver.register'), false)
            ->assertSee(route('landing'), false)
            ->assertDontSee('Starting family rate')
            ->assertDontSee('livewire/livewire', false)
            ->assertDontSee('HomeCare')
            ->assertDontSee('AI-guided')
            ->assertDontSee('Text LoLo');

        $this->assertSame(1, substr_count($response->getContent(), 'Earn $27/hr*'));
    }

    public function test_retired_family_pages_redirect_permanently_and_preserve_campaign_parameters(): void
    {
        foreach (['/families', '/families/a', '/families/b', '/families/c', '/families/d', '/families/e'] as $path) {
            $this->get($path)->assertStatus(301)->assertRedirect(route('landing'));
            $this->get($path.'?utm_source=newsletter&utm_campaign=fall')
                ->assertStatus(301)
                ->assertRedirect(route('landing').'?utm_campaign=fall&utm_source=newsletter');
        }

        $this->get('/families/unknown')->assertNotFound();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function structuredData(TestResponse $response): array
    {
        preg_match_all(
            '/<script type="application\/ld\+json">\s*(.*?)\s*<\/script>/s',
            $response->getContent(),
            $matches
        );

        return collect($matches[1] ?? [])
            ->map(fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR))
            ->all();
    }
}
