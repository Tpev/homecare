<?php

namespace Tests\Feature;

use App\Http\Middleware\MemoryIdentity;
use App\Models\MemoryPlayer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PlayForMemoriesTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = '/play-for-memories';

    private const BOARD = self::HOME.'/leaderboard';

    private const DAY_ONE = ['date' => '2026-12-21', 'game' => 1];

    private const PERFECT = ['Apple', 'Bread', 'Milk', 'Carrots', 'Cheese'];

    private const PARTIAL = ['Apple', 'Bread', 'Milk', 'Carrots', 'Eggs'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00', 'America/New_York'));
        $this->withCredentials();
        config(['memories.discoverable' => false]);
    }

    public function test_unlisted_game_renders_shareable_metadata_without_invite_parameters_or_private_data(): void
    {
        $page = $this->get(self::HOME.'?utm_source=email&name=PrivateName')
            ->assertOk()->assertViewIs('play-for-memories')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false)
            ->assertSee('<link rel="canonical" href="https://carelolo.com/play-for-memories">', false)
            ->assertSee('<meta property="og:image" content="https://carelolo.com/memories/art/share.jpg">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertSee('<h1 id="featured">The Shopping List</h1>', false)
            ->assertSee('Play as guest')->assertDontSee('PrivateName')
            ->assertSee('https://www.alz.org/get-involved-now/donate')
            ->assertSee('https://carelolo.com/?utm_source=play_for_memories');
        $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($page->headers->hasCacheControlDirective('private'));
        $this->assertSame(1, preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $page->getContent(), $matches));
        $schema = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Play for Memories', $schema['name']);
        $this->assertSame('https://carelolo.com/play-for-memories', $schema['url']);
        $this->assertSame('GameApplication', $schema['applicationCategory']);
        $this->assertTrue($schema['isAccessibleForFree']);
        $this->assertSame([1200, 630], array_slice(getimagesize(public_path('memories/art/share.jpg')), 0, 2));

        config(['memories.discoverable' => true]);
        $this->get(self::HOME)->assertOk()->assertHeaderMissing('X-Robots-Tag')
            ->assertSee('<meta name="robots" content="index,follow,max-image-preview:large">', false);
        foreach ([self::BOARD, self::HOME.'/archive'] as $url) {
            $this->getJson($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
    }

    public function test_discovery_lists_only_the_game_homepage_after_public_launch(): void
    {
        foreach (['/sitemap.xml', '/llms.txt'] as $path) {
            config(['memories.discoverable' => false]);
            $this->get($path)->assertOk()->assertDontSee(self::HOME);
            config(['memories.discoverable' => true]);
            $this->get($path)->assertOk()->assertSee(route('play-for-memories'))
                ->assertDontSee(self::BOARD)->assertDontSee('/admin/play-for-memories');
        }
    }

    public function test_only_the_current_game_can_start_or_finish_even_when_midnight_passes_mid_game(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 04:59:59', 'UTC'));
        $this->guest();
        $this->getJson(self::HOME.'/archive')->assertExactJson(['days' => [], 'next' => false]);
        $this->postJson(self::HOME.'/start', self::DAY_ONE)->assertOk()->assertJsonPath('puzzle.shoppingList', self::PERFECT);
        foreach ([
            ['date' => '2026-12-22', 'game' => 2],
            ['date' => '2026-12-21', 'game' => 2],
            ['date' => '2026-12-20', 'game' => 1],
            ['date' => '2026-12-21', 'game' => '1'],
        ] as $invalid) {
            $this->postJson(self::HOME.'/start', $invalid)->assertConflict();
            $this->postJson(self::HOME.'/finish', $invalid + ['proof' => self::PERFECT])->assertConflict();
        }

        $this->travel(1)->seconds();
        $this->get(self::HOME.'?day=1')->assertViewHas('day', 2)->assertSee('Word Links');
        $this->postJson(self::HOME.'/finish', self::DAY_ONE + ['proof' => self::PERFECT])->assertConflict();
        $this->postJson(self::HOME.'/start', self::DAY_ONE)->assertConflict();
        $this->getJson(self::HOME.'/archive')->assertJsonCount(1, 'days')
            ->assertJsonPath('days.0.points', null)->assertJsonMissingPath('days.0.puzzle');
        $this->play('2026-12-22', 2, [1, 0, 2])->assertJsonPath('stats.points', 100)
            ->assertJsonPath('stats.streak', 1);
        $this->assertDatabaseHas('memory_days', ['day' => '2026-12-21', 'game' => 1, 'score' => null, 'starts' => 1, 'finishes' => 0]);
    }

    public function test_last_day_rolls_over_to_day_one_without_reopening_old_scores(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-12-20 23:59:59', 'America/New_York'));
        $this->guest();
        $lastDay = ['date' => '2027-12-20', 'game' => 5];
        $lastTip = $this->get(self::HOME)->assertOk()->assertViewHas('day', 5)->viewData('game');
        $this->assertSame('Mark a personal victory', $lastTip['tip']);
        $this->assertStringStartsWith('https://', $lastTip['source']);
        $this->postJson(self::HOME.'/start', $lastDay)->assertOk()->assertJsonPath('puzzle.title', 'The gift basket shop');
        $this->travel(1)->seconds();
        $this->get(self::HOME)->assertOk()->assertViewHas('day', 1)
            ->assertViewHas('game', fn ($game) => $game['tip'] === 'Add a little color');
        $this->postJson(self::HOME.'/start', self::DAY_ONE)->assertConflict();
        $this->postJson(self::HOME.'/finish', $lastDay + ['proof' => []])->assertConflict();
        $this->play('2027-12-21', 1, self::PERFECT)->assertJsonPath('stats.points', 100);
    }

    public function test_guest_scores_are_validated_once_per_start_and_replays_keep_only_the_best_attempt(): void
    {
        $this->guest();
        $attempt = self::DAY_ONE + ['proof' => self::PARTIAL];
        $this->postJson(self::HOME.'/finish', $attempt)->assertUnprocessable()->assertJsonValidationErrors('game');
        $this->postJson(self::HOME.'/start', self::DAY_ONE)->assertOk();
        $this->postJson(self::HOME.'/finish', $attempt + ['score' => 100, 'bonus' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors(['score', 'bonus']);
        $this->postJson(self::HOME.'/finish', self::DAY_ONE + ['proof' => array_fill(0, 5, 'Apple')])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->postJson(self::HOME.'/finish', $attempt)->assertOk()->assertJsonPath('score', 88);
        $this->postJson(self::HOME.'/finish', $attempt)->assertUnprocessable();
        $this->play('2026-12-21', 1, self::PERFECT)->assertJsonPath('score', 100);
        $this->play('2026-12-21', 1, self::PARTIAL)->assertJsonPath('score', 88)
            ->assertJsonPath('stats.score', 100)->assertJsonPath('stats.points', 100)
            ->assertJsonPath('stats.played', 1)->assertJsonPath('stats.streak', 1);
        $this->assertDatabaseCount('memory_days', 1);
        $this->assertDatabaseHas('memory_days', ['starts' => 3, 'finishes' => 3, 'score' => 100]);
        $this->getJson(self::BOARD)->assertExactJson(['entries' => [], 'me' => null, 'next' => false]);
    }

    public function test_regular_play_earns_a_capped_bonus_and_missing_a_day_resets_the_current_streak(): void
    {
        $this->guest();
        $proofs = [
            self::PERFECT, [1, 0, 2], [2, 1, 0],
            [0, 7, 1, 9, 2, 4, 3, 10, 5, 8, 6, 11],
            [['Apple', 'Bread'], ['Milk', 'Cheese'], ['Eggs', 'Grapes']],
            [0, 2, 1],
            [['Comb', 'Saw', 'Zipper'], ['Shirt', 'Guitar', 'Bottle'], ['Clock', 'Coin', 'Dice']],
        ];
        foreach ([0, 2, 4, 6, 8, 10, 10] as $i => $bonus) {
            $this->play('2026-12-'.(21 + $i), $i + 1, $proofs[$i])
                ->assertJsonPath('stats.streak', $i + 1)->assertJsonPath('stats.bonus', $bonus);
            $this->travel(1)->days();
        }
        $this->get(self::HOME)->assertViewHas('stats', fn ($stats) => $stats['streak'] === 7 && $stats['points'] === 740);
        $this->travel(1)->days();
        $this->get(self::HOME)->assertViewHas('stats', fn ($stats) => $stats['streak'] === 0);
        $this->play('2026-12-29', 9, [[2, 0, 1], [1, 2, 0], [2, 1, 0]])
            ->assertJsonPath('stats.streak', 1)->assertJsonPath('stats.bonus', 0)
            ->assertJsonPath('stats.longest', 7)->assertJsonPath('stats.points', 840);
        $this->getJson(self::HOME.'/archive')->assertJsonPath('days.0.points', null)->assertJsonPath('days.1.points', 110);
    }

    public function test_month_rollover_keeps_the_streak_and_only_counts_new_points_on_the_monthly_board(): void
    {
        $this->travel(10)->days();
        $this->guest()->update(['registered_at' => now(), 'email' => 'priv@example.org', 'listed' => true, 'name' => 'Ivy']);
        $december = ['date' => '2026-12-31', 'game' => 1];
        $list = $this->postJson(self::HOME.'/start', $december)->assertOk()->json('puzzle.shoppingList');
        $this->postJson(self::HOME.'/finish', $december + ['proof' => $list])->assertOk()->assertJsonPath('stats.monthly', 100);
        $this->travel(1)->days();
        $this->getJson(self::BOARD)->assertJsonCount(0, 'entries');
        $january = ['date' => '2027-01-01', 'game' => 2];
        $questions = $this->postJson(self::HOME.'/start', $january)->assertOk()->json('puzzle.questions');
        $this->postJson(self::HOME.'/finish', $january + ['proof' => array_column($questions, 'answer')])
            ->assertOk()->assertJsonPath('stats.streak', 2)->assertJsonPath('stats.monthly', 102)
            ->assertJsonPath('stats.points', 202);
        $this->getJson(self::BOARD.'?period=month')->assertJsonPath('me.points', 102)->assertJsonPath('me.days', 1);
        $this->getJson(self::BOARD.'?period=global')->assertJsonPath('me.points', 202)->assertJsonPath('me.days', 2)
            ->assertJsonMissingPath('me.email')->assertDontSee('priv@example.org');
    }

    public function test_shared_ranks_pagination_and_privacy_for_registered_players(): void
    {
        $me = $this->guest();
        $me->update(['registered_at' => now(), 'email' => 'willow@example.org', 'name' => 'Willow', 'listed' => true]);
        $this->play('2026-12-21', 1, self::PARTIAL);
        foreach (range(1, 26) as $i) {
            $other = MemoryPlayer::create([
                'registered_at' => now(), 'email' => "other$i@example.org", 'name' => "Other $i", 'listed' => $i !== 26,
            ]);
            DB::table('memory_days')->insert([
                'player_id' => $other->id, 'day' => '2026-12-21', 'game' => 1, 'score' => 100,
            ]);
        }
        $this->getJson(self::BOARD)->assertOk()->assertJsonCount(25, 'entries')->assertJsonPath('next', true)
            ->assertJsonPath('entries.0.rank', 1)->assertJsonPath('entries.24.rank', 1)
            ->assertJsonPath('me.rank', 26)->assertDontSee('Other 26')->assertDontSee('@example.org')
            ->assertJsonMissingPath('entries.0.id');
        $this->getJson(self::BOARD.'?period=global&page=2')->assertOk()->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.me', true)->assertJsonPath('entries.0.rank', 26)->assertJsonPath('next', false);
        $me->update(['listed' => false]);
        $this->getJson(self::BOARD)->assertJsonPath('me', null)->assertJsonPath('next', false);
        $this->getJson(self::BOARD.'?period=weekly&page=0')->assertUnprocessable()->assertJsonValidationErrors(['period', 'page']);
    }

    public function test_archive_is_read_only_scoped_to_the_current_browser_and_stops_at_launch(): void
    {
        $this->guest();
        $this->play('2026-12-21', 1, self::PARTIAL);
        $this->travel(15)->days();
        $this->getJson(self::HOME.'/archive')->assertJsonCount(14, 'days')->assertJsonPath('next', true)
            ->assertJsonPath('days.0.date', 'Mon, Jan 4, 2027');
        $this->getJson(self::HOME.'/archive?page=2')->assertExactJson([
            'days' => [['date' => 'Mon, Dec 21, 2026', 'game' => 1, 'name' => 'The Shopping List', 'points' => 88]],
            'next' => false,
        ]);
        $this->postJson(self::HOME.'/archive', self::DAY_ONE)->assertStatus(405);
        $this->defaultCookies = [];
        $this->getJson(self::HOME.'/archive?page=2')->assertJsonPath('days.0.points', null);
    }

    public function test_invites_count_at_most_once_per_channel_player_and_day_and_keep_the_first_valid_source(): void
    {
        $first = $this->guest('?utm_source=not-a-channel');
        $this->assertDatabaseHas('memory_days', ['player_id' => $first->id, 'source' => null]);
        $this->get(self::HOME.'?utm_source=facebook')->assertOk();
        $this->get(self::HOME.'?utm_source=copy')->assertOk();
        $this->assertDatabaseHas('memory_days', ['player_id' => $first->id, 'source' => 'facebook']);
        foreach (['instagram', 'instagram', 'donate'] as $action) {
            $this->postJson(self::HOME.'/action', compact('action'))->assertOk();
        }
        $this->postJson(self::HOME.'/action', ['action' => 'unknown'])->assertUnprocessable();
        $this->assertDatabaseCount('memory_actions', 2);
        $this->defaultCookies = [];
        $second = $this->guest('?utm_source=instagram');
        $this->postJson(self::HOME.'/action', ['action' => 'instagram'])->assertOk();
        $this->travel(1)->days();
        $this->postJson(self::HOME.'/action', ['action' => 'instagram'])->assertOk();
        $this->assertDatabaseCount('memory_actions', 4);
        $this->assertDatabaseHas('memory_actions', ['player_id' => $second->id, 'day' => '2026-12-22', 'action' => 'instagram']);
    }

    private function guest(string $query = ''): MemoryPlayer
    {
        $response = $this->get(self::HOME.$query)->assertOk();
        $token = $response->getCookie(MemoryIdentity::COOKIE)->getValue();
        $this->withCookie(MemoryIdentity::COOKIE, $token);

        return $response->viewData('player');
    }

    private function play(string $date, int $game, array $proof): TestResponse
    {
        $this->postJson(self::HOME.'/start', compact('date', 'game'))->assertOk();

        return $this->postJson(self::HOME.'/finish', compact('date', 'game', 'proof'))->assertOk();
    }
}
