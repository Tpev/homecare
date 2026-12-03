<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\PartnerLead;
use App\Models\PartnerLeadCredit;
use App\Models\PartnerProfile;
use App\Models\PartnerSubscription;
use App\Models\User;
use App\Services\Partners\PartnerCrmService;
use App\Services\Partners\PartnerLeadService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

class PartnerCrmServiceTest extends TestCase
{
    use RefreshDatabase;

    private PartnerCrmService $crm;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        $this->crm = app(PartnerCrmService::class);
    }

    public function test_manual_leads_have_no_purchase_or_admin_crm_side_effects(): void
    {
        $partner = $this->partner();
        $credit = $this->credit($partner);
        $leadCount = Lead::count();
        $lead = $this->crm->createManual($partner->user, $this->contact() + [
            'origin' => 'lolo', 'partner_profile_id' => 99999, 'source_lead_id' => 42,
            'lead_id' => 42, 'partner_lead_credit_id' => $credit->id, 'sales_status' => 'won',
            'sharing_confirmed_at' => now(), 'geography_confirmed_at' => now(),
            'assigned_by_user_id' => 99999, 'follow_up_on' => '2026-12-04',
        ]);

        $this->assertSame($partner->id, $lead->partner_profile_id);
        $this->assertSame('manual', $lead->origin);
        $this->assertSame('new', $lead->sales_status);
        $this->assertSame('2026-12-04', $lead->follow_up_on->toDateString());
        $this->assertSame('alex@example.test', $lead->contact_email);
        $this->assertSame('+19195550101', $lead->contact_phone);
        $this->assertSame('Alex Sample', $lead->contact_name);
        foreach (['source_lead_id', 'lead_id', 'partner_lead_credit_id', 'sharing_confirmed_at', 'geography_confirmed_at', 'assigned_by_user_id'] as $field) {
            $this->assertNull($lead->$field, $field);
        }
        $this->assertNotNull($lead->assigned_at);
        $this->assertSame(0, $credit->fresh()->used_quantity);
        $this->assertSame($leadCount, Lead::count());
        $this->assertDatabaseCount('partner_lead_claims', 0);
        $this->assertSame(25, $partner->remainingLeadCredits());
        $this->assertSame('created', $lead->activities()->sole()->type);
        $this->assertSame($partner->user_id, $lead->activities()->sole()->user_id);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_own_contacts_can_share_contact_details_without_claiming_marketplace_exclusivity(): void
    {
        $first = $this->partner(['status' => 'new']);
        $second = $this->partner(['status' => 'paused']);
        $manualA = $this->crm->createManual($first->user, $this->contact());
        $manualB = $this->crm->createManual($first->user, $this->contact());
        $manualC = $this->crm->createManual($second->user, $this->contact(['category' => 'other']));

        $this->assertNotSame($manualA->id, $manualB->id);
        $this->assertSame('Other service', $manualC->categoryLabel());
        $this->assertSame('Your own lead', $manualC->originLabel());
        $this->assertSame(0, PartnerLead::delivered()->count());
        $this->assertDatabaseCount('partner_lead_claims', 0);
        $this->assertDatabaseCount('partner_lead_credits', 0);
    }

    public function test_manual_contact_validation_requires_usable_contact_and_valid_bounded_fields(): void
    {
        $partner = $this->partner();
        foreach ([
            [['contact_email' => ' ', 'contact_phone' => ''], 'contact_email'],
            [['contact_email' => 'bad-email'], 'contact_email'],
            [['contact_phone' => '123'], 'contact_phone'],
            [['contact_phone' => '9195550101 ext 3'], 'contact_phone'],
            [['contact_name' => ' '], 'contact_name'],
            [['contact_name' => str_repeat('a', 201)], 'contact_name'],
            [['category' => 'admin'], 'category'],
            [['location' => str_repeat('a', 256)], 'location'],
            [['zip' => str_repeat('1', 21)], 'zip'],
            [['service_context' => str_repeat('x', 5001)], 'service_context'],
            [['follow_up_on' => '2026-02-31'], 'follow_up_on'],
            [['follow_up_on' => 'tomorrow'], 'follow_up_on'],
        ] as [$changes, $field]) {
            $this->assertValidation(fn () => $this->crm->createManual($partner->user, $this->contact($changes)), $field);
        }
        $emailOnly = $this->crm->createManual($partner->user, $this->contact(['contact_phone' => '']));
        $phoneOnly = $this->crm->createManual($partner->user, $this->contact(['contact_email' => '', 'contact_phone' => '+44 20 7946 0958']));
        $this->assertNull($emailOnly->contact_phone);
        $this->assertNull($phoneOnly->contact_email);
        $this->assertSame('+442079460958', $phoneOnly->contact_phone);
        $this->assertDatabaseCount('partner_leads', 2);
    }

    public function test_notes_statuses_and_followups_record_the_current_author_and_only_actual_changes(): void
    {
        $partner = $this->partner();
        $lead = $this->crm->createManual($partner->user, $this->contact());
        $this->crm->updateStatus($partner->user, $lead->id, 'contacted');
        $this->crm->updateStatus($partner->user, $lead->id, 'contacted');
        $this->crm->updateFollowUp($partner->user, $lead->id, '2026-12-05');
        $this->crm->updateFollowUp($partner->user, $lead->id, '2026-12-05');
        $note = $this->crm->addNote($partner->user, $lead->id, '  Called the daughter. <script>literal text</script>  ');
        $this->crm->updateFollowUp($partner->user, $lead->id, '');
        $this->crm->updateFollowUp($partner->user, $lead->id, null);

        $this->assertSame('Called the daughter. <script>literal text</script>', $note->body);
        $this->assertSame($partner->user_id, $note->user_id);
        $this->assertSame($partner->user_id, $note->user->id);
        $this->assertSame($lead->id, $note->lead->id);
        $this->assertSame('Contacted', $lead->fresh()->statusLabel());
        $this->assertSame(['from' => 'new', 'to' => 'contacted'], $lead->activities()->where('type', 'status')->sole()->metadata);
        $this->assertSame(2, $lead->activities()->where('type', 'follow_up')->count());
        $this->assertSame(['from' => '2026-12-05', 'to' => null], $lead->activities()->where('type', 'follow_up')->latest('id')->first()->metadata);
        $this->assertNull($lead->fresh()->follow_up_on);
        $this->assertSame(5, $lead->activities()->count());
    }

    public function test_invalid_notes_status_and_followup_leave_records_unchanged(): void
    {
        $partner = $this->partner();
        $lead = $this->crm->createManual($partner->user, $this->contact());
        $this->assertValidation(fn () => $this->crm->addNote($partner->user, $lead->id, " \n\t "), 'note');
        $this->assertValidation(fn () => $this->crm->addNote($partner->user, $lead->id, str_repeat('x', 5001)), 'note');
        $this->assertValidation(fn () => $this->crm->updateStatus($partner->user, $lead->id, 'refunded'), 'sales_status');
        $this->assertValidation(fn () => $this->crm->updateFollowUp($partner->user, $lead->id, '2026-13-01'), 'follow_up_on');
        $this->assertSame('new', $lead->fresh()->sales_status);
        $this->assertNull($lead->fresh()->follow_up_on);
        $this->assertSame(1, $lead->activities()->count());
    }

    public function test_every_update_is_scoped_to_the_current_partners_deliveries(): void
    {
        $owner = $this->partner();
        $intruder = $this->partner();
        $lead = $this->crm->createManual($owner->user, $this->contact());
        foreach ([
            fn () => $this->crm->updateStatus($intruder->user, $lead->id, 'won'),
            fn () => $this->crm->updateFollowUp($intruder->user, $lead->id, '2026-12-05'),
            fn () => $this->crm->addNote($intruder->user, $lead->id, 'Other partner note'),
            fn () => $this->crm->updateManual($intruder->user, $lead->id, $this->contact()),
        ] as $call) {
            try {
                $call();
                $this->fail('Cross-account CRM write should be rejected.');
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(PartnerLead::class, $exception->getModel());
            }
        }
        $this->assertSame('new', $lead->fresh()->sales_status);
        $this->assertNull($lead->fresh()->follow_up_on);
        $this->assertSame(1, $lead->activities()->count());
    }

    public function test_stale_users_role_revocation_and_email_blocks_are_rechecked_for_every_action(): void
    {
        foreach (['role', 'revoked', 'blocked'] as $block) {
            $partner = $this->partner();
            $user = $partner->user;
            $lead = $this->crm->createManual($user, $this->contact());
            if ($block === 'role') {
                $user->fresh()->forceFill(['role' => 'family'])->save();
            } elseif ($block === 'revoked') {
                $user->fresh()->forceFill(['access_revoked_at' => now()])->save();
            } else {
                DB::table('staff_access_blocks')->insert([
                    'kind' => 'email', 'value' => strtolower($user->email), 'reason' => 'CRM access test',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach ([
                fn () => $this->crm->createManual($user, $this->contact()),
                fn () => $this->crm->updateStatus($user, $lead->id, 'won'),
                fn () => $this->crm->updateFollowUp($user, $lead->id, '2026-12-05'),
                fn () => $this->crm->addNote($user, $lead->id, 'Should not save'),
                fn () => $this->crm->updateManual($user, $lead->id, $this->contact()),
            ] as $call) {
                $this->assertForbidden($call);
            }
            $this->assertSame(1, $lead->activities()->count());
        }
    }

    public function test_manually_added_contacts_are_editable_without_changing_sales_or_ownership_fields(): void
    {
        $partner = $this->partner();
        $other = $this->partner();
        $lead = $this->crm->createManual($partner->user, $this->contact());
        $updated = $this->crm->updateManual($partner->user, $lead->id, $this->contact([
            'contact_name' => 'Updated person', 'category' => 'other', 'service_context' => 'Bring a ramp estimate.',
            'partner_profile_id' => $other->id, 'source_lead_id' => 9999, 'origin' => 'lolo',
            'sales_status' => 'won', 'follow_up_on' => '2026-12-06', 'sharing_confirmed_at' => now(),
        ]));
        $this->assertSame('Updated person', $updated->contact_name);
        $this->assertSame('Other service', $updated->categoryLabel());
        $this->assertSame('Bring a ramp estimate.', $updated->service_context);
        $this->assertSame($partner->id, $updated->partner_profile_id);
        $this->assertSame('manual', $updated->origin);
        $this->assertSame('new', $updated->sales_status);
        $this->assertNull($updated->follow_up_on);
        $this->assertNull($updated->source_lead_id);
        $this->assertNull($updated->sharing_confirmed_at);
    }

    public function test_sales_changes_leave_purchased_snapshots_credits_and_exclusivity_intact(): void
    {
        $partner = $this->partner();
        $credit = $this->credit($partner);
        $admin = User::factory()->create(['role' => 'admin']);
        $source = Lead::create([
            'lead_type' => Lead::TYPE_FAMILY, 'name' => 'Purchased person', 'email' => 'purchased@example.test',
            'phone' => '9195550123', 'source' => 'crm_test', 'source_detail' => 'CRM test',
            'data' => ['care_preferences' => ['additional_services' => ['Meal delivery', 'Home safety improvements']]],
            'submitted_at' => now(),
        ]);
        $delivery = app(PartnerLeadService::class)->assign($partner, $source, 'meal_delivery', $admin, true, true);
        $second = app(PartnerLeadService::class)->assign($partner, $source, 'home_safety', $admin, true, true);
        $claims = DB::table('partner_lead_claims')->orderBy('id')->get()->toJson();
        $this->assertSame('lolo', $delivery->origin);
        $this->assertSame('new', $delivery->sales_status);
        $this->assertSame('LoLo lead', $delivery->originLabel());
        $this->assertNull($delivery->follow_up_on);
        $this->assertSame(2, $partner->leads()->delivered()->count());
        $this->assertForbidden(fn () => $this->crm->updateManual($partner->user, $delivery->id, $this->contact()));
        $this->crm->updateStatus($partner->user, $delivery->id, 'won');
        $this->crm->updateStatus($partner->user, $delivery->id, 'lost');
        $this->crm->updateFollowUp($partner->user, $delivery->id, '2026-12-05');
        $this->crm->addNote($partner->user, $delivery->id, 'Private partner sales note.');
        $this->assertSame('Purchased person', $delivery->fresh()->contact_name);
        $this->assertSame('new', $second->fresh()->sales_status);
        $this->assertSame(2, $credit->fresh()->used_quantity);
        $this->assertSame($claims, DB::table('partner_lead_claims')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('lead_activities', 0);
        $this->assertStringNotContainsString('Private partner sales note.', $source->fresh()->toJson());
    }

    public function test_due_scope_covers_today_and_overdue_open_leads_only(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(12, 0));
        $partner = $this->partner();
        foreach ([['2026-12-02', 'new'], ['2026-12-03', 'contacted'], ['2026-12-04', 'new'], ['2026-12-01', 'won'], ['2026-12-03', 'lost'], [null, 'new']] as [$date, $status]) {
            $lead = $this->crm->createManual($partner->user, $this->contact(['follow_up_on' => $date]));
            $this->crm->updateStatus($partner->user, $lead->id, $status);
        }
        $this->assertSame(2, $partner->leads()->due()->count());
        $this->assertSame(4, $partner->leads()->active()->count());
        $won = $partner->leads()->where('sales_status', 'won')->sole();
        $this->assertSame('2026-12-01', $won->follow_up_on->toDateString());
        $this->crm->updateStatus($partner->user, $won->id, 'in_progress');
        $this->assertSame(3, $partner->leads()->due()->count());
    }

    public function test_migration_refuses_to_remove_partner_owned_crm_data(): void
    {
        $partner = $this->partner();
        $lead = $this->crm->createManual($partner->user, $this->contact());
        $migration = require database_path('migrations/2026_12_03_000100_add_partner_lead_crm.php');
        try {
            $migration->down();
            $this->fail('CRM rollback must preserve partner data.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('contains user data', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('partner_lead_activities'));
        $this->assertTrue(Schema::hasColumn('partner_leads', 'origin'));
        $this->assertDatabaseHas('partner_leads', ['id' => $lead->id, 'origin' => 'manual']);
        $this->assertDatabaseCount('partner_lead_activities', 1);
    }

    public function test_migration_preserves_existing_deliveries_and_the_source_category_unique_index(): void
    {
        // Exercise the real migration boundary: SQLite PRAGMA changes require no outer transaction.
        DB::rollBack();
        $partner = $this->partner();
        $delivery = PartnerLead::create([
            'partner_profile_id' => $partner->id, 'source_lead_id' => 501,
            'category' => 'meal_delivery', 'contact_name' => 'Existing delivered lead',
            'contact_email' => 'existing@example.test', 'service_context' => 'Requested meals.',
            'assigned_at' => now(), 'sharing_confirmed_at' => now(), 'geography_confirmed_at' => now(),
        ]);
        DB::table('partner_lead_claims')->insert([
            'partner_lead_id' => $delivery->id, 'identity_type' => 'email',
            'identity_hash' => hash('sha256', 'existing@example.test'), 'category' => 'meal_delivery',
            'created_at' => now(),
        ]);
        $claims = DB::table('partner_lead_claims')->get()->toJson();
        $migration = require database_path('migrations/2026_12_03_000100_add_partner_lead_crm.php');
        $this->assertFalse($migration->withinTransaction);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('partner_leads', 'origin'));
        $migration->up();
        $delivery->refresh();
        $this->assertSame('lolo', $delivery->origin);
        $this->assertSame('new', $delivery->sales_status);
        $this->assertNull($delivery->follow_up_on);
        $this->assertSame($partner->id, $delivery->partner_profile_id);
        $this->assertSame('Existing delivered lead', $delivery->contact_name);
        $this->assertNotNull($delivery->sharing_confirmed_at);
        $this->assertNotNull($delivery->geography_confirmed_at);
        $this->assertSame($claims, DB::table('partner_lead_claims')->get()->toJson());
        $indexes = collect(Schema::getIndexes('partner_leads'));
        $this->assertTrue($indexes->contains(fn (array $index): bool => $index['unique']
            && $index['columns'] === ['source_lead_id', 'category']));
        $duplicate = $delivery->getAttributes();
        unset($duplicate['id']);
        try {
            DB::table('partner_leads')->insert($duplicate);
            $this->fail('Original source and service must remain unique after migration.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertStringContainsString('source_lead_id', $exception->getMessage());
        }
    }

    private function partner(array $overrides = []): PartnerProfile
    {
        $user = User::factory()->create(['role' => 'partner']);

        return PartnerProfile::create(array_replace([
            'user_id' => $user->id, 'business_name' => 'CRM Example '.$user->id,
            'contact_name' => $user->name, 'contact_email' => $user->email, 'contact_phone' => '9195550100',
            'categories' => ['meal_delivery', 'home_safety'], 'coverage_states' => ['NC'],
            'coverage_type' => 'entire_states', 'status' => 'approved',
            'submitted_at' => now(), 'terms_accepted_at' => now(),
        ], $overrides));
    }

    private function credit(PartnerProfile $partner): PartnerLeadCredit
    {
        $order = PartnerSubscription::create([
            'public_id' => (string) Str::uuid(), 'partner_profile_id' => $partner->id,
            'plan' => 'one_time', 'stripe_customer_id' => 'cus_crm_'.$partner->id,
            'quantity' => 25, 'unit_price_cents' => 4000, 'currency' => 'usd', 'status' => 'paid',
        ]);

        return PartnerLeadCredit::create([
            'partner_profile_id' => $partner->id, 'partner_subscription_id' => $order->id,
            'stripe_invoice_id' => 'in_crm_'.$partner->id, 'quantity' => 25, 'used_quantity' => 0,
            'amount_cents' => 100000, 'currency' => 'usd', 'paid_at' => now(),
            'period_start' => now(), 'period_end' => now()->addMonth(),
        ]);
    }

    private function contact(array $overrides = []): array
    {
        return array_replace([
            'contact_name' => ' Alex Sample ', 'contact_email' => ' ALEX@EXAMPLE.TEST ',
            'contact_phone' => '(919) 555-0101', 'category' => 'meal_delivery',
            'location' => 'Raleigh, NC', 'zip' => '27601', 'service_context' => 'Needs weekday lunches.',
        ], $overrides);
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
            $this->fail('Expected forbidden CRM write.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
