<?php

namespace Tests\Feature\Deployment;

use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareRequest;
use App\Models\User;
use App\Support\MarketplacePricing;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PDO;
use Tests\TestCase;

class CaregiverPayMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrade_preserves_existing_booking_and_payment_terms_without_enabling_overrides(): void
    {
        $family = User::factory()->create(['role' => 'family']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $request = CareRequest::create(['family_user_id' => $family->id, 'title' => 'Existing care', 'status' => 'filled',
            'request_type' => 'one_time', 'requested_start_at' => now()->addDay(), 'requested_end_at' => now()->addDay()->addHours(4),
            'address_line1' => '123 Test Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 27]);
        $booking = CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'scheduled',
            'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at, 'expected_minutes' => 240]);
        $payment = CareBookingPayment::create(['care_booking_id' => $booking->id, 'family_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id, 'currency' => 'usd', 'status' => 'authorized',
            'amount_authorized_cents' => 12400, 'stripe_payment_intent_id' => 'pi_existing_fixture',
            ...app(\App\Services\Payments\BookingPaymentV2Service::class)->paymentSnapshotAttributes($booking)]);
        $quote = app(MarketplacePricing::class)->quoteForCurrentBooking($booking, 240);
        $bookingFields = ['family_care_rate_cents', 'family_processing_fee_rate_cents', 'caregiver_gross_rate_cents', 'caregiver_fee_policy', 'financial_reference'];
        $paymentFields = ['amount_authorized_cents', 'stripe_payment_intent_id', 'status', 'caregiver_gross_rate_cents', 'family_care_rate_cents'];
        $beforeBooking = $booking->only($bookingFields);
        $beforePayment = $payment->only($paymentFields);

        $migration = require database_path('migrations/2026_12_01_000001_add_shift_caregiver_pay.php');
        // Recreate the prior schema around real existing records in this isolated database.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('care_bookings', 'caregiver_pay_override_cents'));
        $migration->up();

        $this->assertSame($beforeBooking, $booking->fresh()->only($bookingFields));
        $this->assertSame($beforePayment, $payment->fresh()->only($paymentFields));
        $this->assertNull($booking->fresh()->caregiver_pay_override_cents);
        $this->assertNull($request->fresh()->caregiver_pay_override_cents);
        $this->assertNull($application->fresh()->caregiver_accepted_rate_cents);
        $this->assertSame(0, $booking->fresh()->caregiver_pay_revision);
        $this->assertSame(0, DB::table('caregiver_pay_changes')->count());
        $this->assertSame($quote, app(MarketplacePricing::class)->quoteForCurrentBooking($booking->fresh(), 240));
    }

    public function test_mysql_migration_compiles_to_additive_statements_with_valid_identifier_lengths(): void
    {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->andReturn('8.0.36');
        $connection = new MySqlConnection($pdo, 'isolated_fixture', '', [
            'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]);
        $original = Schema::getFacadeRoot();
        try {
            Schema::swap($connection->getSchemaBuilder());
            $migration = require database_path('migrations/2026_12_01_000001_add_shift_caregiver_pay.php');
            $statements = $connection->pretend(fn () => $migration->up());
        } finally {
            Schema::swap($original);
        }
        $this->assertNotEmpty($statements);
        foreach ($statements as $statement) {
            $sql = $statement['query'];
            $this->assertMatchesRegularExpression('/^(alter table .* add |create table )/i', $sql);
            $this->assertDoesNotMatchRegularExpression('/\b(drop|truncate|delete|update)\b(?! set null)/i', $sql);
            preg_match_all('/(?:index|constraint|key) `([^`]+)`/i', $sql, $names);
            foreach ($names[1] as $name) {
                $this->assertLessThanOrEqual(64, strlen($name));
            }
        }
    }
}
