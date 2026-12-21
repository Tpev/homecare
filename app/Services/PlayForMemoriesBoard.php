<?php

namespace App\Services;

use App\Models\MemoryPlayer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PlayForMemoriesBoard
{
    public function standings(MemoryPlayer $player, CarbonImmutable $date, string $period, int $page): array
    {
        $totals = DB::table('memory_days as d')->join('memory_players as p', 'p.id', '=', 'd.player_id')
            ->whereNotNull('p.registered_at')->where('p.listed', true)->whereNotNull('p.name')
            ->whereNotNull('d.score')->where('d.day', '<=', $date->toDateString())
            ->when($period === 'month', fn ($query) => $query->where('d.day', '>=', $date->startOfMonth()->toDateString()))
            ->groupBy('p.id', 'p.name', 'p.avatar')
            ->selectRaw('p.id, p.name, p.avatar, COUNT(*) AS days, SUM(d.score + d.bonus) AS points');

        $ranked = DB::query()->fromSub($totals, 'totals')->selectRaw('totals.*, RANK() OVER (ORDER BY points DESC) AS position_no');
        $rows = DB::query()->fromSub($ranked, 'ranked');
        $me = (clone $rows)->where('id', $player->id)->first();
        $results = $rows->orderByDesc('points')->orderBy('name')->orderBy('id')->simplePaginate(25, ['*'], 'page', $page);
        $format = static fn ($row) => [
            'name' => $row->name, 'avatar' => $row->avatar, 'rank' => (int) $row->position_no,
            'points' => (int) $row->points, 'days' => (int) $row->days, 'me' => (int) $row->id === $player->id,
        ];

        return [
            'entries' => array_map($format, $results->items()), 'me' => $me ? $format($me) : null,
            'next' => $results->hasMorePages(),
        ];
    }
}
