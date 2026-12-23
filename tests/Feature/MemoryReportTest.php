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

    private const USERS = self::REPORT.'?period=all&view=users';

    public function test_only_lolo_administrators_can_view_activity(): void
    {
        $this->get(self::REPORT)->assertForbidden();
        $this->get(self::USERS)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'family']))->get(self::REPORT)->assertForbidden();
        $this->get(self::USERS)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(self::REPORT)
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSeeText('No activity recorded for these dates.');
        $this->get(self::REPORT.'?period=all')->assertSee(route('admin.play-for-memories', ['period' => 'all', 'view' => 'users']));
        $this->get(self::USERS)->assertOk()->assertSeeText('No users on this page.');
        $this->get(self::REPORT.'?period=bogus')->assertNotFound();
    }

    public function test_admin_directory_shows_email_only_for_registered_accounts_including_private_and_unnamed_users(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->travelTo(CarbonImmutable::parse('2027-01-04 23:30', MemoryCompetition::ZONE));
        $account = MemoryPlayer::create(['name' => 'River Blue', 'email' => 'river@example.test', 'registered_at' => now()]);
        $unnamed = MemoryPlayer::create(['email' => 'another@example.test', 'registered_at' => now()]);
        $listed = MemoryPlayer::create(['name' => 'Sunshine', 'email' => 'sun+shine@example.test', 'registered_at' => now(), 'listed' => true]);
        $guest = MemoryPlayer::create(['email' => 'unverified@example.test']);
        MemoryPlayer::create(); // Unused guest remaining after a sign-in.
        $competition = app(MemoryCompetition::class);
        $competition->visit($guest, $competition->today());
        $competition->visit($account, $competition->today());
        $competition->visit($listed, $competition->today()->subDays(10));

        $response = $this->get(self::USERS)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSeeText('4 users')->assertSeeText('River Blue')->assertSeeText('Private')
            ->assertSeeText('Sunshine')->assertSeeText('Listed')->assertSeeText('#'.$guest->id)
            ->assertSeeText('Registered user')->assertSeeText('#'.$unnamed->id)
            ->assertSeeText('river@example.test')->assertSeeText('another@example.test')
            ->assertSeeText('sun+shine@example.test')->assertDontSee('unverified@example.test');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertArrayNotHasKey('email', $response->viewData('users')->firstWhere('id', $account->id)->toArray());
        $this->get(self::USERS.'&type=registered&q=RIVER')->assertSeeText('1 user')->assertSeeText('River Blue')
            ->assertSeeText('river@example.test')->assertDontSee('Sunshine')->assertDontSee('sun+shine@example.test');
        $this->get(self::USERS.'&type=guests&q=%23'.$guest->id)->assertSeeText('1 user')->assertSeeText('#'.$guest->id)
            ->assertDontSee('River Blue')->assertDontSee('@example.test');
        $this->get(self::USERS.'&type=guests&q=%23'.$account->id)->assertSeeText('No users on this page.');
        $this->get(self::USERS.'&q=%25')->assertSeeText('No users on this page.');
        $this->get(self::USERS.'&type=bogus')->assertNotFound();
        $this->get(self::USERS.'&q[]=bogus')->assertBadRequest();
        $this->get(self::REPORT.'?period=all')->assertDontSee('River Blue')->assertDontSee('river@example.test');
    }

    public function test_user_totals_are_scoped_to_the_reporting_dates_and_count_each_day_once(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->travelTo(CarbonImmutable::parse('2027-01-04 23:30', MemoryCompetition::ZONE));
        $competition = app(MemoryCompetition::class);
        $account = MemoryPlayer::create(['name' => 'Oak', 'registered_at' => now()->subDays(10)]);
        $yesterday = $competition->today()->subDay();
        $today = $competition->today();
        $competition->visit($account, $yesterday);
        $competition->visit($account, $today);
        $competition->days($account)->where('day', $yesterday->toDateString())->update(['starts' => 3, 'finishes' => 2, 'score' => 100]);
        $competition->days($account)->where('day', $today->toDateString())->update(['starts' => 1, 'finishes' => 1, 'score' => 80, 'bonus' => 2]);
        $competition->visit(MemoryPlayer::create(), $yesterday);
        $competition->visit(MemoryPlayer::create(['name' => 'Past', 'registered_at' => now()->subDays(20)]), $today->subDays(8));
        MemoryPlayer::create(['name' => 'Just joined', 'registered_at' => now()]);

        $this->get(self::REPORT.'?view=users&period=today')->assertOk()->assertSeeText('Just joined')->assertDontSee('Past')
            ->assertViewHas('users', fn ($users) => $users->total() === 2 && (int) $users->first()->points === 82);
        $this->get(self::REPORT.'?view=users&period=7&activity=completed')
            ->assertViewHas('users', fn ($users) => $users->total() === 1 && (int) $users->first()->points === 182
                && (int) $users->first()->started === 2 && (int) $users->first()->completed === 2 && $users->first()->last_visit === '2027-01-04');
        $this->get(self::USERS.'&activity=played')->assertSeeText('Oak')->assertDontSee('Just joined');
        $this->get(self::USERS.'&activity=visits')->assertSeeText('Past')->assertSeeText('Just joined')->assertDontSee('Oak');
    }

    public function test_directory_pagination_keeps_the_period_and_filters(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (range(1, 26) as $i) {
            MemoryPlayer::create(['registered_at' => now(), 'name' => "Robin $i"]);
        }
        $page = $this->get(self::USERS.'&q=Robin&type=registered&activity=visits')
            ->assertOk()->assertSeeText('Page 1 of 2')->assertSeeText('Robin 26');
        $this->get($page->viewData('users')->nextPageUrl())->assertOk()->assertSeeText('Page 2 of 2')
            ->assertSeeText('Robin 1')->assertDontSeeText('Robin 26')
            ->assertViewHas('period', 'all')->assertViewHas('filters', ['type' => 'registered', 'activity' => 'visits', 'q' => 'Robin']);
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
