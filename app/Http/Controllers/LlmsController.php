<?php

namespace App\Http\Controllers;

use App\Models\BlogPost;
use App\Models\ContentCategory;
use App\Services\Content\PublicBlogPresenter;
use Illuminate\Http\Response;

class LlmsController extends Controller
{
    public function index(PublicBlogPresenter $presenter): Response
    {
        $pillarSlugs = [
            'aging-at-home-raleigh-everyday-support-plan',
            'home-care-cary-nc-flexible-daily-support',
            'help-at-home-apex-nc-first-visit-checklist',
            'wake-county-home-care-options-family-guide',
            'home-care-durham-nc-non-medical-help-guide',
        ];
        $recentIds = BlogPost::published()->latest('first_published_at')->limit(30)->pluck('id');
        $posts = BlogPost::published()
            ->with('publishedRevision')
            ->where(fn ($query) => $query->whereIn('slug', $pillarSlugs)->orWhereIn('id', $recentIds))
            ->latest('first_published_at')
            ->get();
        $items = $presenter->presentMany($posts);
        $lines = [
            '# LoLo Care',
            '',
            '> LoLo Care is a Raleigh, North Carolina marketplace where families can find and coordinate independent caregivers for flexible, non-medical support at home.',
            '',
            'LoLo Care supports companionship, meal preparation, errands, transportation assistance, light housekeeping, respite, supervision, reminders, and daily routines. LoLo Care is not a medical provider or emergency service. Families review and choose caregivers; availability varies.',
            '',
            '## Primary pages',
            '',
            '- [LoLo Care home]('.route('landing').'): Service overview.',
            '- [Find care]('.route('landing.get-care').'): Arrange support for your family.',
            '- [Free home care assessment]('.route('home-care-assessment.index').') is a five-minute planning tool for older adults and families. It scores assistance with 12 daily activities on a 0–24 scale and separately estimates extra weekly hours from gaps in support. The public page includes a worked example, sources and common questions. The full report requires contact details. This is not a clinical or benefits assessment.',
            '- [Care assistance]('.route('care-assistance.index').'): Apply for non-medical home care at $23 per hour for approved applicants facing financial hardship. Reviews usually take about five business days.',
            '- [For caregivers]('.route('landing.caregiver').'): Information for independent caregivers.',
            '- [Reviewed resource center]('.route('blog.index').'): Sourced and maintained care guidance.',
            '- [Atom feed]('.route('blog.feed').'): Recently published and updated guides.',
            ...(config('memories.discoverable') ? [
                '- [Play for Memories]('.route('play-for-memories').') is a free daily game from LoLo Care supporting Alzheimer’s awareness. Guests can play without signing up. The challenge changes at midnight Eastern time. Players may join monthly and all-time leaderboards. Donations go directly to the Alzheimer’s Association.',
            ] : []),
            '',
            '## Reviewed resource categories',
            '',
        ];

        foreach (ContentCategory::active()->orderBy('sort_order')->get()->filter(fn (ContentCategory $category): bool => BlogPost::published()->publishedInCategory($category->id)->exists()) as $category) {
            $lines[] = '- ['.$category->name.']('.route('blog.category', $category).'): '.trim((string) $category->description);
        }

        $lines[] = '';
        $lines[] = '## Reviewed articles';
        $lines[] = '';
        foreach ($items as $post) {
            $byline = $post['author'] ? ' By '.$post['author']->name.'.' : '';
            $lines[] = '- ['.$post['title'].']('.$post['url'].'): '.$post['excerpt'].$byline;
        }

        $lines = array_merge($lines, [
            '', '## Policies and machine discovery', '',
            '- [Legal documents]('.route('legal.index').'): Terms, privacy, payments, and safety policies.',
            '- [Privacy policy]('.route('legal.show', ['slug' => 'privacy-policy']).'): How LoLo Care collects, uses, and protects information.',
            '- [Safety policy]('.route('legal.show', ['slug' => 'safety-policy']).'): Platform scope, safety expectations, and emergency boundaries.',
            '- [XML sitemap]('.route('sitemap.xml').'): Canonical public and indexable URLs with truthful modification dates.',
            '',
            'Only published articles that pass the CMS readiness checks are listed here. Drafts and archived articles are excluded.',
        ]);

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=900',
        ]);
    }
}
