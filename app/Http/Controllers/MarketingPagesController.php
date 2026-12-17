<?php

namespace App\Http\Controllers;

use App\Models\CaregiverProfile;
use App\Services\Analytics\PageViewTracker;
use App\Services\FamilyAcquisition\FamilySignupAttribution;
use App\Support\CaregiverPrelaunch;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;

class MarketingPagesController extends Controller
{
    private const FAMILY_VARIANTS = ['a', 'b', 'c', 'd', 'e'];

    public function landing(Request $request, PageViewTracker $tracker): View|Response
    {
        if (! $request->user()) {
            app(FamilySignupAttribution::class)->capture($request);
        }

        return $this->trackedLandingResponse(
            request: $request,
            tracker: $tracker,
            view: 'marketing.landing',
            event: 'family',
            data: [
                'featuredCaregivers' => $this->featuredCaregivers(),
                'registeredCaregiverCount' => (int) DB::table('marketplace_statistics')
                    ->where('name', 'registered_caregivers')->value('value'),
            ],
        );
    }

    public function family(Request $request): RedirectResponse
    {
        // Keep old bookmarks and campaign attribution working after retiring the page.
        $query = $request->getQueryString();

        return redirect()->to(route('landing').($query ? '?'.$query : ''), 301);
    }

    public function getCare(Request $request, PageViewTracker $tracker): View|Response
    {
        return $this->trackedLandingResponse(
            request: $request,
            tracker: $tracker,
            view: 'marketing.family-callback',
            event: 'family'
        );
    }

    public function startCareRequest(Request $request): RedirectResponse
    {
        $validated = $request->validate(['type' => ['required', 'in:one_time,recurring']]);
        $request->session()->flash('homepage_care_request_type', $validated['type']);

        return redirect()->route('landing.request-care');
    }

    public function careRequest(Request $request): View
    {
        return view('marketing.care-request', [
            'initialType' => $request->session()->pull('homepage_care_request_type'),
        ]);
    }

    public function familyVariant(Request $request, string $variant): RedirectResponse
    {
        abort_unless(in_array($variant, self::FAMILY_VARIANTS, true), 404);

        return $this->family($request);
    }

    public function caregiver(Request $request, PageViewTracker $tracker): View|Response
    {
        return $this->trackedLandingResponse(
            request: $request,
            tracker: $tracker,
            view: 'marketing.caregiver',
            event: 'caregiver'
        );
    }

    public function about(): View
    {
        return view('marketing.about');
    }

    public function faq(): View
    {
        return view('marketing.faq', [
            'faqCategories' => config('marketing.faq_categories', []),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function trackedLandingResponse(Request $request, PageViewTracker $tracker, string $view, string $event, array $data = []): View|Response
    {
        $result = $event === 'caregiver'
            ? $tracker->trackCaregiverLandingView($request)
            : $tracker->trackFamilyLandingView($request);

        $response = response()->view($view, $data);

        if (($result['should_set_cookie'] ?? false) && ! empty($result['anon_id'])) {
            $response->cookie(
                Cookie::make(
                    (string) config('analytics.anon_cookie_name', 'hc_anon_id'),
                    $result['anon_id'],
                    (int) config('analytics.anon_cookie_days', 1825) * 24 * 60,
                    '/',
                    null,
                    app()->environment('production'),
                    true,
                    false,
                    'lax'
                )
            );
        }

        return $response;
    }

    /**
     * Use the same minimum public-profile requirements as caregiver search.
     * Draft, incomplete, or pre-launch profiles must never leak onto marketing pages.
     *
     * @return Collection<int, CaregiverProfile>
     */
    private function featuredCaregivers(): Collection
    {
        if (CaregiverPrelaunch::enabled()) {
            return collect();
        }

        return CaregiverProfile::query()
            ->discoverable()
            ->whereNotIn('caregiver_profiles.slug', config('marketplace.homepage_featured_caregiver_excluded_slugs', []))
            ->with(['user', 'skills', 'languages', 'availabilities'])
            ->where('status', 'active')
            ->where('is_accepting_new_clients', true)
            ->whereNotNull('slug')
            ->whereNotNull('bio')
            ->whereNotNull('platform_hourly_rate')
            ->whereNotNull('years_experience')
            ->whereNotNull('service_area_zip')
            ->whereNotNull('service_radius_miles')
            ->whereHas('skills')
            ->whereHas('languages')
            ->whereHas('availabilities')
            ->orderByDesc('top_caregiver')
            ->orderByDesc('average_rating')
            ->orderByDesc('reviews_count')
            ->orderByDesc('reliability_score')
            ->limit(3)
            ->get();
    }
}
