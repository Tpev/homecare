<?php

namespace App\Http\Controllers;

use App\Models\MemoryPlayer;
use App\Services\MemoryCompetition;
use App\Services\MemoryPuzzles;
use App\Services\MemoryScoring;
use App\Services\PlayForMemoriesBoard;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlayForMemoriesController extends Controller
{
    public function __construct(private readonly MemoryCompetition $competition) {}

    public function index(Request $request, MemoryPuzzles $puzzles): View
    {
        $date = $this->competition->today();
        $player = $request->attributes->get('memoryPlayer');
        $this->competition->visit($player, $date, $request->query('utm_source'));
        $day = $this->competition->game($date);
        $game = config('memories.games')[$day - 1] + $puzzles->tip($date->toDateString());
        $stats = $this->competition->stats($player, $date);
        $state = [
            'day' => $day, 'date' => $date->toDateString(), 'game' => $game,
            'reset' => $date->addDay()->getTimestamp(), 'serverTime' => time(), 'stats' => $stats,
            'registered' => $player->registered(), 'listed' => $player->listed,
        ];
        $avatars = MemoryPlayer::AVATARS;

        return view('play-for-memories', compact('date', 'day', 'game', 'stats', 'state', 'player', 'avatars'));
    }

    private function current(Request $request): CarbonImmutable
    {
        $today = $this->competition->today();
        if ($request->input('date') !== $today->toDateString() || $request->input('game') !== $this->competition->game($today)) {
            abort(409, 'This challenge has closed. Open today’s game to earn points.');
        }

        return $today;
    }

    public function start(Request $request, MemoryScoring $scoring): JsonResponse
    {
        $today = $this->current($request);
        $player = $request->attributes->get('memoryPlayer');
        $this->competition->visit($player, $today);
        $this->competition->days($player)->where('day', $today->toDateString())->increment('starts');

        return response()->json(['puzzle' => $scoring->puzzle($this->competition->game($today), $today->toDateString())]);
    }

    public function finish(Request $request, MemoryScoring $scoring): JsonResponse
    {
        $today = $this->current($request);
        $data = $request->validate([
            'proof' => ['required', 'list', 'max:2048'], 'score' => ['prohibited'], 'bonus' => ['prohibited'],
        ]);
        $player = $request->attributes->get('memoryPlayer');
        $score = $scoring->score($this->competition->game($today), $today->toDateString(), $data['proof']);
        $this->competition->finish($player, $today, $score);

        return response()->json(['score' => $score, 'stats' => $this->competition->stats($player, $today)]);
    }

    public function leaderboard(Request $request, PlayForMemoriesBoard $board): JsonResponse
    {
        $request->validate(['period' => 'sometimes|in:month,global', 'page' => 'sometimes|integer|min:1|max:100000']);

        return response()->json($board->standings(
            $request->attributes->get('memoryPlayer'), $this->competition->today(),
            $request->input('period', 'month'), $request->integer('page', 1)
        ));
    }

    public function archive(Request $request): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|min:1|max:1000']);
        $player = $request->attributes->get('memoryPlayer');
        $last = $this->competition->today()->subDays(1 + 14 * ($request->integer('page', 1) - 1));
        $records = $this->competition->days($player)
            ->whereBetween('day', [$last->subDays(13)->toDateString(), $last->toDateString()])->get()->keyBy('day');
        $days = [];
        for ($i = 0; $i < 14; $i++) {
            $day = $last->subDays($i);
            if ($day->toDateString() < MemoryCompetition::FIRST_DAY) {
                break;
            }
            $result = $records->get($day->toDateString());
            $game = $this->competition->game($day);
            $days[] = [
                'date' => $day->format('D, M j, Y'), 'game' => $game, 'name' => config('memories.games')[$game - 1]['name'],
                'points' => $result?->score === null ? null : $result->score + $result->bonus,
            ];
        }

        return response()->json(['days' => $days, 'next' => $last->subDays(14)->toDateString() >= MemoryCompetition::FIRST_DAY]);
    }

    public function action(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'string', Rule::in([...MemoryCompetition::CHANNELS, 'donate'])]]);
        DB::table('memory_actions')->insertOrIgnore([
            'player_id' => $request->attributes->get('memoryPlayer')->id,
            'day' => $this->competition->today()->toDateString(), 'action' => $data['action'],
        ]);

        return response()->json(['ok' => true]);
    }
}
