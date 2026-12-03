<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\PartnerLead;
use App\Models\PartnerLeadCredit;
use App\Models\PartnerProfile;
use App\Models\PartnerSubscription;
use App\Models\User;
use App\Services\Partners\PartnerCreditGrantService;
use App\Services\Partners\PartnerLeadService;
use App\Services\Partners\PartnerStripeGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PartnerCreditGrantTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PartnerCreditGrantService $grants;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        $this->mock(PartnerStripeGateway::class);
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->grants = app(PartnerCreditGrantService::class);
    }

    public function test_admin_grant_records_entitlement_and_audit_without_a_payment_or_invoice(): void
    {
        $partner = $this->partner();
        $key = (string) Str::uuid();
        $credit = $this->grants->grant($partner, $this->admin, 25, '  Welcome allocation  ', $key);

        $this->assertSame('manual', $credit->source);
        $this->assertSame($partner->id, $credit->partner_profile_id);
        $this->assertSame($key, $credit->manual_grant_key);
        $this->assertSame($this->admin->id, $credit->granted_by_user_id);
        $this->assertTrue($credit->adminGrantedBy->is($this->admin));
        $this->assertSame('Welcome allocation', $credit->grant_reason);
        $this->assertNotNull($credit->granted_at);
        $this->assertSame(25, $credit->quantity);
        $this->assertSame(0, $credit->used_quantity);
        $this->assertSame(0, $credit->amount_cents);
        $this->assertSame('usd', $credit->currency);
        foreach (['partner_subscription_id', 'stripe_invoice_id', 'stripe_payment_intent_id', 'stripe_charge_id',
            'period_start', 'period_end', 'paid_at', 'invoice_number', 'hosted_url', 'pdf_url'] as $field) {
            $this->assertNull($credit->$field, $field);
        }
        $this->assertSame(25, $partner->remainingLeadCredits());
        $this->assertDatabaseCount('partner_subscriptions', 0);
        $this->assertDatabaseCount('partner_leads', 0);
        $this->assertDatabaseCount('partner_lead_claims', 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_duplicate_request_is_idempotent_and_conflicting_reuse_is_rejected(): void
    {
        $partner = $this->partner();
        $key = (string) Str::uuid();
        $first = $this->grants->grant($partner, $this->admin, 12, 'Support adjustment', $key);
        $second = $this->grants->grant($partner, $this->admin, 12, ' Support adjustment ', strtoupper($key));
        $this->assertTrue($first->is($second));
        $this->assertDatabaseCount('partner_lead_credits', 1);
        $this->assertSame(12, $partner->remainingLeadCredits());
        $this->assertValidation(fn () => $this->grants->grant($partner, $this->admin, 13, 'Support adjustment', $key), 'grant');
        $this->assertValidation(fn () => $this->grants->grant($partner, $this->admin, 12, 'Another reason', $key), 'grant');
        $this->assertValidation(fn () => $this->grants->grant($this->partner(), $this->admin, 12, 'Support adjustment', $key), 'grant');
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $this->assertValidation(fn () => $this->grants->grant($partner, $otherAdmin, 12, 'Support adjustment', $key), 'grant');
        $this->assertDatabaseCount('partner_lead_credits', 1);
    }

    public function test_quantity_reason_and_request_key_are_validated_without_issuing_credit(): void
    {
        $partner = $this->partner();
        foreach ([0, -1, 100001] as $quantity) {
            $this->assertValidation(fn () => $this->grants->grant($partner, $this->admin, $quantity, 'Reason', (string) Str::uuid()), 'quantity');
        }
        foreach (['  ', str_repeat('r', 1001)] as $reason) {
            $this->assertValidation(fn () => $this->grants->grant($partner, $this->admin, 1, $reason, (string) Str::uuid()), 'reason');
        }
        $this->assertValidation(fn () => $this->grants->grant($partner, $this->admin, 1, 'Reason', 'not-a-uuid'), 'requestKey');
        $this->assertDatabaseCount('partner_lead_credits', 0);
    }

    public function test_only_current_active_administrators_can_grant(): void
    {
        $partner = $this->partner();
        foreach (['partner', 'family', 'caregiver', 'customer_success'] as $role) {
            $actor = User::factory()->create(['role' => $role]);
            $this->assertForbidden(fn () => $this->grants->grant($partner, $actor, 5, 'Reason', (string) Str::uuid()));
        }
        DB::table('users')->where('id', $this->admin->id)->update(['role' => 'family']);
        $this->assertForbidden(fn () => $this->grants->grant($partner, $this->admin, 5, 'Reason', (string) Str::uuid()));
        DB::table('users')->where('id', $this->admin->id)->update(['role' => 'admin', 'access_revoked_at' => now()]);
        $this->assertForbidden(fn () => $this->grants->grant($partner, $this->admin, 5, 'Reason', (string) Str::uuid()));
        DB::table('users')->where('id', $this->admin->id)->update(['access_revoked_at' => null]);
        DB::table('staff_access_blocks')->insert(['kind' => 'email', 'value' => strtolower($this->admin->email),
            'reason' => 'Grant access test', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertForbidden(fn () => $this->grants->grant($partner, $this->admin, 5, 'Reason', (string) Str::uuid()));
        $this->assertDatabaseCount('partner_lead_credits', 0);
    }

    public function test_target_must_be_an_active_partner_but_approval_can_be_pending_or_paused(): void
    {
        $partner = $this->partner(['status' => 'new']);
        $this->grants->grant($partner, $this->admin, 3, 'Onboarding allocation', (string) Str::uuid());
        $partner->update(['status' => 'paused']);
        $this->grants->grant($partner, $this->admin, 2, 'Service adjustment', (string) Str::uuid());
        $this->assertSame(5, $partner->remainingLeadCredits());
        $this->assertValidation(fn () => $this->send($partner, $this->lead()), 'assignment');
        $partner->user->update(['role' => 'family']);
        $this->assertValidation(fn () => $this->grants->grant($partner, $this->admin, 5, 'Reason', (string) Str::uuid()), 'grant');
        $partner->user->forceFill(['role' => 'partner', 'access_revoked_at' => now()])->save();
        $this->assertValidation(fn () => $this->grants->grant($partner, $this->admin, 5, 'Reason', (string) Str::uuid()), 'grant');
        $this->assertDatabaseCount('partner_lead_credits', 2);
    }

    public function test_manual_grants_fund_delivery_and_keep_the_same_exclusivity_rule(): void
    {
        $partner = $this->partner();
        $credit = $this->grants->grant($partner, $this->admin, 2, 'Two introductions', (string) Str::uuid());
        $lead = $this->lead();
        $delivery = $this->send($partner, $lead);
        $this->assertSame($credit->id, $delivery->partner_lead_credit_id);
        $this->assertSame(1, $credit->fresh()->used_quantity);
        $this->assertSame(1, $partner->remainingLeadCredits());
        $this->assertDatabaseCount('partner_lead_claims', 3);
        $this->assertValidation(fn () => $this->send($partner, $lead), 'assignment');
        $this->assertSame(1, $credit->fresh()->used_quantity);
        $this->assertDatabaseCount('partner_leads', 1);
    }

    public function test_usable_balance_excludes_unpaid_suspended_spent_and_incomplete_grants(): void
    {
        $partner = $this->partner();
        $this->paidCredit($partner, ['quantity' => 10, 'used_quantity' => 3]);
        $this->paidCredit($partner, ['paid_at' => null]);
        $this->paidCredit($partner, ['suspended_at' => now()]);
        $this->paidCredit($partner, ['used_quantity' => 25]);
        $good = $this->grants->grant($partner, $this->admin, 5, 'Valid grant', (string) Str::uuid());
        $held = $this->grants->grant($partner, $this->admin, 30, 'Held grant', (string) Str::uuid());
        $held->update(['suspended_at' => now()]);
        $incomplete = $this->grants->grant($partner, $this->admin, 40, 'Incomplete grant', (string) Str::uuid());
        $incomplete->update(['granted_at' => null]);
        $unknown = $this->paidCredit($partner, ['source' => 'unknown']);
        $this->assertSame(12, $partner->remainingLeadCredits());
        $this->assertSame(2, $partner->leadCredits()->usable()->count());
        $this->assertTrue($partner->leadCredits()->usable()->whereKey($good->id)->exists());
        $this->assertFalse($partner->leadCredits()->usable()->whereKey($unknown->id)->exists());
    }

    public function test_delivery_consumes_paid_and_manual_credits_in_entitlement_order(): void
    {
        $partner = $this->partner();
        $oldest = $this->paidCredit($partner, ['quantity' => 1, 'paid_at' => now()->subDays(3)]);
        $manual = $this->grants->grant($partner, $this->admin, 1, 'Manual introduction', (string) Str::uuid());
        $manual->update(['granted_at' => now()->subDays(2)]);
        $newest = $this->paidCredit($partner, ['paid_at' => now()->subDay()]);
        $this->assertSame($oldest->id, $this->send($partner, $this->lead())->partner_lead_credit_id);
        $this->assertSame($manual->id, $this->send($partner, $this->lead(2))->partner_lead_credit_id);
        $this->assertSame(0, $newest->fresh()->used_quantity);
        $this->assertSame(25, $partner->remainingLeadCredits());
    }

    public function test_deleting_a_granting_admin_does_not_remove_the_entitlement_or_reason(): void
    {
        $partner = $this->partner();
        $credit = $this->grants->grant($partner, $this->admin, 9, 'Retained grant record', (string) Str::uuid());
        DB::table('users')->where('id', $this->admin->id)->delete();
        $credit->refresh();
        $this->assertNull($credit->granted_by_user_id);
        $this->assertNull($credit->adminGrantedBy);
        $this->assertSame('Retained grant record', $credit->grant_reason);
        $this->assertSame(9, $partner->remainingLeadCredits());
    }

    public function test_migration_rollback_refuses_to_erase_manual_grants(): void
    {
        $partner = $this->partner();
        $credit = $this->grants->grant($partner, $this->admin, 2, 'Preserve this history', (string) Str::uuid());
        $migration = require database_path('migrations/2026_12_04_000100_add_manual_partner_lead_credits.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve manual credits.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Manual partner credits', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('partner_lead_credits', 'source'));
        $this->assertDatabaseHas('partner_lead_credits', ['id' => $credit->id, 'source' => 'manual', 'quantity' => 2]);
    }

    public function test_migration_preserves_existing_paid_credit_delivery_links_and_invoice_uniqueness(): void
    {
        DB::rollBack();
        $partner = $this->partner();
        $credit = $this->paidCredit($partner);
        $delivery = PartnerLead::create([
            'partner_profile_id' => $partner->id, 'partner_lead_credit_id' => $credit->id,
            'source_lead_id' => 100001, 'category' => 'meal_delivery', 'contact_name' => 'Existing delivery',
            'service_context' => 'Requested meals.', 'assigned_at' => now(),
            'sharing_confirmed_at' => now(), 'geography_confirmed_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_12_04_000100_add_manual_partner_lead_credits.php');
        $this->assertFalse($migration->withinTransaction);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('partner_lead_credits', 'source'));
        $migration->up();
        $this->assertSame($credit->id, $delivery->fresh()->partner_lead_credit_id);
        $this->assertSame('stripe', $credit->fresh()->source);
        $this->assertNotNull($credit->fresh()->paid_at);
        $this->assertSame(25, $partner->remainingLeadCredits());
        $indexes = collect(Schema::getIndexes('partner_lead_credits'));
        $this->assertTrue($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['stripe_invoice_id']));
        $this->assertTrue($indexes->contains(fn (array $index): bool => $index['unique']
            && $index['columns'] === ['partner_subscription_id', 'period_start', 'period_end']));
        $duplicate = $credit->fresh()->getAttributes();
        unset($duplicate['id']);
        $duplicate['period_start'] = now()->subYear()->toDateTimeString();
        try {
            DB::table('partner_lead_credits')->insert($duplicate);
            $this->fail('Stripe invoice IDs must remain unique.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertStringContainsString('stripe_invoice_id', $exception->getMessage());
        }
    }

    private function partner(array $overrides = []): PartnerProfile
    {
        $user = User::factory()->create(['role' => 'partner']);

        return PartnerProfile::create(array_replace([
            'user_id' => $user->id, 'business_name' => 'Credit Example '.$user->id,
            'contact_name' => $user->name, 'contact_email' => $user->email, 'contact_phone' => '9195550100',
            'categories' => ['meal_delivery'], 'coverage_states' => ['NC'], 'coverage_type' => 'entire_states',
            'status' => 'approved', 'submitted_at' => now(), 'terms_accepted_at' => now(),
        ], $overrides));
    }

    private function paidCredit(PartnerProfile $partner, array $overrides = []): PartnerLeadCredit
    {
        $subscription = PartnerSubscription::create([
            'public_id' => (string) Str::uuid(), 'plan' => 'monthly', 'partner_profile_id' => $partner->id,
            'stripe_customer_id' => 'cus_credit_'.$partner->id, 'quantity' => 25, 'unit_price_cents' => 3000,
            'currency' => 'usd', 'status' => 'active',
        ]);

        return PartnerLeadCredit::create(array_replace([
            'partner_profile_id' => $partner->id, 'partner_subscription_id' => $subscription->id,
            'stripe_invoice_id' => 'in_credit_'.Str::random(12), 'quantity' => 25, 'used_quantity' => 0,
            'amount_cents' => 75000, 'currency' => 'usd', 'period_start' => now()->startOfMonth(),
            'period_end' => now()->addMonth()->startOfMonth(), 'paid_at' => now(),
        ], $overrides));
    }

    private function lead(int $number = 1): Lead
    {
        return Lead::create([
            'lead_type' => Lead::TYPE_FAMILY, 'name' => 'Credit Contact '.$number,
            'email' => 'credit-contact-'.$number.'@example.test', 'phone' => '919555010'.$number,
            'location' => 'Raleigh, NC', 'zip' => '27601', 'status' => 'new', 'source' => 'manual',
            'data' => ['care_preferences' => ['additional_services' => ['Meal delivery']]],
        ]);
    }

    private function send(PartnerProfile $partner, Lead $lead): PartnerLead
    {
        return app(PartnerLeadService::class)->assign($partner, $lead, 'meal_delivery', $this->admin, true, true);
    }

    private function assertValidation(callable $call, string $field): void
    {
        try {
            $call();
            $this->fail('Expected validation failure for '.$field);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function assertForbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected grant authorization failure.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
