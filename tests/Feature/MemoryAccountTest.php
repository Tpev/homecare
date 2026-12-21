<?php

namespace Tests\Feature;

use App\Http\Middleware\MemoryIdentity;
use App\Mail\MemorySignInCode;
use App\Models\MemoryPlayer;
use App\Services\MemoryCompetition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MemoryAccountTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '/play-for-memories/account';

    private const EMAIL = 'player@example.org';

    private const PROFILE = ['name' => 'Blue Bird', 'avatar' => 'hive', 'listed' => true];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withCredentials();
    }

    public function test_private_signup_keeps_guest_progress_and_rotates_the_browser_credential(): void
    {
        $this->withSession(['other_session_data' => 'keep']);
        $code = $this->sendCode('PLAYER@example.org');
        $guest = MemoryPlayer::sole();
        $before = $this->defaultCookies[MemoryIdentity::COOKIE];
        $this->assertFalse($guest->registered());
        $this->assertNull($guest->email);
        $this->assertDatabaseHas('memory_sessions', ['token_hash' => hash('sha256', $before)]);
        $this->assertDatabaseMissing('memory_sessions', ['code_hash' => $code]);
        $this->patchJson(self::ACCOUNT, self::PROFILE)->assertUnauthorized();
        $this->signIn($code);
        $guest->refresh();
        $this->assertTrue($guest->registered());
        $this->assertFalse($guest->listed);
        $this->assertSame(self::EMAIL, $guest->email);
        $this->assertArrayNotHasKey('email', $guest->toArray());
        $this->assertDatabaseMissing('memory_sessions', ['token_hash' => hash('sha256', $before)]);
        $this->assertDatabaseCount('memory_players', 1);
        $this->assertGuest();

        $this->patchJson(self::ACCOUNT, self::PROFILE + ['email' => 'other@example.org'])
            ->assertOk()->assertSessionHas('other_session_data', 'keep');
        $this->assertDatabaseHas('memory_players', self::PROFILE + ['id' => $guest->id, 'email' => self::EMAIL]);
        $this->patchJson(self::ACCOUNT, ['name' => '<img>', 'avatar' => 'invalid', 'listed' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'avatar', 'listed']);
        $this->patchJson(self::ACCOUNT, ['listed' => false] + self::PROFILE)->assertOk();
        $this->assertFalse($guest->refresh()->listed);

        $this->withCookie(MemoryIdentity::COOKIE, $before);
        $this->verifyCode($code)->assertUnprocessable();
        $this->patchJson(self::ACCOUNT, self::PROFILE)->assertUnauthorized();
    }

    public function test_codes_are_single_browser_and_expire_after_ten_minutes_or_five_failed_attempts(): void
    {
        $code = $this->sendCode();
        $first = $this->defaultCookies[MemoryIdentity::COOKIE];
        $this->defaultCookies = [];
        $this->verifyCode($code)->assertUnprocessable();
        $this->withCookie(MemoryIdentity::COOKIE, $first);
        for ($i = 0; $i < 5; $i++) {
            $this->verifyCode('000000')->assertUnprocessable();
        }
        $this->verifyCode($code)->assertUnprocessable();
        $code = $this->sendCode();
        $this->postJson(self::ACCOUNT.'/verify', ['email' => 'another@example.org', 'code' => $code])->assertUnprocessable();
        $this->travel(10)->minutes();
        $this->verifyCode($code)->assertUnprocessable();
        $this->assertDatabaseMissing('memory_players', ['email' => self::EMAIL]);
    }

    public function test_inbox_limit_and_no_preview_codes_outside_explicit_local_mode(): void
    {
        config(['memories.preview_codes' => true, 'mail.default' => 'array']);
        $this->sendCode();
        $this->sendCode();
        $this->sendCode();
        $this->postJson(self::ACCOUNT.'/code', ['email' => 'PLAYER@example.org'])->assertTooManyRequests();
        Mail::assertSentCount(3);
    }

    public function test_local_codes_require_an_explicit_flag_and_an_in_memory_mailer(): void
    {
        $this->app->instance('env', 'playwright');
        $this->withSession(['_token' => 'test-token'])->withHeader('X-CSRF-TOKEN', 'test-token');
        config(['memories.preview_codes' => false, 'mail.default' => 'array']);
        $this->sendCode();
        config(['memories.preview_codes' => true, 'mail.default' => 'log']);
        $this->sendCode();
        config(['mail.default' => 'array']);
        $response = $this->postJson(self::ACCOUNT.'/code', ['email' => self::EMAIL])->assertOk();
        $response->assertJsonPath('preview_code', Mail::sent(MemorySignInCode::class)->last()->code);
    }

    public function test_returning_player_can_sign_in_on_a_second_browser_and_log_out_independently(): void
    {
        $this->signIn($this->sendCode());
        $player = MemoryPlayer::sole();
        $first = $this->defaultCookies[MemoryIdentity::COOKIE];
        $this->defaultCookies = [];
        $code = $this->sendCode();
        $guest = MemoryPlayer::whereNull('registered_at')->sole();
        $competition = app(MemoryCompetition::class);
        $today = $competition->today();
        $competition->visit($guest, $today);
        $competition->visit($guest, $today->subDay());
        $competition->days($guest)->update(['score' => 80, 'starts' => 1, 'finishes' => 1, 'streak' => 2]);
        $this->signIn($code);
        $this->assertSame(1, $competition->days($player)->count());
        $this->assertSame(80, $competition->days($player)->value('score'));
        $this->assertSame(1, $competition->days($player)->value('streak'));
        $this->assertDatabaseCount('memory_sessions', 2);

        $this->postJson(self::ACCOUNT.'/logout')->assertOk()->assertCookieExpired(MemoryIdentity::COOKIE);
        $this->assertDatabaseCount('memory_sessions', 1);
        $this->patchJson(self::ACCOUNT, self::PROFILE)->assertUnauthorized();
        $this->withCookie(MemoryIdentity::COOKIE, $first);
        $this->patchJson(self::ACCOUNT, self::PROFILE)->assertOk();
        $this->deleteJson(self::ACCOUNT)->assertOk()->assertCookieExpired(MemoryIdentity::COOKIE);
        $this->assertDatabaseMissing('memory_players', ['id' => $player->id]);
        $this->assertDatabaseMissing('memory_days', ['player_id' => $player->id]);
        $this->assertDatabaseMissing('memory_sessions', ['player_id' => $player->id]);
    }

    public function test_nicknames_remain_unique_without_revealing_another_players_email(): void
    {
        MemoryPlayer::create(['name' => 'Blue   Bird', 'email' => 'elsewhere@example.org', 'registered_at' => now()]);
        $this->signIn($this->sendCode());
        $this->patchJson(self::ACCOUNT, ['name' => 'blue bird'] + self::PROFILE)->assertUnprocessable()
            ->assertJsonValidationErrors('name')->assertDontSee('elsewhere@example.org');
    }

    public function test_cleanup_respects_regular_guests_and_signed_up_players(): void
    {
        $this->sendCode();
        $active = MemoryPlayer::sole();
        $this->travel(11)->minutes();
        $this->artisan('memories:prune')->assertSuccessful();
        $this->assertDatabaseHas('memory_sessions', ['player_id' => $active->id, 'code_hash' => null, 'inbox_hash' => null]);
        $expired = MemoryPlayer::create();
        DB::table('memory_sessions')->insert([
            'token_hash' => hash('sha256', 'expired'), 'player_id' => $expired->id, 'expires_at' => now()->addDay(),
        ]);
        $registered = MemoryPlayer::create(['email' => 'other@example.org', 'registered_at' => now()]);
        $this->travel(170)->days();
        $this->sendCode();
        $this->travel(20)->days();
        $this->artisan('memories:prune')->assertSuccessful();
        $this->assertModelExists($active);
        $this->assertModelExists($registered);
        $this->assertModelMissing($expired);
    }

    private function sendCode(string $email = self::EMAIL): string
    {
        $response = $this->postJson(self::ACCOUNT.'/code', compact('email'))->assertOk()
            ->assertExactJson(['ok' => true])->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        if ($cookie = $response->getCookie(MemoryIdentity::COOKIE)) {
            $this->assertSame('/play-for-memories', $cookie->getPath());
            $this->assertTrue($cookie->isHttpOnly());
            $this->withCookie(MemoryIdentity::COOKIE, $cookie->getValue());
        }
        $message = Mail::sent(MemorySignInCode::class)->last();
        $this->assertTrue($message->hasTo(self::EMAIL));
        $message->assertSeeInHtml($message->code)->assertSeeInText($message->code);

        return $message->code;
    }

    private function verifyCode(string $code): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::ACCOUNT.'/verify', ['email' => self::EMAIL, 'code' => $code]);
    }

    private function signIn(string $code): void
    {
        $response = $this->verifyCode($code)->assertOk()->assertExactJson(['ok' => true]);
        $this->withCookie(MemoryIdentity::COOKIE, $response->getCookie(MemoryIdentity::COOKIE)->getValue());
    }
}
