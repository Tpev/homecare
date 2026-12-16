<?php

namespace Tests\Feature\Marketing;

use App\Services\HomeCareActivities;
use App\Services\HomeCareAssessment;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeCareAssessmentSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_page_and_social_cards_share_clean_canonical_metadata(): void
    {
        $dom = $this->publicPage();
        $url = route('home-care-assessment.index');
        foreach (['//h1', '//title', '//link[@rel="canonical"]', '//meta[@name="description"]', '//meta[@name="robots"]'] as $path) {
            $this->assertSame(1, $dom->query($path)->length, $path);
        }
        $this->assertSame($url, $dom->evaluate('string(//link[@rel="canonical"]/@href)'));
        $title = $dom->evaluate('string(//title)');
        $this->assertSame('Is it time for home care?', $dom->evaluate('normalize-space(//h1)'));
        $description = $dom->evaluate('string(//meta[@name="description"]/@content)');
        $this->assertStringContainsString('home care assessment', strtolower($title));
        $this->assertNotEmpty($description);

        $path = 'images/marketing/assessment/home-care-assessment.jpg';
        $image = getimagesize(public_path($path));
        $this->assertSame([1200, 630, 'image/jpeg'], [$image[0], $image[1], $image['mime']]);
        $alt = $dom->evaluate('string(//meta[@property="og:image:alt"]/@content)');
        $this->assertNotEmpty($alt);
        foreach ([
            'robots' => 'index,follow,max-image-preview:large',
            'og:url' => $url,
            'og:title' => $title,
            'twitter:title' => $title,
            'og:description' => $description,
            'twitter:description' => $description,
            'og:image' => asset($path),
            'twitter:image' => asset($path),
            'og:image:width' => (string) $image[0],
            'og:image:height' => (string) $image[1],
            'og:image:type' => $image['mime'],
            'twitter:image:alt' => $alt,
            'twitter:card' => 'summary_large_image',
        ] as $key => $expected) {
            $attribute = str_starts_with($key, 'og:') ? 'property' : 'name';
            $this->assertSame($expected, $dom->evaluate("string(//meta[@$attribute='$key']/@content)"), $key);
        }
    }

    public function test_search_graph_matches_the_free_tool_and_public_answers(): void
    {
        $dom = $this->publicPage();
        $json = $dom->evaluate('string(//script[@type="application/ld+json"])');
        $schema = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('https://schema.org', $schema['@context']);
        $this->assertStringNotContainsString('utm_source', $json);
        $nodes = collect($schema['@graph'])->keyBy('@type');
        foreach (['WebPage', 'WebApplication', 'Organization', 'ImageObject', 'BreadcrumbList', 'FAQPage'] as $type) {
            $this->assertTrue($nodes->has($type), $type);
        }
        $url = route('home-care-assessment.index');
        $this->assertSame($url, $nodes['WebPage']['url']);
        $this->assertSame($dom->evaluate('string(//title)'), $nodes['WebPage']['name']);
        $this->assertEqualsCanonicalizing(array_values(HomeCareActivities::SOURCES), $nodes['WebPage']['citation']);
        $this->assertSame($dom->evaluate('string(//meta[@name="description"]/@content)'), $nodes['WebPage']['description']);
        $this->assertSame('LoLo Care', $nodes['Organization']['name']);
        $this->assertSame($url, collect($nodes['BreadcrumbList']['itemListElement'])->last()['item']);
        $this->assertSame($dom->evaluate('string(//meta[@property="og:image"]/@content)'), $nodes['ImageObject']['contentUrl'] ?? $nodes['ImageObject']['url']);
        $this->assertEquals(0, $nodes['WebApplication']['offers']['price']);

        $visible = $dom->evaluate('normalize-space(//*[@id="faq" and not(ancestor-or-self::dialog or ancestor-or-self::*[@hidden])])');
        $this->assertNotEmpty($nodes['FAQPage']['mainEntity']);
        foreach ($nodes['FAQPage']['mainEntity'] as $question) {
            $this->assertSame('Question', $question['@type']);
            $this->assertSame('Answer', $question['acceptedAnswer']['@type']);
            $this->assertStringContainsString($question['name'], $visible);
            $this->assertStringContainsString($question['acceptedAnswer']['text'], $visible);
        }
    }

    public function test_guides_sources_and_discovery_files_are_available_without_completing_the_wizard(): void
    {
        $dom = $this->publicPage();
        $links = $dom->query('//a[@href and not(ancestor::dialog or ancestor-or-self::*[@hidden])]/@href');
        $urls = array_map(fn ($node) => $node->nodeValue, iterator_to_array($links));
        foreach (['raleigh-home-care', 'home-care-cost-raleigh-nc'] as $slug) {
            $this->assertContains(route('seo.page', ['seoSlug' => $slug]), $urls);
        }
        foreach (HomeCareActivities::SOURCES as $source) {
            $this->assertContains($source, $urls);
        }

        $url = route('home-care-assessment.index');
        $this->get(route('seo.page', ['seoSlug' => 'raleigh-home-care']))->assertOk()->assertSee('href="'.$url.'"', false);
        $sitemap = $this->get(route('sitemap.xml'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($sitemap, '<loc>'.$url.'</loc>'));
        $this->assertStringNotContainsString($url.'/', $sitemap);
        $this->get(route('llms.txt'))->assertOk()->assertSee(']('.$url.')', false)->assertDontSee($url.'/', false);
        $robots = $this->get(route('robots.txt'))->assertOk()->assertSee('User-agent: OAI-SearchBot')->getContent();
        $this->assertDoesNotMatchRegularExpression('~^Disallow: /(?:tools/?|tools/home-care-assessment)?\s*$~mi', $robots);
    }

    public function test_all_personalized_responses_are_excluded_from_indexing_and_caching(): void
    {
        config(['mail.default' => 'array']);
        $assessment = ['answers' => HomeCareAssessment::sampleAnswers()];
        $contact = ['name' => 'Avery', 'email' => 'reader@example.test', 'zip' => '27601'];
        foreach ([
            'preview' => $assessment,
            'contact' => $contact,
            'report' => $assessment,
            'email' => $assessment + ['email' => $contact['email']],
            'download' => $assessment,
        ] as $action => $payload) {
            $response = $this->postJson(route('home-care-assessment.'.$action), $payload)
                ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $this->assertTrue($response->headers->hasCacheControlDirective('private'), $action);
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), $action);
        }
    }

    private function publicPage(): DOMXPath
    {
        $response = $this->get(route('home-care-assessment.index').'?utm_source=community&gclid=example')
            ->assertOk()->assertHeaderMissing('X-Robots-Tag');
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
