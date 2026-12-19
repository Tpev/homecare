<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\AgingWellReviewController;
use App\Models\User;
use App\Support\AgingWellResources;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgingWellReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_and_every_private_asset_require_an_active_administrator(): void
    {
        $base = url('/admin/tools/aging-well-review');
        $paths = [$base, "$base/styles", "$base/image", "$base/modules/domains", "$base/modules/main"];
        foreach ($paths as $path) {
            $this->get($path)->assertRedirect(route('login'));
            $this->getJson($path)->assertUnauthorized();
        }
        foreach (['family', 'caregiver', 'sales', 'sdr', 'partner'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            foreach ($paths as $path) {
                $this->get($path)->assertForbidden();
            }
        }
        // A session established before offboarding must lose access too.
        $staff = User::factory()->create(['role' => 'admin']);
        $this->actingAs($staff);
        User::query()->whereKey($staff)->update(['role' => 'offboarded', 'access_revoked_at' => now()]);
        $this->get($base)->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_review_modules_are_allowlisted_and_never_served_as_public_files(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $base = route('admin.aging-well.index');
        foreach (AgingWellReviewController::MODULES as $name) {
            $this->assertFileDoesNotExist(public_path("js/aging-well/{$name}.js"));
            $script = $this->get("$base/modules/$name")->assertOk()
                ->assertHeader('Content-Type', 'text/javascript; charset=UTF-8')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
            $this->assertTrue($script->headers->hasCacheControlDirective('no-store'));
            preg_match_all('~from [\'"]\./([^\'"]+)[\'"]~', $script->getContent(), $imports);
            foreach ($imports[1] as $dependency) {
                $this->assertContains($dependency, AgingWellReviewController::MODULES);
            }
        }
        $this->get("$base/modules/other")->assertNotFound();
        $this->get("$base/modules/domains.js")->assertNotFound();
        $this->get("$base/styles")->assertOk()->assertHeader('Content-Type', 'text/css; charset=UTF-8')
            ->assertSee('#aw-book')->assertSee('/fonts/Inter-Assessment.woff');
        $this->assertFileDoesNotExist(public_path('css/aging-well.css'));
        $this->assertFileDoesNotExist(public_path('images/marketing/aging-well/aging-well.jpg'));
    }

    public function test_review_has_an_isolated_read_only_delivery_surface(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $url = route('admin.aging-well.index');
        $this->assertSame(url('/admin/tools/aging-well-review'), $url);
        $response = $this->get($url.'?name=NeverReflectThis&dob=SecretBirthday')
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-DNS-Prefetch-Control', 'off')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertDontSee('NeverReflectThis')->assertDontSee('SecretBirthday')
            ->assertDontSee('googletagmanager')->assertDontSee('google-analytics')->assertDontSee('connect.facebook.net');
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $policy = $response->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('unsafe-', $policy);
        $directives = explode('; ', $policy);
        foreach (['default-src', 'base-uri', 'connect-src', 'form-action', 'frame-ancestors'] as $directive) {
            $this->assertContains($directive." 'none'", $directives);
        }
        foreach (['img-src', 'style-src', 'script-src', 'font-src'] as $directive) {
            $this->assertContains($directive." 'self'", $directives);
        }

        $dom = $this->parse($response->getContent());
        $this->assertSame(0, $dom->query('//form|//iframe|//script[not(@src) and not(@type="application/ld+json" or @type="application/json")]')->length);
        foreach ($dom->query('//*[@src]/@src|//link[not(@rel="canonical")]/@href') as $asset) {
            if (str_starts_with($asset->value, '/admin/tools/aging-well-review/')) {
                $this->get($asset->value)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

                continue;
            }
            $this->assertMatchesRegularExpression('~^/(?:fonts|images)/~', $asset->value);
            $this->assertFileExists(public_path(parse_url($asset->value, PHP_URL_PATH)));
        }
        $this->postJson($url, ['answer' => 'Private note'])->assertStatus(405);
    }

    public function test_preview_is_noindex_and_its_faq_matches_the_planning_guide(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $url = route('admin.aging-well.index');
        $response = $this->get($url.'?utm_source=care-partner')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $dom = $this->parse($response->getContent());
        foreach (['//h1', '//title', '//link[@rel="canonical"]', '//meta[@name="description"]', '//script[@type="application/ld+json"]'] as $path) {
            $this->assertSame(1, $dom->query($path)->length, $path);
        }
        $this->assertSame($url, $dom->evaluate('string(//link[@rel="canonical"]/@href)'));
        $this->assertSame('noindex,nofollow,noarchive', $dom->evaluate('string(//meta[@name="robots"]/@content)'));
        $this->assertSame($url, $dom->evaluate('string(//meta[@property="og:url"]/@content)'));
        $this->assertSame('summary_large_image', $dom->evaluate('string(//meta[@name="twitter:card"]/@content)'));
        $json = $dom->evaluate('string(//script[@type="application/ld+json"])');
        $this->assertStringNotContainsString('utm_source', $json);
        $graph = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('https://schema.org', $graph['@context']);
        $nodes = collect($graph['@graph'])->keyBy('@type');
        $this->assertSame('LoLo Care', $nodes['Organization']['name']);
        $this->assertSame($url, $nodes['WebPage']['url']);
        $this->assertSame($url, collect($nodes['BreadcrumbList']['itemListElement'])->last()['item']);
        $this->assertSame($url, $nodes['WebApplication']['url']);
        $this->assertTrue($nodes['WebApplication']['isAccessibleForFree']);
        $this->assertSame(0, $nodes['WebApplication']['offers']['price']);
        $this->assertSame($nodes['WebPage']['name'], $dom->evaluate('string(//title)'));
        $this->assertStringContainsString('The Aging Well Review', $nodes['WebPage']['name']);
        $this->assertSame($nodes['WebPage']['description'], $dom->evaluate('string(//meta[@name="description"]/@content)'));
        $this->assertSame($nodes['WebPage']['description'], $nodes['WebApplication']['description']);
        $this->assertStringContainsString('42', $nodes['WebPage']['description']);
        $image = $nodes['ImageObject'];
        $this->assertSame(route('admin.aging-well.image'), $image['contentUrl']);
        $size = getimagesizefromstring($this->get($image['contentUrl'])->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent());
        $this->assertSame([1200, 630, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        $this->assertSame([$size[0], $size[1], $size['mime']], [$image['width'], $image['height'], $image['encodingFormat']]);
        foreach (['title' => $nodes['WebPage']['name'], 'description' => $nodes['WebPage']['description'], 'image' => $image['contentUrl'], 'image:alt' => $image['caption']] as $key => $expected) {
            $this->assertSame($expected, $dom->evaluate("string(//meta[@property='og:$key']/@content)"));
            $this->assertSame($expected, $dom->evaluate("string(//meta[@name='twitter:$key']/@content)"));
        }

        $faq = '//*[@id="faq" and not(ancestor-or-self::*[@hidden])]';
        $visible = $dom->evaluate("normalize-space($faq)");
        $this->assertNotEmpty($nodes['FAQPage']['mainEntity']);
        foreach ($nodes['FAQPage']['mainEntity'] as $question) {
            $this->assertStringContainsString($question['name'], $visible);
            $this->assertStringContainsString($question['acceptedAnswer']['text'], $visible);
        }
        foreach (['does not upload or autosave', 'Only signed-in administrators', 'cannot recover your password', 'Medicare generally does not cover', '911', 'cannot diagnose'] as $disclosure) {
            $this->assertStringContainsString($disclosure, $visible);
        }
        $this->assertSame(array_values(AgingWellResources::SOURCES), $nodes['WebPage']['citation']);
        $this->assertContains('https://www.cms.gov/medicare/coverage/preventive-services/medicare-wellness-visits/annual-wellness-visit', $nodes['WebPage']['citation']);
        foreach ($nodes['WebPage']['citation'] as $source) {
            $this->assertSame(1, $dom->query("//*[@id='resources']//a[@href='$source']")->length);
        }
    }

    public function test_family_report_directory_is_readable_without_javascript_and_scope_is_explicit(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $dom = $this->parse($this->get(route('admin.aging-well.index'))->assertOk()->getContent());
        $directory = json_decode($dom->evaluate('string(//script[@id="aw-resources"])'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(AgingWellResources::directory(), $directory);
        $ids = array_column($directory, 'id');
        $this->assertSame(array_unique($ids), $ids);
        $entries = array_column($directory, null, 'id');
        $this->assertSame('855-408-1212', $entries['nc-shiip']['phone']);
        $this->assertSame('1-800-677-1116', $entries['locator']['phone']);
        $this->assertEqualsCanonicalizing(['Wake', 'Durham', 'Orange'], array_filter(array_column($directory, 'county')));
        foreach (['home-health', 'long-term', 'medicaid', 'nc-options', 'nc-aps', 'nc-medicaid', 'nc-caregiver', 'nc-meals', 'nc-transport', 'nc-repairs', 'nc-pace'] as $required) {
            $this->assertArrayHasKey($required, $entries);
        }
        foreach ($directory as $resource) {
            $this->assertStringStartsWith('https://', $resource['url']);
            $this->assertSame(str_starts_with($resource['id'], 'nc-'), $resource['nc']);
            $this->assertNotEmpty($resource['domains']);
            $link = "//*[@id='directory' and not(ancestor-or-self::*[@hidden])]//a[@href='{$resource['url']}']";
            $this->assertSame(1, $dom->query($link)->length);
            $this->assertSame('noopener noreferrer', $dom->evaluate("string($link/@rel)"));
            $text = $dom->evaluate("normalize-space($link/parent::li)");
            $this->assertStringContainsString($resource['description'], $text);
            if ($resource['phone'] !== '') {
                $this->assertStringContainsString($resource['phone'], $text);
                $this->assertMatchesRegularExpression('/^tel:\+1\d{10}$/', $dom->evaluate("string($link/parent::li/a[@class='aw-phone']/@href)"));
            }
        }
    }

    public function test_admin_preview_is_not_discoverable_from_public_pages_or_crawl_files(): void
    {
        $this->get('/tools/aging-well-review')->assertNotFound();
        $urls = [route('landing'), route('sitemap.xml'), route('llms.txt')];
        foreach (['raleigh-home-care', 'home-care-cost-raleigh-nc', 'raleigh-post-hospital-home-help'] as $slug) {
            $urls[] = route('seo.page', ['seoSlug' => $slug]);
        }
        foreach ($urls as $url) {
            $this->get($url)->assertOk()->assertDontSee('aging-well-review')->assertDontSee('The Aging Well Review');
        }
    }

    private function parse(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($doc);
    }
}
