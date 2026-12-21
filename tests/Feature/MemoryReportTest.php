<?php

namespace Tests\Feature;

use App\Models\MemoryPlayer;
use App\Models\User;
use App\Services\MemoryCompetition;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MemoryReportTest extends TestCase
{
    use RefreshDatabase;

    private const REPORT = '/admin/play-for-memories';

    public function test_only_lolo_administrators_can_view_activity(): void
    {
        $this->get(self::REPORT)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'family']))->get(self::REPORT)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(self::REPORT)
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSeeText('No activity recorded for these dates.');
        $this->get(self::REPORT.'?period=bogus')->assertNotFound();
    }

    public function test_report_distinguishes_players_days_and_replays_without_exposing_identity(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->travelTo(CarbonImmutable::parse('2027-01-04 23:30', MemoryCompetition::ZONE));
        $player = MemoryPlayer::create(['name' => 'Private Player', 'email' => 'private@example.test', 'registered_at' => now()]);
        $guest = MemoryPlayer::create();
        $viewer = MemoryPlayer::create();
        $competition = app(MemoryCompetition::class);
        $today = $competition->today();
        foreach ([
            [$player, 0, 3, 2, 100, 'email'],
            [$guest, 0, 1, 0, null, null],
            [$viewer, 0, 0, 0, null, 'copy'],
            [$player, 6, 1, 1, 60, 'email'],
            [$viewer, 7, 1, 1, 80, 'instagram'],
            [$player, 33, 1, 1, 40, null],
        ] as [$person, $offset, $starts, $finishes, $score, $source]) {
            $date = $today->subDays($offset);
            $competition->visit($person, $date, $source);
            $competition->days($person)->where('day', $date->toDateString())->update(compact('starts', 'finishes', 'score'));
        }
        foreach (['facebook', 'instagram', 'donate'] as $action) {
            DB::table('memory_actions')->insert(['day' => $today->toDateString(), 'player_id' => $player->id, 'action' => $action]);
        }
        $this->get(self::REPORT)->assertOk()
            ->assertDontSee('private@example.test')->assertDontSee('Private Player')
            ->assertSee('66.7%')->assertViewHas('registrations', 1)
            ->assertViewHas('totals', fn ($row) => $row->players === 2 && $row->visitors === 3
                && $row->started === 3 && $row->completed === 2 && $row->perfect === 1
                && $row->attempts === 5 && $row->finishes === 3 && (int) $row->average === 80)
            ->assertViewHas('invites', 2)
            ->assertViewHas('arrivals', fn ($arrivals) => $arrivals['email'] === 2 && $arrivals['copy'] === 1 && ! isset($arrivals['instagram']));
        $this->get(self::REPORT.'?period=today')->assertViewHas('registrations', 1)
            ->assertSee('50%')->assertViewHas('daily', fn ($days) => $days->count() === 1);
        $this->get(self::REPORT.'?period=30')->assertViewHas('totals', fn ($row) => $row->completed === 3);
        $this->get(self::REPORT.'?period=all')->assertViewHas('totals', fn ($row) => $row->completed === 4);
    }
}
