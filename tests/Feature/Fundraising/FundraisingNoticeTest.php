<?php

namespace Tests\Feature\Fundraising;

use App\Jobs\Fundraising\SendFundraisingNotice;
use App\Mail\Fundraising\FundraisingNotice;
use App\Mail\Fundraising\InvestorAccessCode;
use App\Services\Fundraising\FundraisingStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class FundraisingNoticeTest extends TestCase
{
    private FundraisingStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://room.example.test/',
            'database.default' => 'notice_test',
            'database.connections.notice_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);
        Mail::fake();
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, role TEXT, access_revoked_at DATETIME)');
        DB::statement('CREATE TABLE staff_access_blocks (kind TEXT, value TEXT)');
        DB::table('users')->insert([
            ['id' => 1, 'role' => 'admin', 'email' => 'owner-login@example.test'],
            ['id' => 2, 'role' => 'admin', 'email' => 'other@example.test'],
        ]);
        (require database_path('migrations/2026_12_18_180000_create_fundraising_tables.php'))->up();
        $this->store = new FundraisingStore;
        $this->store->founderAction(['type' => 'status', 'roundId' => 'first', 'status' => 'open']);
    }

    public function test_new_verified_request_approval_and_reservation_notify_only_their_recipients(): void
    {
        $applicant = ['name' => 'Taylor Morgan', 'email' => 'taylor@example.test'];
        $this->post('/investor/first/access', $applicant)->assertSessionHasNoErrors();
        Mail::assertNotSent(FundraisingNotice::class);
        $code = Mail::sent(InvestorAccessCode::class)->sole()->code;
        $this->post('/investor/first/verify', ['code' => $code])->assertSessionHasNoErrors();
        $id = session('fundraising.investors.first');
        $this->assertSame($id, $this->store->identify('first', $applicant['email'], 'Other name'));
        $this->access($id, 'approved');
        $this->access($id, 'approved');

        $this->postJson('/investor/first/actions', ['type' => 'reserve', 'amount' => 9999])->assertUnprocessable();
        Mail::assertSent(FundraisingNotice::class, 2);
        foreach (['Private note', 'Another note'] as $note) {
            $this->postJson('/investor/first/actions', ['type' => 'reserve', 'amount' => 10000, 'note' => $note])->assertOk();
        }

        $inbox = config('fundraising.notification_email');
        $expected = [
            ['request', $inbox, '/admin/fundraising#founder/first/requests'],
            ['approved', 'taylor@example.test', '/investor/first?returning=1'],
            ['reservation', $inbox, '/admin/fundraising#founder/first/reservations'],
        ];
        $notices = Mail::sent(FundraisingNotice::class)->values();
        $this->assertCount(3, $notices);
        foreach ($expected as $index => [$kind, $address, $path]) {
            $notice = $notices[$index];
            $this->assertSame($kind, $notice->kind);
            $this->assertTrue($notice->hasTo($address));
            $this->assertCount(1, $notice->to);
            $this->assertSame([], $notice->cc);
            $this->assertSame([], $notice->bcc);
            $this->assertSame('https://room.example.test'.$path, $notice->url);
            $notice->assertSeeInHtml($notice->url);
            $notice->assertSeeInText($notice->url);
            foreach ([$applicant['name'], $applicant['email'], $code, 'Private note', '$10,000', $id] as $private) {
                $notice->assertDontSeeInHtml($private);
                $notice->assertDontSeeInText($private);
            }
        }

        $this->postJson('/investor/first/actions', ['type' => 'reserve', 'amount' => 15000])->assertOk();
        $this->assertTrue(Mail::sent(FundraisingNotice::class)->last()->hasTo($inbox));
        $this->postJson('/investor/first/actions', ['type' => 'withdraw'])->assertOk();
        Mail::assertSent(FundraisingNotice::class, 4);
    }

    public function test_an_approval_url_is_only_a_route_and_attaches_no_identity(): void
    {
        $id = $this->store->identify('first', 'taylor@example.test', 'Taylor');
        $this->access($id, 'approved');
        $notice = Mail::sent(FundraisingNotice::class)->last();
        $this->get($notice->url)->assertOk()->assertViewIs('investors.access')
            ->assertSee('Send verification code')->assertDontSee('data-state')
            ->assertDontSee('taylor@example.test')->assertSessionMissing('fundraising.investors.first');
        $this->get('/investor/first/assets/overview')->assertForbidden();
        $this->postJson('/investor/first/actions', ['type' => 'reserve', 'amount' => 10000])->assertForbidden();

        $this->post('/investor/first/access', ['email' => 'other@example.test']);
        $code = Mail::sent(InvestorAccessCode::class)->sole()->code;
        $this->post('/investor/first/verify', ['code' => $code])->assertSessionHasErrors('email');
        $this->get($notice->url)->assertViewIs('investors.access');
        $this->withSession(['fundraising.investors.first' => $id])->get($notice->url)->assertViewIs('investors.room')
            ->assertDontSee(config('fundraising.notification_email'));
        $this->access($id, 'declined');
        $this->get($notice->url)->assertViewIs('investors.access');
    }

    public function test_uncommitted_requests_are_never_sent_and_queued_approvals_recheck_access(): void
    {
        Queue::fake();
        DB::beginTransaction();
        $this->store->identify('first', 'rolledback@example.test', 'Rollback');
        Queue::assertNothingPushed();
        DB::rollBack();
        Queue::assertNothingPushed();
        $id = $this->store->identify('first', 'taylor@example.test', 'Taylor');
        $this->access($id, 'approved');
        Queue::assertPushed(SendFundraisingNotice::class, 2);
        $this->access($id, 'declined');
        foreach (Queue::pushed(SendFundraisingNotice::class) as $job) {
            $job->handle();
        }
        Mail::assertNothingSent();
    }

    public function test_only_the_selected_active_authorized_founder_can_receive_alerts(): void
    {
        config(['fundraising.notification_email' => 'alerts@example.test']);
        $this->store->identify('first', 'first@example.test', 'One');
        Mail::assertSent(FundraisingNotice::class, fn ($notice) => $notice->hasTo('alerts@example.test'));
        DB::table('users')->where('id', 1)->update(['access_revoked_at' => now()]);
        $this->store->identify('first', 'second@example.test', 'Two');
        DB::table('users')->where('id', 1)->update(['access_revoked_at' => null]);
        config(['fundraising.founder_ids' => ['2']]);
        $this->store->identify('first', 'third@example.test', 'Three');
        config(['fundraising.founder_ids' => ['1', '2'], 'mail.default' => 'log']);
        $this->store->identify('first', 'fourth@example.test', 'Four');
        Mail::assertSent(FundraisingNotice::class, 1);
        $this->assertDatabaseCount('fundraising_investors', 4);
    }

    public function test_blocked_or_missing_alert_inbox_never_falls_back_to_a_login_email(): void
    {
        config(['fundraising.notification_email' => 'blocked@example.test']);
        DB::table('staff_access_blocks')->insert(['kind' => 'email', 'value' => 'blocked@example.test']);
        $this->store->identify('first', 'first@example.test', 'One');
        config(['fundraising.notification_email' => null]);
        $this->store->identify('first', 'second@example.test', 'Two');
        Mail::assertNothingSent();
        $this->assertDatabaseCount('fundraising_investors', 2);
    }

    private function access(string $id, string $status): void
    {
        $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $id, 'status' => $status]);
    }
}
