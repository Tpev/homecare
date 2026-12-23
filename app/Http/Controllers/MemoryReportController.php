<?php

namespace App\Http\Controllers;

use App\Models\MemoryPlayer;
use App\Services\MemoryCompetition;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MemoryReportController extends Controller
{
    public function __invoke(Request $request, MemoryCompetition $competition): Response
    {
        $periods = ['today' => 'Today', '7' => '7 days', '30' => '30 days', 'all' => 'All time'];
        $period = $request->query('period', '7');
        abort_unless(is_string($period) && isset($periods[$period]), 404);
        $view = $request->query('view', 'overview');
        abort_unless(in_array($view, ['overview', 'users'], true), 404);
        $today = $competition->today();
        $from = match ($period) {
            'today' => $today,
            'all' => null,
            default => $today->subDays((int) $period - 1),
        };
        $during = fn (Builder $query) => $query
            ->where('day', '<=', $today->toDateString())
            ->when($from, fn ($query) => $query->where('day', '>=', $from->toDateString()));
        $days = $during(DB::table('memory_days'));
        $registered = fn ($query) => $query
            ->where('registered_at', '<', $today->addDay()->setTimezone(config('app.timezone')))
            ->when($from, fn ($query) => $query->where('registered_at', '>=', $from->setTimezone(config('app.timezone'))));

        $data = $view === 'users'
            ? $this->users($request, $period, $days, $registered)
            : $this->overview($period, $days, $registered(DB::table('memory_players'))->count(), $during(DB::table('memory_actions')));

        return response()->view('memories.report', compact('periods', 'period', 'today', 'from', 'view') + $data, 200, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function overview(string $period, Builder $days, int $registrations, Builder $events): array
    {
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

        $actions = $events->selectRaw('action, COUNT(*) AS hits')
            ->groupBy('action')->pluck('hits', 'action');
        $arrivals = $days->whereNotNull('source')->selectRaw('source, COUNT(*) AS hits')
            ->groupBy('source')->pluck('hits', 'source');
        $channels = MemoryCompetition::CHANNELS;
        $invites = $actions->only($channels)->sum();

        return compact('registrations', 'totals', 'games', 'daily', 'actions', 'arrivals', 'channels', 'invites');
    }

    private function users(Request $request, string $period, Builder $days, Closure $registered): array
    {
        $types = ['all' => 'All users', 'registered' => 'Registered', 'guests' => 'Guests'];
        $activity = ['all' => 'All activity', 'played' => 'Started', 'completed' => 'Completed', 'visits' => 'Not started'];
        $type = $request->query('type', 'all');
        $status = $request->query('activity', 'all');
        $search = $request->query('q', '');
        abort_unless(is_string($type) && isset($types[$type]) && is_string($status) && isset($activity[$status]), 404);
        abort_unless(is_string($search) && mb_strlen($search) <= 64, 400);
        $search = Str::squish($search);

        // One row per identity, even with replays. A returning sign-in can leave an
        // empty guest behind when today's activity transfers to the existing account.
        $summary = $days->groupBy('player_id')->selectRaw('
            player_id, MAX(day) AS last_visit,
            SUM(CASE WHEN starts > 0 THEN 1 ELSE 0 END) AS started,
            COUNT(score) AS completed, SUM(score + bonus) AS points
        ');
        $users = MemoryPlayer::query()
            ->leftJoinSub($summary, 'activity', 'activity.player_id', '=', 'memory_players.id')
            ->select(['memory_players.id', 'name', 'email', 'avatar', 'registered_at', 'listed', 'last_visit', 'started', 'completed', 'points'])
            ->where(fn ($query) => $query->whereNotNull('last_visit')->orWhere($registered))
            ->when($type === 'registered', fn ($query) => $query->whereNotNull('registered_at'))
            ->when($type === 'guests', fn ($query) => $query->whereNull('registered_at'))
            ->when($status === 'played', fn ($query) => $query->where('started', '>', 0))
            ->when($status === 'completed', fn ($query) => $query->where('completed', '>', 0))
            ->when($status === 'visits', fn ($query) => $query->whereRaw('COALESCE(started, 0) = 0'))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($match) use ($search) {
                    $match->whereRaw('INSTR(name_key, ?) > 0', [Str::lower($search)]);
                    if (preg_match('/^#?([0-9]+)$/D', $search, $number)) {
                        $match->orWhere('memory_players.id', $number[1]);
                    }
                });
            })
            ->orderByDesc('last_visit')->orderByDesc('memory_players.id')
            ->paginate(25);
        $filters = ['type' => $type, 'activity' => $status, 'q' => $search];
        $users->appends(['period' => $period, 'view' => 'users'] + $filters)->fragment('users');

        return compact('users', 'types', 'activity', 'filters');
    }
}
