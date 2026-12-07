<?php

namespace App\Services\CustomerCare;

use App\Models\CareArrangementNeed;
use App\Models\CareBooking;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\ContinuousCoverageShift;
use App\Support\WeeklySchedule;
use Illuminate\Support\Carbon;

/** Read-only, day-level information. Never used to determine action eligibility. */
class CaregiverWeekdayShifts
{
    public function forCaregivers(CareRequest $request, array $caregiverIds): array
    {
        $caregiverIds = array_values(array_unique(array_filter($caregiverIds)));
        $window = $this->requestWindow($request);
        if ($caregiverIds === [] || $window === null) {
            return [];
        }
        [$from, $through, $days] = $window;
        $result = [];
        foreach ($caregiverIds as $id) {
            $result[$id] = array_fill_keys($days, null);
        }

        // Fetch the displayed caregivers together, including commitments to other families.
        $bookings = CareBooking::query()
            ->with('family:id,name')
            ->whereIn('caregiver_user_id', $caregiverIds)
            ->whereNull('replacement_released_at')
            ->whereIn('status', [CareBooking::STATUS_SCHEDULED, CareBooking::STATUS_IN_PROGRESS, CareBooking::STATUS_PAUSED])
            ->whereNotNull('scheduled_start_at')
            ->where('scheduled_end_at', '>', $from)
            ->when($through, fn ($q) => $q->where('scheduled_start_at', '<', $through))
            ->orderBy('scheduled_start_at')->get();
        foreach ($bookings as $booking) {
            $this->record($result[$booking->caregiver_user_id], $booking->scheduled_start_at, $booking->scheduled_end_at,
                $from, $through, $booking->care_plan_id ? 'Recurring care visit' : 'Existing shift', $booking->family?->name);
        }

        $shifts = ContinuousCoverageShift::query()
            ->with(['plan:id,family_user_id', 'plan.family:id,name'])
            ->whereIn('assigned_caregiver_user_id', $caregiverIds)
            ->whereIn('status', [ContinuousCoverageShift::STATUS_CONFIRMED, ContinuousCoverageShift::STATUS_IN_PROGRESS,
                ContinuousCoverageShift::STATUS_PAYMENT_ATTENTION, ContinuousCoverageShift::STATUS_AWAITING_FAMILY])
            ->whereNull('released_at')
            ->where('scheduled_end_at', '>', $from)
            ->when($through, fn ($q) => $q->where('scheduled_start_at', '<', $through))
            ->orderBy('scheduled_start_at')->get();
        foreach ($shifts as $shift) {
            $this->record($result[$shift->assigned_caregiver_user_id], $shift->scheduled_start_at, $shift->scheduled_end_at,
                $from, $through, 'Continuous coverage shift', $shift->plan?->family?->name);
        }

        $plans = CarePlan::query()->with('family:id,name')->whereIn('caregiver_user_id', $caregiverIds)
            ->whereIn('status', [CarePlan::STATUS_ACTIVE, CarePlan::STATUS_PAYMENT_ATTENTION, CarePlan::STATUS_PAUSED])
            ->whereNotNull('starts_on')->get();

        // Materialized visits are authoritative, including skips, replacements and moved visits.
        $existing = CareBooking::query()->whereIn('care_plan_id', $plans->modelKeys())
            ->where(fn ($q) => $q->whereNull('plan_visit_kind')->orWhere('plan_visit_kind', 'regular'))
            ->get()->groupBy('care_plan_id');
        $needs = CareArrangementNeed::query()->whereIn('care_arrangement_id', $plans->pluck('care_arrangement_id')->filter())
            ->where('starts_at', '>=', $from->copy()->subDay())
            ->when($through, fn ($q) => $q->where('starts_at', '<', $through->copy()->addDay()))
            ->get()->groupBy('care_arrangement_id');

        foreach ($plans as $plan) {
            $timezone = $plan->timezone ?: config('app.timezone');
            $start = Carbon::parse($plan->starts_on->toDateString(), $timezone)
                ->max($from->copy()->setTimezone($timezone)->subDay()->startOfDay());
            $end = $plan->ends_on ? Carbon::parse($plan->ends_on->toDateString(), $timezone)->endOfDay() : null;
            if ($through && (! $end || $end->gt($through))) {
                $end = $through->copy()->setTimezone($timezone);
            }
            $pause = $plan->pause_starts_on?->toDateString();
            $resume = $plan->resumes_on?->toDateString();
            if ($plan->status === CarePlan::STATUS_PAUSED && ! $pause) {
                if (! $resume) {
                    continue;
                }
                $start = $start->max(Carbon::parse($resume, $timezone));
            }
            $overrides = [];
            foreach ($existing->get($plan->id, collect()) as $booking) {
                if ($booking->occurrence_key) {
                    $overrides[$booking->occurrence_key] = true;
                }
                if ($booking->scheduled_start_at) {
                    $overrides['at:'.$booking->scheduled_start_at->toDateTimeString()] = true;
                }
            }
            $suppressed = [];
            foreach ($needs->get($plan->care_arrangement_id, collect()) as $need) {
                if ($need->status === 'waived' || in_array($plan->id, $need->suppressed_plan_ids ?? [])) {
                    $suppressed[$need->starts_at->toDateTimeString()] = true;
                }
            }

            foreach ($plan->weeklyScheduleSlots() as $slot) {
                // Look for one example per requested weekday, beyond the generated visit window.
                foreach ($days as $day) {
                    if ($timezone === config('app.timezone') && $slot['day'] !== $day) {
                        continue;
                    }
                    $date = $start->copy();
                    $date->addDays(($slot['day'] - $date->dayOfWeek + 7) % 7);
                    $ordinaryWeeks = 0;
                    while ((! $end || $date->lte($end)) && $ordinaryWeeks < 54) {
                        if ($pause && $date->toDateString() >= $pause && (! $resume || $date->toDateString() < $resume)) {
                            if (! $resume) {
                                break;
                            }
                            $date = Carbon::parse($resume, $timezone);
                            $date->addDays(($slot['day'] - $date->dayOfWeek + 7) % 7);

                            continue;
                        }
                        $shiftStart = $date->copy()->setTimeFromTimeString($slot['start_time'])->setTimezone(config('app.timezone'));
                        $shiftEnd = $date->copy()->setTimeFromTimeString($slot['end_time'])->setTimezone(config('app.timezone'));
                        $key = 'regular-care:'.$plan->id.':regular:'.$date->toDateString().':'.$slot['start_time'];
                        if (! isset($overrides[$key]) && ! isset($overrides['at:'.$shiftStart->toDateTimeString()])
                            && ! isset($suppressed[$shiftStart->toDateTimeString()])) {
                            $match = [$day => null];
                            $this->record($match, $shiftStart, $shiftEnd, $from, $through, 'Recurring care commitment', $plan->family?->name);
                            if ($match[$day]) {
                                $this->keepEarliest($result[$plan->caregiver_user_id][$day], $match[$day]);
                                break;
                            }
                            // A full annual cycle covers weekday changes caused by timezone/DST
                            // differences. Exceptions and pauses do not consume this cycle.
                            $ordinaryWeeks++;
                        }
                        $date->addWeek();
                    }
                }
            }
        }

        return collect($result)->map(function (array $matches): array {
            $days = [];
            foreach ($matches as $day => $detail) {
                $days[] = ['day' => $day, 'label' => WeeklySchedule::DAY_LABELS[$day], 'busy' => $detail !== null, 'detail' => $detail];
            }

            return ['days' => $days, 'busy_count' => count(array_filter($matches))];
        })->all();
    }

