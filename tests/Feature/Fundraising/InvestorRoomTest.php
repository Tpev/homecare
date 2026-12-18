<?php

namespace Tests\Feature\Fundraising;

use App\Models\User;
use App\Services\Fundraising\FundraisingStore;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InvestorRoomTest extends TestCase
{
    private FundraisingStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config([
            'database.default' => 'fundraising_test',
            'database.connections.fundraising_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);
        (require database_path('migrations/2026_12_18_180000_create_fundraising_tables.php'))->up();
        $this->store = new FundraisingStore;
    }

    public function test_both_areas_are_hidden_when_disabled_and_drafts_are_private(): void
    {
        config(['fundraising.enabled' => false]);
        $this->get('/admin/fundraising')->assertNotFound();
        $this->get('/investors/first')->assertNotFound();
        $this->get('/investor/first')->assertNotFound();
        $this->get('/investor/first/assets/styles')->assertNotFound();
        $this->postJson('/investor/first/actions', ['type' => 'ask'])->assertNotFound();

        config(['fundraising.enabled' => true]);
        $this->get('/investor/first')->assertNotFound();
        $this->get('/investor/first/assets/content')->assertForbidden();
        $this->post('/investor/first/access')->assertNotFound();
    }

    public function test_legacy_links_use_the_canonical_room_and_do_not_forward_untrusted_parameters(): void
    {
        $this->get('/investors/first')->assertNotFound();
        $this->store->founderAction($this->openRound());
        $this->get('/investors/first?returning=1&email=someone@example.test&next=https://example.test')
            ->assertStatus(302)->assertHeader('Location', '/investor/first?returning=1');
        $this->get('/investors/first?returning=0')->assertHeader('Location', '/investor/first');
        $this->get('/investor/first?returning=1')->assertOk()->assertViewIs('investors.access')
            ->assertSee('/investor/first/access', false)->assertSee('/investor/first/assets/styles', false);
        $this->get('/investors/first/assets/app')->assertForbidden();
        $this->postJson('/investors/first/actions', ['type' => 'reserve', 'amount' => 10000])->assertForbidden();
        $this->post('/investors/first/logout')->assertRedirect('/investor/first');
    }

    public function test_management_requires_an_active_administrator_on_the_explicit_list(): void
    {
        $this->get('/investor/first')->assertNotFound();
        $this->get('/admin/fundraising')->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', route('fundraising.manage'));
        $this->getJson('/admin/fundraising')->assertForbidden();
        $this->get('/admin/fundraising/assets/founder')->assertForbidden();
        $this->postJson('/admin/fundraising/actions', $this->openRound())->assertForbidden();

        // The global staff gate rechecks the account on every web request.
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, role TEXT, access_revoked_at DATETIME)');
        DB::statement('CREATE TABLE staff_access_blocks (kind TEXT, value TEXT)');
        DB::table('users')->insert([
            ['id' => 1, 'email' => 'owner@example.test', 'role' => 'caregiver'],
            ['id' => 2, 'email' => 'staff@example.test', 'role' => 'admin'],
            ['id' => 3, 'email' => 'other@example.test', 'role' => 'admin'],
        ]);
        $this->actingAs(User::findOrFail(3))->get('/admin/fundraising')->assertForbidden();
        $this->postJson('/admin/fundraising/actions', $this->openRound())->assertForbidden();
        $user = User::findOrFail(1);
        $this->actingAs($user)->get('/admin/fundraising')->assertForbidden();
        DB::table('users')->where('id', 1)->update(['role' => 'admin']);
        $this->actingAs($user->refresh());
        // Exclude unrelated app cleanup listeners while testing the global account gate.
        Event::fake([Logout::class]);
        DB::table('users')->where('id', 1)->update(['access_revoked_at' => now()]);
        $this->get('/admin/fundraising')->assertRedirect(route('login'));
        Event::assertDispatched(Logout::class);
        DB::table('users')->where('id', 1)->update(['access_revoked_at' => null]);
        $this->actingAs($user->refresh());
        $this->get('/admin/fundraising')->assertOk()->assertSee('data-mode="management"', false)
            ->assertSee('data-access-path="'.url('/investor').'/"', false)
            ->assertSee('/admin/fundraising/assets/app', false);
        $this->get('/admin/fundraising/assets/founder')->assertOk();
        $this->postJson('/admin/fundraising/actions', $this->openRound())
            ->assertOk()->assertJsonPath('rounds.0.status', 'open');
        $this->get('/investor/first')->assertViewIs('investors.access');

        $this->actingAs(User::findOrFail(2))->get('/admin/fundraising')->assertOk()
            ->assertSee('data-mode="management"', false)->assertDontSee(config('fundraising.notification_email'));
        $this->get('/admin/fundraising/assets/founder')->assertOk();
        $this->postJson('/admin/fundraising/actions', ['type' => 'status', 'roundId' => 'first', 'status' => 'closed'])
            ->assertOk()->assertJsonPath('rounds.0.status', 'closed');
    }

    public function test_investor_session_is_scoped_and_access_is_rechecked_for_assets_and_writes(): void
    {
        $this->store->founderAction($this->openRound());
        $this->get('/investor/first')->assertOk()->assertViewIs('investors.access')
            ->assertDontSee('data-state')->assertDontSee('/admin/fundraising');
        $this->get('/investor/first/assets/styles')->assertOk();
        $this->get('/investor/first/assets/overview')->assertForbidden();
        $this->postJson('/investor/first/actions', ['type' => 'reserve', 'amount' => 10000])->assertForbidden();

        $id = $this->store->identify('first', 'a@example.com', 'Avery');
        $other = $this->store->identify('first', 'b@example.com', 'Blair');
        $this->withSession(['fundraising.investors.first' => $id]);
        $this->get('/investor/first')->assertViewIs('investors.access');
        $this->postJson('/investor/first/actions', ['type' => 'ask', 'text' => 'Hello'])->assertForbidden();

        foreach ([$id, $other] as $person) {
            $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $person, 'status' => 'approved']);
        }
        $this->store->investorAction('first', $other, ['type' => 'reserve', 'amount' => 20000, 'note' => 'Private note']);
        $this->get('/investor/first')->assertOk()->assertViewIs('investors.room')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('data-mode="investor"', false)->assertSee('a@example.com')
            ->assertSee('/investor/first/assets/overview-style', false)->assertSee('/investor/first/assets/app', false)
            ->assertSee('/investor/first/actions', false)->assertSee('/investor/first/logout', false)
            ->assertDontSee('b@example.com')->assertDontSee('Private note')->assertDontSee('/admin/fundraising');
        $this->get('/investor/first/assets/founder')->assertNotFound();
        $this->get('/investor/first/assets/app')->assertOk();
        $this->get('/investor/first/assets/overview')->assertOk();
        $this->postJson('/investor/first/actions', $this->openRound())->assertUnprocessable();
        $this->postJson('/investor/first/actions', ['type' => 'reserve', 'amount' => 9999])->assertUnprocessable();
        $this->postJson('/investor/first/actions', [
            'type' => 'reserve', 'personId' => $other, 'amount' => 10000,
        ])->assertOk()->assertJsonCount(1, 'rounds.0.people')
            ->assertJsonPath('rounds.0.people.0.id', $id)->assertJsonPath('rounds.0.people.0.amount', 10000)
            ->assertJsonPath('rounds.0.reservedTotal', 30000)->assertDontSee('Private note');

        $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $id, 'status' => 'declined']);
        $this->get('/investor/first')->assertViewIs('investors.access');
        $this->get('/investor/first/assets/app')->assertForbidden();
        $this->postJson('/investor/first/actions', ['type' => 'reserve', 'amount' => 15000])->assertForbidden();
    }

    private function openRound(): array
    {
        return ['type' => 'status', 'roundId' => 'first', 'status' => 'open'];
    }
}
