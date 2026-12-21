<?php

namespace Tests\Feature\Marketing;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemoryFooterTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_homepages_link_to_the_public_daily_challenge_in_the_footer(): void
    {
        config(['memories.discoverable' => true]);
        $url = route('play-for-memories');
        foreach (['/', '/caregivers'] as $path) {
            $document = new DOMDocument;
            $document->loadHTML($this->get($path)->assertOk()->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $links = (new DOMXPath($document))->query("//footer//a[@href='$url']");
            $this->assertSame(1, $links->length, $path);
            $this->assertStringContainsString('Play for Memories', $links->item(0)->textContent);
            $this->assertStringContainsString('Alzheimer', $links->item(0)->textContent);
        }
    }

    public function test_an_unlisted_challenge_is_omitted_from_both_homepages(): void
    {
        config(['memories.discoverable' => false]);
        foreach (['/', '/caregivers'] as $path) {
            $this->get($path)->assertOk()->assertDontSee(route('play-for-memories'));
        }
    }
}
