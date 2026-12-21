<?php

namespace App\Services;

use App\Models\MemoryPlayer;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MemoryCompetition
{
    public const ZONE = 'America/New_York';

    public const FIRST_DAY = '2026-12-21';

    public const YEAR_LENGTH = 365;

    public const CHANNELS = ['facebook', 'instagram', 'email', 'native', 'copy'];

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONE)->startOfDay();
    }

    public function game(CarbonImmutable $date): int
    {
        return 1 + self::dayIndex($date->toDateString()) % 10;
    }

    public static function dayIndex(string $date): int
    {
        // Compare local calendar labels in UTC so daylight saving never shifts a puzzle.
        $zone = new DateTimeZone('UTC');
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if (! $day || $day->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['date' => 'This challenge is unavailable.']);
        }
        $offset = (int) (new DateTimeImmutable(self::FIRST_DAY, $zone))->diff($day)->format('%r%a');

        return (($offset % self::YEAR_LENGTH) + self::YEAR_LENGTH) % self::YEAR_LENGTH;
    }

    public function days(MemoryPlayer $player): Builder
    {
        return DB::table('memory_days')->where('player_id', $player->id);
    }

    public function visit(MemoryPlayer $player, CarbonImmutable $date, mixed $source = null): void
    {
        $key = ['player_id' => $player->id, 'day' => $date->toDateString()];
        $channel = in_array($source, self::CHANNELS, true) ? $source : null;
        DB::table('memory_days')->insertOrIgnore($key + ['game' => $this->game($date), 'source' => $channel]);
        if ($channel) {
            DB::table('memory_days')->where($key)->whereNull('source')->update(['source' => $channel]);
        }
    }

    public function stats(MemoryPlayer $player, CarbonImmutable $date): array
    {
        $records = $this->days($player)->whereNotNull('score')->where('day', '<=', $date->toDateString());
        $stats = (clone $records)->selectRaw('COUNT(*) AS played, SUM(score + bonus) AS points, MAX(streak) AS longest,
            SUM(CASE WHEN day >= ? THEN score + bonus ELSE 0 END) AS monthly', [$date->startOfMonth()->toDateString()])->first();
        $recent = $records->where('day', '>=', $date->subDays(6)->toDateString())->get()->keyBy('day');
        $today = $recent->get($date->toDateString());
        $previous = $recent->get($date->subDay()->toDateString());

        return [
            'played' => (int) $stats->played, 'points' => (int) $stats->points,
            'monthly' => (int) $stats->monthly, 'longest' => (int) $stats->longest,
            'streak' => (int) ($today->streak ?? $previous->streak ?? 0),
            'score' => $today?->score, 'bonus' => (int) ($today->bonus ?? 0),
            'recent' => $recent->keys()->all(),
        ];
    }

    public function finish(MemoryPlayer $player, CarbonImmutable $date, int $score): void
    {
        DB::transaction(function () use ($player, $date, $score) {
            $query = $this->days($player)->where('day', $date->toDateString());
            $round = (clone $query)->lockForUpdate()->first();
            if (! $round || $round->starts <= $round->finishes) {
                throw ValidationException::withMessages(['game' => 'Start today’s game before submitting a result.']);
            }
            $query->update($this->result($player, $date, max($score, $round->score)) + [
                'finishes' => $round->finishes + 1,
            ]);
        }, 3);
    }

    private function result(MemoryPlayer $player, CarbonImmutable $date, int $score): array
    {
        $yesterday = $this->days($player)->where('day', $date->subDay()->toDateString())->value('streak');
        $streak = 1 + (int) $yesterday;
        $bonus = min(10, 2 * ($streak - 1));

        return compact('score', 'streak', 'bonus');
    }

    // Existing accounts may take over today's guest game, never past dates or a guest streak.
    public function claimToday(MemoryPlayer $guest, MemoryPlayer $account): void
    {
        $date = $this->today();
        $incoming = $this->days($guest)->where('day', $date->toDateString())->lockForUpdate()->first();
        $this->visit($account, $date, $incoming?->source);
        $actions = DB::table('memory_actions')->where('player_id', $guest->id)->where('day', $date->toDateString());
        foreach ($actions->pluck('action') as $action) {
            DB::table('memory_actions')->insertOrIgnore([
                'player_id' => $account->id, 'day' => $date->toDateString(), 'action' => $action,
            ]);
        }
        $actions->delete();
        if (! $incoming) {
            return;
        }

        $target = $this->days($account)->where('day', $date->toDateString());
        $current = (clone $target)->lockForUpdate()->first();
        $changes = ['starts' => $current->starts + $incoming->starts, 'finishes' => $current->finishes + $incoming->finishes];
        if ($incoming->score !== null && $incoming->score > ($current->score ?? 0)) {
            $changes += $this->result($account, $date, $incoming->score);
        }
        $target->update($changes);
        DB::table('memory_days')->where('id', $incoming->id)->delete();
    }
}
