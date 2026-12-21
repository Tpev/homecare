<?php

namespace App\Http\Controllers;

use App\Services\MemoryCompetition;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class MemoryReportController extends Controller
{
    public function __invoke(Request $request, MemoryCompetition $competition): Response
    {
        $periods = ['today' => 'Today', '7' => '7 days', '30' => '30 days', 'all' => 'All time'];
        $period = $request->query('period', '7');
        abort_unless(is_string($period) && isset($periods[$period]), 404);
        $today = $competition->today();
        $from = match ($period) {
            'today' => $today,
            'all' => null,
            default => $today->subDays((int) $period - 1),
        };
        $during = fn ($query) => $query
            ->where('day', '<=', $today->toDateString())
            ->when($from, fn ($query) => $query->where('day', '>=', $from->toDateString()));
        $days = $during(DB::table('memory_days'));
        $registrations = DB::table('memory_players')
            ->where('registered_at', '<', $today->addDay()->setTimezone(config('app.timezone')))
            ->when($from, fn ($query) => $query->where('registered_at', '>=', $from->setTimezone(config('app.timezone'))))
            ->count();

        // A replay adds an attempt. It cannot raise the number of completed daily challenges.
        $activity = (clone $days)->selectRaw('
            COUNT(DISTINCT player_id) AS visitors,
            COUNT(DISTINCT CASE WHEN starts > 0 THEN player_id END) AS players,
            SUM(starts) AS attempts,
            SUM(finishes) AS finishes,
            SUM(CASE WHEN starts > 0 THEN 1 ELSE 0 END) AS started,
            COUNT(score) AS completed,
            SUM(CASE WHEN score = 100 THEN 1 ELSE 0 END) AS perfect,
            AVG(score) AS average
        ');
        $totals = (clone $activity)->first();
        $games = (clone $activity)->addSelect('game')->groupBy('game')->orderByDesc('started')->orderBy('game')->get();
        $daily = $activity->addSelect(['day', 'game'])->groupBy('day', 'game')
            ->orderByDesc('day')->simplePaginate(30)->appends(['period' => $period]);

        $actions = $during(DB::table('memory_actions'))->selectRaw('action, COUNT(*) AS hits')
            ->groupBy('action')->pluck('hits', 'action');
        $arrivals = $days->whereNotNull('source')->selectRaw('source, COUNT(*) AS hits')
            ->groupBy('source')->pluck('hits', 'source');
        $channels = MemoryCompetition::CHANNELS;
        $invites = $actions->only($channels)->sum();

        return response()->view('memories.report', compact(
            'periods', 'period', 'today', 'from', 'registrations', 'totals', 'games', 'daily',
            'actions', 'arrivals', 'channels', 'invites'
        ), 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
