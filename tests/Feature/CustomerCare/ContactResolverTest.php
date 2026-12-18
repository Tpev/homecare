<?php

namespace Tests\Feature\CustomerCare;

use App\Models\CaregiverProfile;
use App\Models\Lead;
use App\Models\User;
use App\Services\ContactCenter\ContactResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ContactResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_success_sees_all_candidates_for_a_shared_number_without_crm_links(): void
    {
        $actor = User::factory()->create(['role' => 'customer_success']);
        $client = User::factory()->create(['role' => 'family', 'name' => 'Sam Reed', 'phone' => '(919) 555-0101']);
        $caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Pat Reed', 'phone' => '1 919.555.0101']);
        $lead = Lead::create(['lead_type' => Lead::TYPE_FAMILY, 'name' => 'Al Reed', 'phone' => '+1 (919) 555-0101']);
        User::factory()->create(['role' => 'admin', 'phone' => '9195550101']);
        User::factory()->create(['role' => 'family', 'phone' => '9195550101', 'access_revoked_at' => now()]);

        $contacts = app(ContactResolver::class)->resolve(['919-555-0101', '+19195550101', '9195550102', 'invalid'], $actor);

        $this->assertSame([
            '+19195550101' => [
                ['type' => 'client', 'id' => $client->id, 'name' => 'Sam Reed', 'url' => route('customer-care.customer', $client->id)],
                ['type' => 'caregiver', 'id' => $caregiver->id, 'name' => 'Pat Reed',
                    'url' => route('customer-care.contact-center.card', ['type' => 'caregiver', 'id' => $caregiver->id])],
                ['type' => 'lead', 'id' => $lead->id, 'name' => 'Al Reed',
                    'url' => route('customer-care.contact-center.card', ['type' => 'lead', 'id' => $lead->id])],
            ],
            '+19195550102' => [],
        ], $contacts);
    }

    public function test_admin_gets_usable_crm_links_and_otherwise_gets_the_contact_card_in_two_queries(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver', 'phone' => '9195550101']);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'screening_initial_approved_at' => now()]);
        $other = User::factory()->create(['role' => 'caregiver', 'phone' => '9195550102']);
        $referral = Lead::create(['lead_type' => Lead::TYPE_REFERRAL, 'company' => 'Local Agency', 'phone' => '9195550103']);
        $assessment = Lead::create(['lead_type' => Lead::TYPE_ASSESSMENT, 'phone' => '9195550104']);
        $family = Lead::create(['lead_type' => Lead::TYPE_FAMILY, 'phone' => '9195550105']);

        $this->expectsDatabaseQueryCount(2);
        $contacts = app(ContactResolver::class)->resolve([
            $caregiver->phone, $other->phone, $referral->phone, $assessment->phone, $family->phone,
        ], $actor);

        $this->assertSame(route('admin.crm.index', ['pipeline' => 'caregivers', 'caregiver' => $caregiver->id]), $contacts['+19195550101'][0]['url']);
        $this->assertSame(route('customer-care.contact-center.card', ['type' => 'caregiver', 'id' => $other->id]), $contacts['+19195550102'][0]['url']);
        $this->assertSame(route('admin.crm.index', ['pipeline' => 'referral', 'lead' => $referral->id]), $contacts['+19195550103'][0]['url']);
        $this->assertSame('Local Agency', $contacts['+19195550103'][0]['name']);
        $this->assertSame(route('customer-care.contact-center.card', ['type' => 'lead', 'id' => $assessment->id]), $contacts['+19195550104'][0]['url']);
        $this->assertSame(route('admin.crm.index', ['pipeline' => 'family', 'lead' => $family->id]), $contacts['+19195550105'][0]['url']);
    }

    public function test_legacy_contacts_with_only_formatted_phone_numbers_are_resolved_without_rewriting_them(): void
    {
        $actor = User::factory()->create(['role' => 'customer_success']);
        $family = User::factory()->create(['role' => 'family']);
        DB::table('users')->where('id', $family->id)->update(['phone' => '(919) 555-0101', 'sms_phone' => null]);
        $id = DB::table('leads')->insertGetId(['lead_type' => 'family', 'name' => 'Legacy lead', 'phone' => '+1 919 555.0102']);

        $contacts = app(ContactResolver::class)->resolve(['+19195550101', '1 (919) 555-0102'], $actor);

        $this->assertSame($family->id, $contacts['+19195550101'][0]['id']);
        $this->assertSame($id, $contacts['+19195550102'][0]['id']);
        $this->assertNull($family->fresh()->sms_phone);
        $this->assertDatabaseHas('leads', ['id' => $id, 'sms_phone' => null]);
    }

    public function test_name_search_is_literal_and_deduplicates_numbers_across_visible_accounts_and_leads(): void
    {
        $actor = User::factory()->create(['role' => 'customer_success']);
        User::factory()->create(['role' => 'family', 'name' => 'Sam Reed', 'phone' => '919-555-0101']);
        User::factory()->create(['role' => 'caregiver', 'name' => 'Ava Reed', 'phone' => '19195550102']);
        Lead::create(['lead_type' => 'family', 'name' => 'Reed', 'phone' => '+1 (919) 555-0101']);
        Lead::create(['lead_type' => 'referral', 'company' => 'Reed 100% Home', 'phone' => '(919) 555-0103']);
        User::factory()->create(['role' => 'family', 'name' => 'Reed', 'phone' => '9195550104', 'access_revoked_at' => now()]);
        User::factory()->create(['role' => 'sales', 'name' => 'Reed', 'phone' => '9195550105']);

        $resolver = app(ContactResolver::class);
        $this->assertEqualsCanonicalizing(['+19195550101', '+19195550102', '+19195550103'], $resolver->search(' rEeD ', $actor));
        $this->assertSame(['+19195550103'], $resolver->search('%', $actor));
        $this->assertSame([], $resolver->search('_', $actor));
        $this->assertSame([], $resolver->search(' ', $actor));
    }

    public function test_crm_access_does_not_grant_contact_center_lookup(): void
    {
        $this->expectException(HttpException::class);
        app(ContactResolver::class)->resolve(['+19195550101'], User::factory()->create(['role' => 'sdr']));
    }

    public function test_revoked_staff_cannot_search_for_contact_names(): void
    {
        $actor = User::factory()->create(['role' => 'customer_success', 'access_revoked_at' => now()]);
        $this->expectException(HttpException::class);
        app(ContactResolver::class)->search('Reed', $actor);
    }
}
