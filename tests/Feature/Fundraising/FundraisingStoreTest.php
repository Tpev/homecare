<?php

namespace Tests\Feature\Fundraising;

use App\Services\Fundraising\FundraisingStore;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FundraisingStoreTest extends TestCase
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

    public function test_round_is_a_draft_with_no_contacts_and_only_creates_verified_requests_when_open(): void
    {
        $first = $this->store->founderState()['rounds'][0];
        $this->assertSame('draft', $this->store->roundStatus('first'));
        $this->assertSame([], $first['people']);
        $this->assertSame(0, $first['reservedTotal']);
        $this->assertSame(350000, $first['target']);
        $this->assertSame(8000000, $first['valuation']);
        $this->assertSame('post-money-safe', $first['instrument']);
        $this->assertEquals(20, $first['discount']);
        $this->assertNull($this->store->identify('first', 'a@example.com', 'Alex'));
        $this->setStatus('open');
        $this->assertNull($this->store->identify('first', 'a@example.com', null));
        $alex = $this->store->identify('first', ' A@Example.com ', 'Alex');
        $this->assertSame('pending', $this->store->investorStatus('first', $alex));
        $this->assertSame($alex, $this->store->identify('first', 'a@example.com', 'Changed'));
        $this->assertSame('Alex', $this->store->founderState()['rounds'][0]['people'][0]['name']);
        $this->assertForbidden(fn () => $this->store->investorState('first', $alex));
        $this->assertForbidden(fn () => $this->store->investorAction('first', $alex, ['type' => 'reserve', 'amount' => 10000]));
    }

    public function test_investor_state_returns_only_their_own_records_and_the_approved_aggregate(): void
    {
        $this->setStatus('open');
        $alex = $this->approved('Alex');
        $riley = $this->approved('Riley');
        $this->store->investorAction('first', $riley, ['type' => 'reserve', 'amount' => '25000', 'note' => 'Hidden']);
        $this->store->investorAction('first', $riley, ['type' => 'ask', 'text' => 'Not for Alex']);
        $this->store->investorAction('first', $alex, ['type' => 'reserve', 'amount' => '10000', 'personId' => $riley]);
        $this->store->investorAction('first', $alex, ['type' => 'ask', 'text' => 'When?']);
        $state = $this->store->investorState('first', $alex)['rounds'][0];
        $this->assertSame(2, $state['reservationCount']);
        $this->assertSame(35000, $state['reservedTotal']);
        $this->assertCount(1, $state['people']);
        $this->assertSame(10000, $state['people'][0]['amount']);
        $this->assertSame('', $state['people'][0]['note']);
        $this->assertSame(['When?'], array_column($state['people'][0]['questions'], 'text'));
        $this->setStatus('closed');
        $this->store->founderAction([
            'type' => 'answer', 'roundId' => 'first', 'personId' => $alex,
            'questionId' => $state['people'][0]['questions'][0]['id'], 'answer' => 'Tomorrow.',
        ]);
        $this->assertSame('Tomorrow.', $this->store->investorState('first', $alex)['rounds'][0]['people'][0]['questions'][0]['answer']);
        $this->store->investorAction('first', $alex, ['type' => 'withdraw']);
        $this->assertSame(25000, $this->store->founderState()['rounds'][0]['reservedTotal']);
        $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $riley, 'status' => 'declined']);
        $this->assertSame(0, $this->store->investorState('first', $alex)['rounds'][0]['reservedTotal']);
        $this->assertForbidden(fn () => $this->store->investorState('first', $riley));
    }

    public function test_rejects_bad_amounts_wrong_roles_and_activity_after_closing(): void
    {
        $this->setStatus('open');
        $id = $this->approved('Alex');
        foreach (['0', '-1', '9999', true, '1e5', '10000.25', [], 9007199254740992] as $value) {
            $this->assertInvalid(fn () => $this->store->investorAction('first', $id, ['type' => 'reserve', 'amount' => $value]));
        }
        $this->assertInvalid(fn () => $this->store->investorAction('first', $id, ['type' => 'status', 'status' => 'closed']));
        $this->assertInvalid(fn () => $this->store->founderAction(['type' => 'reserve', 'roundId' => 'first', 'personId' => $id, 'amount' => 10000]));
        $this->store->investorAction('first', $id, ['type' => 'reserve', 'amount' => 10000]);
        $first = $this->store->founderState()['rounds'][0];
        $this->assertInvalid(fn () => $this->store->founderAction(['type' => 'edit', 'roundId' => 'first', 'minimum' => 12000] + $first));
        $this->setStatus('closed');
        $this->assertInvalid(fn () => $this->store->investorAction('first', $id, ['type' => 'reserve', 'amount' => 20000]));
        $this->assertInvalid(fn () => $this->store->investorAction('first', $id, ['type' => 'ask', 'text' => 'Test']));
        $this->assertSame(10000, $this->store->founderState()['rounds'][0]['reservedTotal']);
    }

    public function test_new_round_terms_and_permissions_are_independent(): void
    {
        $this->setStatus('open');
        $alex = $this->approved('Alex');
        $terms = [
            'name' => 'Seed', 'instrument' => 'post-money-safe', 'target' => '600000',
            'valuation' => '9000000', 'discount' => '12.5', 'minimum' => '20000',
        ];
        $this->store->founderAction(['type' => 'create', 'status' => 'open'] + $terms);
        $second = $this->store->founderState()['rounds'][0];
        $this->assertSame('draft', $second['status']);
        $this->assertSame(12.5, $second['discount']);
        $this->store->founderAction(['type' => 'edit', 'roundId' => $second['id'], 'instrument' => 'valuation'] + $terms);
        $this->assertNull($this->store->founderState()['rounds'][0]['discount']);
        $this->store->founderAction(['type' => 'status', 'roundId' => $second['id'], 'status' => 'open']);
        $this->assertForbidden(fn () => $this->store->investorState($second['id'], $alex));
        $this->assertNotSame($alex, $this->store->identify($second['id'], 'alex@example.com', 'Alex'));
    }

    private function approved(string $name): string
    {
        $id = $this->store->identify('first', $name.'@example.com', $name);
        $this->store->founderAction(['type' => 'access', 'roundId' => 'first', 'personId' => $id, 'status' => 'approved']);

        return $id;
    }

    private function setStatus(string $status): void
    {
        $this->store->founderAction(['type' => 'status', 'roundId' => 'first', 'status' => $status]);
    }

    private function assertForbidden(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected investor access to be denied.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    private function assertInvalid(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected validation to reject this action.');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
    }
}
