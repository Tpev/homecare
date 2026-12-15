<?php

namespace App\Services\CustomerCare;

use App\Models\CareRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class RequestCalendar
{
    private const PAGE_SIZE = 15;

    /**
     * Count requested starts, not generated bookings. Only hydrate families and
     * applicant totals for the visible agenda, even for long-running requests.
     */
    public function month(Builder $query, mixed $selected, int $page): array
    {
        $date = $this->date($selected);
        $first = $date->startOfMonth();
        $last = $date->endOfMonth()->startOfDay();
        $days = [];
        for ($day = $first; $day <= $last; $day = $day->addDay()) {
            $days[$day->day] = 0;
        }
        $times = [];
        $month = (clone $query)->setEagerLoads([])->select([
            'id', 'request_type', 'requested_start_at', 'requested_end_at',
            'recurring_schedule', 'recurring_days', 'recurring_start_time', 'recurring_end_time',
            'recurring_starts_on', 'recurring_ends_on',
        ])->where(fn ($range) => $range
            ->where(fn ($once) => $once->where('request_type', CareRequest::TYPE_ONE_TIME)
                ->where('requested_start_at', '>=', $first)->where('requested_start_at', '<', $last->addDay()))
            ->orWhere(fn ($weekly) => $weekly->where('request_type', CareRequest::TYPE_RECURRING)
                ->where('recurring_starts_on', '<', $last->addDay()->toDateString())
                ->where(fn ($end) => $end->whereNull('recurring_ends_on')->orWhere('recurring_ends_on', '>=', $first->toDateString()))));

        foreach ($month->lazyById(250) as $request) {
            if (! $request->isRecurring()) {
                $start = $request->requested_start_at;
                $days[$start->day]++;
                if ($start->isSameDay($date)) {
                    $times[$request->id] = [$start, $request->requested_end_at];
                }

                continue;
            }

            $from = max($first, $request->recurring_starts_on->toImmutable());
            $until = min($last, $request->recurring_ends_on?->toImmutable() ?? $last);
            foreach ($request->recurringScheduleSlots() as $slot) {
                $next = $from->addDays(($slot['day'] - $from->dayOfWeek + 7) % 7);
                for (; $next <= $until; $next = $next->addWeek()) {
                    $days[$next->day]++;
                    if ($next->isSameDay($date)) {
                        $times[$request->id] = [
                            $date->setTimeFromTimeString($slot['start_time']),
                            $date->setTimeFromTimeString($slot['end_time']),
                        ];
                    }
                }
            }
        }

        uasort($times, fn ($a, $b) => $a[0] <=> $b[0]);
        $total = count($times);
        $page = min($page, max(1, (int) ceil($total / self::PAGE_SIZE)));
        $times = array_slice($times, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE, true);
        $positions = array_flip(array_keys($times));
        $items = $query->whereKey(array_keys($times))->get()->sortBy(fn ($item) => $positions[$item->id])->values();
        $agenda = new LengthAwarePaginator($items, $total, self::PAGE_SIZE, $page, [
            'path' => route('customer-care.index'), 'pageName' => 'agenda',
        ]);

        return compact('date', 'first', 'last', 'days', 'times', 'agenda');
    }

    public function date(mixed $value): CarbonImmutable
    {
        if (is_string($value) && preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return CarbonImmutable::parse($value)->startOfDay();
        }

        return CarbonImmutable::today();
    }
}