    private function requestWindow(CareRequest $request): ?array
    {
        if ($request->isRecurring()) {
            $from = ($request->recurring_starts_on?->copy() ?? today())->startOfDay()->max(today());
            $through = $request->recurring_ends_on?->copy()->addDay()->startOfDay();
            $days = WeeklySchedule::days($request->recurringScheduleSlots());
        } else {
            if (! $request->requested_start_at || ! $request->requested_end_at) {
                return null;
            }
            $from = $request->requested_start_at->copy()->startOfDay()->max(today());
            $through = $request->requested_end_at->copy()->subSecond()->addDay()->startOfDay();
            $days = [];
            for ($date = $from->copy(); $date->lt($through) && count($days) < 7; $date->addDay()) {
                $days[$date->dayOfWeek] = $date->dayOfWeek;
            }
            $days = array_values($days);
        }
        if ($days === [] || ($through && $through->lte($from))) {
            return null;
        }
        usort($days, fn ($a, $b) => (($a + 6) % 7) <=> (($b + 6) % 7));

        return [$from, $through, $days];
    }

    private function record(array &$days, Carbon $start, Carbon $end, Carbon $from, ?Carbon $through, string $kind, ?string $customerName): void
    {
        if ($end->lte($from) || ($through && $start->gte($through)) || $end->lte($start)) {
            return;
        }
        $date = $start->copy()->max($from->copy())->startOfDay();
        $last = $end->copy()->subSecond()->startOfDay();
        if ($through) {
            $last = $last->min($through->copy()->subSecond()->startOfDay());
        }
        // Seven dates suffice to mark every weekday touched by a long/overnight shift.
        for ($count = 0; $date->lte($last) && $count < 7; $date->addDay(), $count++) {
            $day = $date->dayOfWeek;
            if (array_key_exists($day, $days)) {
                $this->keepEarliest($days[$day], [
                    'date' => $date->format('D, M j, Y'),
                    'start' => $start->toDateTimeString(),
                    'hours' => $start->format('M j, g:i A').' – '.$end->format('M j, g:i A T'),
                    'kind' => $kind,
                    'customer_name' => trim((string) $customerName) ?: 'Name unavailable',
                ]);
            }
        }
    }

    private function keepEarliest(?array &$current, array $detail): void
    {
        if ($current === null || $detail['start'] < $current['start']) {
            $current = $detail;
        }
    }
}
