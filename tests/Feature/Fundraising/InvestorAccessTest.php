<?php

namespace Tests\Feature\Fundraising;

use App\Mail\Fundraising\InvestorAccessCode;
use App\Services\Fundraising\FundraisingStore;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InvestorAccessTest extends TestCase
{
    private const APPLICANT = ['name' => 'Alex North', 'email' => 'Alex@example.com'];

    private const IDENTITY = 'fundraising.investors.first';

    private const CHALLENGE = 'fundraising.challenges.first';

    private FundraisingStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'fundraising_test',
            'database.connections.fundraising_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);
        Mail::fake();
        Queue::fake();
        (require database_path('migrations/2026_12_18_180000_create_fundraising_tables.php'))->up();
        $this->store = new FundraisingStore;
        $this->store->founderAction(['type' => 'status', 'roundId' => 'first', 'status' => 'open']);
    }

    public function test_verification_creates_a_pending_request_and_only_approval_unlocks_the_room(): void
    {
        $room = route('investors.room', 'first');
        $this->get($room)->assertOk()->assertSee('Request access');
        Mail::assertNothingSent();

        $code = $this->requestCode();
        $this->assertDatabaseCount('fundraising_investors', 0);
        $this->get($room)->assertOk()->assertSee('Verification code')->assertDontSee($code);
        $this->assertTrue(Hash::check($code, session(self::CHALLENGE.'.hash')));
        $sessionId = session()->getId();
        $this->post(route('investors.access.verify', 'first'), ['code' => $code])
            ->assertRedirect($room)->assertSessionMissing(self::CHALLENGE)->assertSessionHas(self::IDENTITY);
        $this->assertNotSame($sessionId, session()->getId());
        $id = session(self::IDENTITY);
        $this->assertDatabaseHas('fundraising_investors', [
            'id' => $id, 'name' => 'Alex North', 'email' => 'alex@example.com', 'status' => 'pending',
        ]);
        $this->get($room)->assertViewIs('investors.access')->assertViewHas('investorStatus', 'pending');

        $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $id, 'status' => 'approved']);
        $this->get($room)->assertOk()->assertViewIs('investors.room');
        $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $id, 'status' => 'declined']);
        $this->get($room)->assertViewIs('investors.access')->assertViewHas('investorStatus', 'declined');
    }

    public function test_returning_investor_can_sign_in_after_close_and_logout_is_isolated(): void
    {
        $id = $this->store->identify('first', 'alex@example.com', 'Alex North');
        $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $id, 'status' => 'approved']);
        $this->store->founderAction(['type' => 'status', 'roundId' => 'first', 'status' => 'closed']);
        $this->withSession(['fundraising.investors.second' => 'another-id', 'unrelated' => 'preserved']);
        $code = $this->requestCode(['email' => 'alex@example.com']);
        $challenge = session(self::CHALLENGE);
        $verify = route('investors.access.verify', 'first');
        $this->post($verify, ['code' => $code])->assertSessionHas(self::IDENTITY, $id);
        $this->get(route('investors.room', 'first'))->assertViewIs('investors.room');
        $this->post(route('investors.logout', 'first'))
            ->assertRedirect(route('investors.room', 'first'))
            ->assertSessionMissing(self::IDENTITY)->assertSessionMissing(self::CHALLENGE)
            ->assertSessionHas('fundraising.investors.second', 'another-id')->assertSessionHas('unrelated', 'preserved');
        $this->get(route('investors.room', 'first'))->assertViewIs('investors.access');

        // Simulate a second request with a copy of the already consumed challenge.
        $this->withSession([self::CHALLENGE => $challenge])->post($verify, ['code' => $code])
            ->assertSessionHasErrors('code')->assertSessionMissing(self::IDENTITY);
    }

    public function test_only_five_attempts_are_allowed_even_when_the_next_code_is_correct(): void
    {
        $code = $this->requestCode();
        $verify = route('investors.access.verify', 'first');
        for ($i = 1; $i <= 5; $i++) {
            $response = $this->post($verify, ['code' => '000000'])
                ->assertSessionHasErrors('code')->assertSessionMissing(self::IDENTITY);
            if ($i < 5) {
                $response->assertSessionHas(self::CHALLENGE);
            }
        }
        $response->assertSessionMissing(self::CHALLENGE);
        $this->post($verify, ['code' => $code])->assertSessionHasErrors('code')->assertSessionMissing(self::IDENTITY);
        $this->assertDatabaseCount('fundraising_investors', 0);
    }

    public function test_expired_code_cannot_create_a_request(): void
    {
        $code = $this->requestCode();
        $this->travel(InvestorAccessCode::MINUTES + 1)->minutes();
        $this->post(route('investors.access.verify', 'first'), ['code' => $code])
            ->assertSessionHasErrors('code')->assertSessionMissing(self::CHALLENGE)->assertSessionMissing(self::IDENTITY);
        $this->assertDatabaseCount('fundraising_investors', 0);
    }

    public function test_email_only_verification_does_not_create_new_investors(): void
    {
        $code = $this->requestCode(['email' => 'alex@example.com']);
        $this->post(route('investors.access.verify', 'first'), ['code' => $code])
            ->assertSessionHasErrors('email')->assertSessionMissing(self::IDENTITY);
        $this->assertDatabaseCount('fundraising_investors', 0);
    }

    public function test_recipient_limit_is_case_insensitive_and_expires(): void
    {
        $send = route('investors.access.send', 'first');
        for ($i = 0; $i < 3; $i++) {
            $this->post($send, self::APPLICANT)->assertSessionHasNoErrors();
        }
        $this->post($send, ['email' => 'alex@example.com'])->assertSessionHasErrors('email');
        Mail::assertSent(InvestorAccessCode::class, 3);
        $this->travel(16)->minutes();
        $this->post($send, self::APPLICANT)->assertSessionHasNoErrors();
        Mail::assertSent(InvestorAccessCode::class, 4);
    }

    public function test_invalid_inputs_and_log_transport_send_no_codes(): void
    {
        $send = route('investors.access.send', 'first');
        $this->post($send, ['email' => 'invalid', 'name' => ''])->assertSessionHasErrors(['email', 'name']);
        config(['mail.default' => 'log']);
        $this->post($send, self::APPLICANT)->assertSessionHasErrors('email')->assertSessionMissing(self::CHALLENGE);
        Mail::assertNothingSent();
    }

    private function requestCode(array $data = self::APPLICANT): string
    {
        $this->post(route('investors.access.send', 'first'), $data)
            ->assertRedirect(route('investors.room', 'first'))->assertSessionHasNoErrors()
            ->assertSessionHas(self::CHALLENGE)->assertSessionMissing(self::IDENTITY);
        Mail::assertSent(InvestorAccessCode::class, 1);
        $mail = Mail::sent(InvestorAccessCode::class)->first();
        $this->assertTrue($mail->hasTo('alex@example.com'));
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $mail->code);

        return $mail->code;
    }
}
