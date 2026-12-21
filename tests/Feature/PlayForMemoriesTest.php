<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PlayForMemoriesTest extends TestCase
{
    private const BOARD = '/play-for-memories/leaderboard';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_guest_can_preview_and_read_the_board_without_opting_in(): void
    {
        $this->get('/play-for-memories')
            ->assertOk()
            ->assertViewIs('play-for-memories')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false)
            ->assertCookieMissing('memories_player');

        $this->getJson(self::BOARD)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertCookieMissing('memories_player')
            ->assertExactJson(['entries' => [], 'me' => null]);
    }

    public function test_featured_game_rotates_by_calendar_day(): void
    {
        foreach (range(1, 10) as $day) {
            $this->get(route('play-for-memories'))->assertViewHas('day', $day);
            $this->travel(1)->days();
        }
        $this->get(route('play-for-memories'))->assertViewHas('day', 1);
    }

    public function test_existing_seven_day_player_keeps_the_start_date_cookie_and_best_scores(): void
    {
        Cache::store('array')->forever('memories-week-one-testing', today()->subDays(7));
        $this->get(route('play-for-memories'))->assertViewHas('day', 8);

        $file = 'play-for-memories-testing.json';
        $id = 'existing-player';
        Storage::disk('local')->put($file, json_encode([$id => [
            'name' => 'Rose',
            'scores' => [100, 40, 100, 70, 60, 80, 40],
            'expires' => now()->addDay()->timestamp,
        ]], JSON_THROW_ON_ERROR));
        $this->withCredentials()->withCookie('memories_player', $id);
        $this->getJson(self::BOARD)->assertOk()->assertJsonPath('me.points', 410)->assertJsonPath('me.days', 7);

        $this->postJson(self::BOARD, [
            'name' => 'Rose',
            'scores' => [40, null, null, null, null, null, null, 100, 80, 90],
        ])->assertOk()->assertCookie('memories_player', $id)->assertJsonCount(1, 'entries')
            ->assertJsonPath('me.points', 470)->assertJsonPath('me.days', 10);
        $this->assertSame(
            [100, 40, 100, 70, 60, 80, 40, 100, 80, 90],
            Storage::disk('local')->json($file)[$id]['scores']
        );
    }

    public function test_browser_can_join_replay_and_leave_while_keeping_only_its_best_score_per_day(): void
    {
        $first = $this->postJson(self::BOARD, [
            'name' => 'Rose',
            'scores' => [100, 40, 100, 70, 60, 80, 40, null, null, null],
        ])->assertOk()->assertJsonPath('me.points', 410)->assertJsonPath('me.days', 7);
        $cookie = $first->getCookie('memories_player');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/play-for-memories', $cookie->getPath());

        $this->getJson(self::BOARD)->assertExactJson([
            'entries' => [['name' => 'Rose', 'rank' => 1, 'points' => 410, 'days' => 7, 'me' => false]],
            'me' => null,
        ]);
        $this->deleteJson(self::BOARD)->assertJsonCount(1, 'entries');

        $this->withCredentials()->withCookie('memories_player', $cookie->getValue());
        $this->postJson(self::BOARD, [
            'name' => 'Rosé',
            'scores' => [40, 100, null, null, null, null, null, null, null, null],
        ])->assertOk()->assertJsonCount(1, 'entries')->assertJsonPath('me.points', 450);
        $this->getJson(self::BOARD)->assertJsonPath('entries.0.me', true)
            ->assertJsonPath('me', ['name' => 'Rosé', 'points' => 450, 'days' => 7, 'rank' => 1]);
        $this->deleteJson(self::BOARD)->assertCookieExpired('memories_player')
            ->assertExactJson(['entries' => [], 'me' => null]);
    }

    public function test_ten_perfect_days_still_count_as_five_hundred_points(): void
    {
        $this->postJson(self::BOARD, [
            'name' => 'Willow',
            'scores' => array_fill(0, 10, 100),
        ])->assertOk()->assertJsonPath('me.points', 500)->assertJsonPath('me.days', 10);
    }

    public function test_ties_share_ranks_and_another_browser_cannot_take_a_nickname(): void
    {
        $scores = [100, null, null, null, null, null, null, null, null, null];
        $this->postJson(self::BOARD, ['name' => 'Art', 'scores' => $scores])->assertOk();
        $this->postJson(self::BOARD, ['name' => 'Bee', 'scores' => $scores])->assertOk()->assertJsonPath('me.rank', 1);
        $this->postJson(self::BOARD, ['name' => ' art ', 'scores' => $scores])->assertUnprocessable()->assertJsonValidationErrors('name');

        $scores[0] = 88;
        $this->postJson(self::BOARD, ['name' => 'Ali', 'scores' => $scores])
            ->assertOk()->assertJsonPath('me.rank', 3)
            ->assertJsonPath('entries.0.rank', 1)->assertJsonPath('entries.1.rank', 1);

        $this->travel(31)->days();
        $this->getJson(self::BOARD)->assertExactJson(['entries' => [], 'me' => null]);
    }

    public function test_invalid_names_unplayed_days_and_unachievable_scores_never_enter_the_board(): void
    {
        $this->postJson(self::BOARD, [
            'name' => '<img>',
            'scores' => [60, 50, 0, 65, '100', 101, 42, 70, 90, 75],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'name', 'scores.0', 'scores.1', 'scores.2', 'scores.3', 'scores.4',
            'scores.5', 'scores.6', 'scores.7', 'scores.8', 'scores.9',
        ]);
        foreach ([array_fill(0, 7, 100), array_fill(0, 11, 100), array_fill(0, 10, null), array_fill(1, 10, 100)] as $scores) {
            $this->postJson(self::BOARD, ['name' => 'Sam', 'scores' => $scores])
                ->assertUnprocessable()->assertJsonValidationErrors('scores');
        }
        $this->getJson(self::BOARD)->assertExactJson(['entries' => [], 'me' => null]);
    }
}
