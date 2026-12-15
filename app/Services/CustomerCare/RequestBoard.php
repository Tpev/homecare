<?php

namespace App\Services\CustomerCare;

use App\Models\CareBooking;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Support\AdminCareRequestSchedule;
use App\Support\AdminCareRequestUpcomingPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class RequestBoard
{
    private const TABS = [
        'open' => 'Open', 'pending' => 'Pending', 'cancelled' => 'Cancelled',
        'expired' => 'Expired', 'filled' => 'Filled', 'closed' => 'Closed', 'all' => 'All',
    ];

    // This is a display grouping only. Never change the posting or run expiry
    // jobs from this screen. Known end times can precede the expiry job.
    private const BUCKET = "CASE
        WHEN visit_status = 'cancelled' OR care_requests.status = 'cancelled' THEN 'cancelled'
        WHEN visit_status IN ('completed', 'reviewed', 'disputed') THEN 'closed'
        WHEN visit_status IS NOT NULL THEN 'filled'
        WHEN care_requests.status = 'filled' AND request_type = 'recurring' AND (
            ongoing_plan = 0 OR (ongoing_plan IS NULL AND recurring_ends_on < ?)
        ) THEN 'closed'
        WHEN care_requests.status = 'open' AND (
            (request_type = 'one_time' AND requested_end_at <= ?) OR
            (request_type = 'recurring' AND recurring_ends_on < ?)
        ) THEN 'expired'
        WHEN care_requests.status = 'draft' THEN 'pending'
        ELSE care_requests.status END";

    private const PAGE_SIZE = 25;

    public function __construct(
        private AdminCareRequestUpcomingPaginator $upcoming,
        private AdminCareRequestSchedule $schedules,
        private RequestCalendar $calendar,
        private CaregiverPayService $pay,
    ) {}

    public function data(Request $http): array
    {
        $archived = $http->query('view') === 'archived';
        $layout = $http->query('layout') === 'calendar' ? 'calendar' : 'list';
        // Bookmarked searches and pages from the old inbox covered every status.
        // The new forms and pagination always carry the selected tab.
        $legacy = ! $http->has('status') && ($http->filled('search') || $http->has('requests'));
        $status = $this->option($http, 'status', array_keys(self::TABS), ($archived || $legacy) ? 'all' : 'open');
        $sorts = ['updated' => 'Last updated', 'soonest' => 'Starting soon', 'newest' => 'Newest first', 'oldest' => 'Oldest first', 'applicants' => 'Most applicants'];
        if ($archived || ! in_array($status, ['open', 'filled', 'all'], true)) {
            unset($sorts['soonest']);
        }
        $sort = $this->option($http, 'sort', array_keys($sorts), 'updated');
        $search = mb_substr(trim(is_string($http->query('search')) ? $http->query('search') : ''), 0, 120);
        $type = $this->option($http, 'type', ['one_time', 'recurring']);
        $managed = $this->option($http, 'managed', ['staff', 'family']);
        $applicants = $this->option($http, 'applicants', ['none', 'some', 'shortlisted']);
        $filters = array_filter(compact('search', 'type', 'managed', 'applicants'), fn ($value) => $value !== '');

        $now = now();
        $today = $now->toDateString();
        // A shared position can have several caregiver agreements. Keep it
        // filled until the last agreement ends, and count the source only once.
        $plans = CarePlan::query()
            ->leftJoin('care_arrangements', 'care_arrangements.id', '=', 'care_plans.care_arrangement_id')
            ->selectRaw('COALESCE(care_arrangements.source_care_request_id, care_plans.source_care_request_id) AS position_id')
            ->selectRaw("MAX(CASE WHEN care_plans.status IN ('ended', 'cancelled', 'declined', 'expired')
                OR care_plans.ends_on < ? THEN 0 ELSE 1 END) AS ongoing_plan", [$today])
            ->groupBy('position_id');

        // The unique current_request_id excludes visits released for replacement.
        $query = CareRequest::query()
            ->leftJoinSub(CareBooking::select('current_request_id', 'status as visit_status'), 'visit', 'current_request_id', '=', 'care_requests.id')
            ->leftJoinSub($plans, 'coverage', 'position_id', '=', 'care_requests.id')
            ->where('is_system_generated', false)
            ->when($archived, fn ($q) => $q->whereNotNull('staff_archived_at'), fn ($q) => $q->whereNull('staff_archived_at'))
            ->when($type, fn ($q) => $q->where('request_type', $type))
            ->when($managed, fn ($q) => $q->where('staff_managed', $managed === 'staff'));

        if ($search !== '') {
            $term = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function (Builder $match) use ($term, $search) {
                if (preg_match('/^#?([0-9]+)$/', $search, $id)) {
                    $match->whereKey((int) $id[1]);
                }
                $match->orWhere('title', 'like', $term)->orWhere('city', 'like', $term)
                    ->orWhere('zip', 'like', $term)->orWhere('state', 'like', $term)
                    ->orWhereHas('family', fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term));
            });
        }

        $active = fn ($q) => $q->whereIn('status', [CareRequestApplication::STATUS_APPLIED, CareRequestApplication::STATUS_SHORTLISTED]);
        $shortlisted = fn ($q) => $q->where('status', CareRequestApplication::STATUS_SHORTLISTED);
        match ($applicants) {
            'none' => $query->whereDoesntHave('applications', $active),
            'some' => $query->whereHas('applications', $active),
            'shortlisted' => $query->whereHas('applications', $shortlisted),
            default => null,
        };

        $cutoffs = [$today, $now, $today];
        $counts = (clone $query)->selectRaw(self::BUCKET.' as bucket, count(*) as total', $cutoffs)
            ->groupBy('bucket')->toBase()->pluck('total', 'bucket')->all();
        $counts['all'] = array_sum($counts);
        if ($status !== 'all') {
            $query->whereRaw(self::BUCKET.' = ?', [...$cutoffs, $status]);
        }

        $query->select('care_requests.*', 'visit_status')->selectRaw(self::BUCKET.' as bucket', $cutoffs)->with('family:id,name')
            ->withCount(['applications' => $active, 'applications as shortlisted_count' => $shortlisted]);
        $state = compact('status', 'layout', 'sort') + $filters;
        if ($archived) {
            $state['view'] = 'archived';
        }
        $tabs = self::TABS;
        $common = compact('archived', 'layout', 'status', 'sort', 'sorts', 'search', 'type', 'managed', 'applicants', 'filters', 'tabs', 'counts');
        if ($layout === 'calendar') {
            $calendar = $this->calendar->month($query, $http->query('date'), max(1, $http->integer('agenda')));
            $state['date'] = $calendar['date']->toDateString();

            return $common + compact('calendar', 'state');
        }

        if ($http->has('date')) {
            $state['date'] = $this->calendar->date($http->query('date'))->toDateString();
        }
        $query->with(AdminCareRequestSchedule::relations());
        $canViewPay = $http->user()->canAccessCareRequests();
        if ($canViewPay) {
            $query->with('careAssistancePricingAgreement:id,family_account_id,program,caregiver_gross_rate_cents');
        }
        if ($sort === 'soonest') {
            $requests = $this->upcoming->paginate($query, self::PAGE_SIZE, max(1, $http->integer('requests')))
                ->setPageName('requests');
        } else {
            match ($sort) {
                'newest' => $query->latest('created_at'),
                'oldest' => $query->oldest('created_at'),
                'applicants' => $query->orderByDesc('applications_count'),
                default => $query->latest('updated_at'),
            };
            $requests = $query->latest('id')->paginate(self::PAGE_SIZE, ['*'], 'requests', total: $counts[$status] ?? 0);
        }
        $requests->appends($state);
        $hourlyOffers = $canViewPay ? $this->pay->hourlyOffers($requests->getCollection()) : null;
        $schedules = $requests->getCollection()->mapWithKeys(fn (CareRequest $item) => [$item->id => $this->schedules->present($item)]);

        return $common + compact('requests', 'schedules', 'state', 'hourlyOffers');
    }

    private function option(Request $http, string $key, array $allowed, string $fallback = ''): string
    {
        $value = $http->query($key);

        return in_array($value, $allowed, true) ? $value : $fallback;
    }
}
