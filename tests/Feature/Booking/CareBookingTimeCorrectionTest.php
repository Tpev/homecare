<?php

namespace Tests\Feature\Booking;

use App\Livewire\Admin\SupportTicketShow;
use App\Livewire\Caregiver\ApplyToCareRequest;
use App\Livewire\Caregiver\ShiftsIndex;
use App\Livewire\Family\ManageCareRequest;
use App\Livewire\Family\RegularCareShow;
use App\Livewire\Family\RequestsIndex;
use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareBookingTimeCorrection;
use App\Models\CaregiverProfile;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Booking\CareBookingTimeCorrectionService;
use App\Services\FamilyAccounts\FamilyAccountContext;
use App\Services\Payments\BookingPaymentService;
use App\Services\Payments\StripeClient;
use App\Support\FamilyActionInboxBuilder;
use App\Support\MarketplaceEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CareBookingTimeCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('marketplace.time_corrections.enabled', true);
        config()->set('services.stripe.bypass', true);
        Notification::fake();
    }

    public function test_caregiver_submission_is_immutable_and_does_not_change_visit_or_payment(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $booking->forceFill([
            'check_in_lat' => 35.994,
            'check_in_lng' => -78.898,
            'check_in_accuracy_meters' => 12,
            'check_in_source' => 'browser',
        ])->save();
        $before = $booking->fresh()->only(['status', 'started_at', 'completed_at', 'worked_minutes', 'family_confirmed_at']);

        $correction = $this->submit($booking, $caregiver);

        $this->assertSame(CareBookingTimeCorrection::STATUS_PENDING_FAMILY, $correction->status);
        $this->assertSame($before, $booking->fresh()->only(array_keys($before)));
        $this->assertDatabaseMissing('care_booking_payments', ['care_booking_id' => $booking->id]);
        $this->assertSame(35.994, (float) data_get($correction->original_snapshot, 'booking.check_in_lat'));
        $this->assertSame('browser', data_get($correction->original_snapshot, 'booking.check_in_source'));

        $this->expectException(\LogicException::class);
        $correction->forceFill(['explanation' => 'Changed after submission'])->save();
    }

    public function test_pending_time_review_stays_visible_on_care_after_dashboard_redirect_without_a_notification(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $caregiver->forceFill(['name' => 'Tammy Antonelli'])->save();
        $booking->forceFill(['status' => CareBooking::STATUS_COMPLETED, 'completed_at' => $booking->scheduled_end_at])->save();
        $correction = $this->submit($booking, $caregiver->fresh());

        $family->notifications()->delete();
        $actions = app(FamilyActionInboxBuilder::class)->buildForAccount(
            app(FamilyAccountContext::class)->account($family)
        );
        $this->assertSame(['time_correction'], $actions->pluck('type')->all());
        $this->assertSame("Review Tammy Antonelli's reported visit hours", $actions->first()['title']);

        $this->actingAs($family)
            ->get('/dashboard')
            ->assertRedirect(route('family.requests.index'));

        Livewire::actingAs($family)
            ->test(RequestsIndex::class)
            ->assertViewHas('attentionCount', 1)
            ->assertSee("Review Tammy Antonelli's reported visit hours")
            ->assertSee('Estimated '.$correction->familyAmountLabel())
            ->assertSee('Review hours')
            ->assertSee('#time-correction-review-'.$correction->id, false)
            ->assertDontSee('Nothing urgent right now');

        app(CareBookingTimeCorrectionService::class)->requestChanges(
            $correction,
            $family,
            'Please correct the reported end time.'
        );
        $this->assertTrue(app(FamilyActionInboxBuilder::class)
            ->buildForAccount(app(FamilyAccountContext::class)->account($family))
            ->isEmpty());
    }

    public function test_disabled_flag_preserves_existing_support_path_and_rejects_new_workflow(): void
    {
        [$family, $caregiver, $booking, $request] = $this->scenario();
        config()->set('marketplace.time_corrections.enabled', false);

        Livewire::actingAs($caregiver)
            ->test(ApplyToCareRequest::class, ['careRequest' => $request->id])
            ->assertDontSee('Fix visit time');

        $this->expectException(ValidationException::class);
        $this->submit($booking, $caregiver);
    }

    public function test_only_assigned_caregiver_and_owning_family_can_act(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $otherCaregiver = User::factory()->create(['role' => 'caregiver']);

        try {
            $this->submit($booking, $otherCaregiver);
            $this->fail('Expected caregiver authorization failure.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('care_booking_time_corrections', 0);
        }

        $correction = $this->submit($booking, $caregiver);
        $otherFamily = User::factory()->create(['role' => 'family']);

        $this->expectException(AuthorizationException::class);
        app(CareBookingTimeCorrectionService::class)->approve($correction, $otherFamily);
    }

    public function test_forgotten_start_end_and_whole_visit_reasons_work_across_eligible_visit_states(): void
    {
        $cases = [
            [CareBookingTimeCorrection::REASON_FORGOT_START, CareBooking::STATUS_IN_PROGRESS],
            [CareBookingTimeCorrection::REASON_FORGOT_END, CareBooking::STATUS_PAUSED],
            [CareBookingTimeCorrection::REASON_FORGOT_BOTH, CareBooking::STATUS_COMPLETED],
        ];

        foreach ($cases as [$reason, $status]) {
            [$family, $caregiver, $booking] = $this->scenario();
            $booking->forceFill([
                'status' => $status,
                'started_at' => $status === CareBooking::STATUS_COMPLETED ? $booking->scheduled_start_at : null,
                'completed_at' => $status === CareBooking::STATUS_COMPLETED ? $booking->scheduled_end_at : null,
                'worked_minutes' => $status === CareBooking::STATUS_COMPLETED ? 180 : null,
            ])->save();
            $input = $this->input($booking);
            $input['reason_code'] = $reason;

            $correction = app(CareBookingTimeCorrectionService::class)->submit(
                $booking->fresh(),
                $caregiver,
                $input,
                (string) Str::uuid(),
            );

            $this->assertSame(CareBookingTimeCorrection::STATUS_PENDING_FAMILY, $correction->status);
            $this->assertSame($reason, $correction->reason_code);
            $this->assertSame($status, data_get($correction->original_snapshot, 'booking.status'));
            $this->assertNull($booking->fresh()->family_confirmed_at);
        }
    }

    public function test_family_can_request_changes_and_caregiver_revision_supersedes_original(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $service = app(CareBookingTimeCorrectionService::class);
        $first = $this->submit($booking, $caregiver);

        $service->requestChanges($first, $family, 'Please use the actual 9:15 arrival time.');
        $notice = $caregiver->notificationDeliveries()->where('event_key', MarketplaceEvent::TIME_CORRECTION_CHANGES_REQUESTED)
            ->where('channel', 'email')->sole();
        $details = collect($notice->payload['email_details'])->pluck('value', 'label');
        $this->assertSame('$27.00/hour', $details['Caregiver gross rate']);
        $this->assertFalse($details->has('Estimated charge'));
        $revisedInput = $this->input($booking);
        $revisedInput['started_at'] = $booking->scheduled_start_at->copy()->addMinutes(15)->format('Y-m-d\TH:i');
        $revisedInput['explanation'] = 'I checked my notes and arrived at 9:15 AM.';
        $second = $service->submit($booking, $caregiver, $revisedInput, (string) Str::uuid(), $first->id);

        $this->assertSame(2, $second->version);
        $this->assertSame($first->id, $second->supersedes_id);
        $this->assertSame(CareBookingTimeCorrection::STATUS_SUPERSEDED, $first->fresh()->status);
        $this->assertSame(CareBookingTimeCorrection::STATUS_PENDING_FAMILY, $second->status);
        $this->assertSame('Please use the actual 9:15 arrival time.', $first->fresh()->family_response_note);
    }

    public function test_submission_is_idempotent_and_only_one_active_chain_is_allowed(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $service = app(CareBookingTimeCorrectionService::class);
        $clientId = (string) Str::uuid();
        $first = $service->submit($booking, $caregiver, $this->input($booking), $clientId);
        $same = $service->submit($booking, $caregiver, $this->input($booking), $clientId);

        $this->assertSame($first->id, $same->id);
        $this->assertDatabaseCount('care_booking_time_corrections', 1);

        try {
            $service->submit($booking, $caregiver, $this->input($booking), (string) Str::uuid());
            $this->fail('Expected a second active chain to be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('care_booking_time_corrections', 1);
        }
    }

    public function test_family_approval_applies_time_preserves_gps_and_captures_once(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        app(BookingPaymentService::class)->authorizeForBooking($booking);
        $booking->forceFill([
            'check_in_lat' => 35.994,
            'check_in_lng' => -78.898,
            'check_out_lat' => 35.995,
            'check_out_lng' => -78.897,
        ])->save();
        $correction = $this->submit($booking, $caregiver);

        $applied = app(CareBookingTimeCorrectionService::class)->approve($correction, $family);

        $this->assertSame(CareBookingTimeCorrection::STATUS_APPLIED, $applied->status);
        $booking->refresh();
        $this->assertSame(CareBooking::STATUS_COMPLETED, $booking->status);
        $this->assertSame(180, $booking->worked_minutes);
        $this->assertSame('family_approved_manual', $booking->check_in_source);
        $this->assertSame('family_approved_manual', $booking->check_out_source);
        $this->assertSame(35.994, (float) $booking->check_in_lat);
        $this->assertSame(-78.897, (float) $booking->check_out_lng);
        $this->assertNotNull($booking->family_confirmed_at);
        $this->assertContains($booking->payment->status, [
            CareBookingPayment::STATUS_CAPTURED,
            CareBookingPayment::STATUS_TRANSFERRED,
            CareBookingPayment::STATUS_TRANSFER_FAILED,
        ]);
        $this->assertDatabaseHas('care_booking_corrections', [
            'time_correction_request_id' => $correction->id,
            'source' => 'family_approved_time',
            'requester_user_id' => $caregiver->id,
            'approved_by_user_id' => $family->id,
            'status' => 'succeeded',
        ]);

        try {
            app(CareBookingTimeCorrectionService::class)->approve($correction->fresh(), $family);
            $this->fail('Expected repeat approval to be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('care_booking_corrections', 1);
        }
    }

    public function test_payment_action_keeps_approval_without_caregiver_resubmission(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        config()->set('services.stripe.bypass', false);
        config()->set('services.stripe.secret', '');
        $correction = $this->submit($booking, $caregiver);

        $result = app(CareBookingTimeCorrectionService::class)->approve($correction, $family);

        $this->assertSame(CareBookingTimeCorrection::STATUS_PAYMENT_ACTION_REQUIRED, $result->status);
        $this->assertNotNull($result->approved_at);
        $this->assertSame($family->id, $result->approved_by_user_id);
        $this->assertDatabaseCount('care_booking_time_corrections', 1);
        $this->assertSame(CareBooking::STATUS_COMPLETED, $booking->fresh()->status);
    }

    public function test_new_shift_correction_uses_v2_exact_total_once_and_shows_one_payment_action(): void
    {
        config()->set('services.stripe.bypass', false);
        config()->set('marketplace.family_pricing_overrides', [
            'donrjohn22@yahoo.com' => [
                'hourly_rate' => 15.75,
                'platform_fee_percent' => 0,
            ],
        ]);
        [$family, $caregiver, $booking, $request] = $this->scenario();
        $family->forceFill(['email' => 'donrjohn22@yahoo.com'])->save();
        $booking->forceFill([
            'scheduled_start_at' => now()->subDay()->setTime(10, 0),
            'scheduled_end_at' => now()->subDay()->setTime(12, 0),
            'expected_minutes' => 120,
        ])->save();

        $stripe = new class extends StripeClient
        {
            /** @var list<array{amount:int,idempotency_key:string|null}> */
            public array $authorizations = [];

            /** @var list<array{payment_intent_id:string,amount:int}> */
            public array $captures = [];

            public function ensureFamilyCustomer(User $family): string
            {
                return 'cus_don_exact';
            }

            public function defaultPaymentMethodForCustomer(string $customerId): ?array
            {
                return ['id' => 'pm_don_amex'];
            }

            public function createManualAuthorizationIntent(
                CareBooking $booking,
                string $customerId,
                string $paymentMethodId,
                int $amountCents,
                string $currency,
                ?string $idempotencyKey = null,
            ): array {
                $this->authorizations[] = [
                    'amount' => $amountCents,
                    'idempotency_key' => $idempotencyKey,
                ];

                return [
                    'payment_intent_id' => 'pi_don_exact',
                    'client_secret' => 'pi_don_exact_secret',
                    'status' => 'requires_action',
                    'amount' => $amountCents,
                    'authorization_expires_at' => null,
                ];
            }

            public function currency(): string
            {
                return 'usd';
            }

            public function retrievePaymentIntent(string $paymentIntentId): array
            {
                return [
                    'id' => $paymentIntentId,
                    'client_secret' => $paymentIntentId.'_secret',
                    'status' => 'requires_capture',
                    'amount' => 9765,
                    'amount_received' => 0,
                    'authorization_expires_at' => now()->addDays(6),
                ];
            }

            public function capturePaymentIntent(
                string $paymentIntentId,
                int $amountToCaptureCents,
                ?string $idempotencyKey = null,
            ): array {
                $this->captures[] = [
                    'payment_intent_id' => $paymentIntentId,
                    'amount' => $amountToCaptureCents,
                ];

                return [
                    'id' => $paymentIntentId,
                    'status' => 'succeeded',
                    'amount_received' => $amountToCaptureCents,
                    'latest_charge_id' => 'ch_v2_exact',
                    'balance_transaction_id' => 'txn_v2_exact',
                    'processing_fee_cents' => 0,
                    'fee_finalized' => true,
                ];
            }

            public function createTransferForCharge(
                string $destinationAccountId,
                string $sourceChargeId,
                string $transferGroup,
                int $amountCents,
                string $currency,
                array $metadata = [],
                ?string $idempotencyKey = null,
            ): array {
                return [
                    'id' => 'tr_don_exact',
                    'status' => 'paid',
                    'amount' => $amountCents,
                    'source_transaction' => $sourceChargeId,
                    'transfer_group' => $transferGroup,
                ];
            }
        };
        app()->instance(StripeClient::class, $stripe);

        $input = $this->input($booking->fresh());
        $input['started_at'] = $booking->scheduled_start_at->copy()->addHour()->format('Y-m-d\TH:i');
        $input['completed_at'] = $booking->scheduled_start_at->copy()->addHours(4)->addMinutes(9)->format('Y-m-d\TH:i');
        $input['explanation'] = 'The completed visit ran from 11:00 AM until 2:09 PM.';
        $correction = app(CareBookingTimeCorrectionService::class)->submit(
            $booking->fresh(),
            $caregiver,
            $input,
            (string) Str::uuid(),
        );

        $this->assertSame(9765, (int) data_get($correction->financial_preview, 'target_charge_cents'));
        $result = app(CareBookingTimeCorrectionService::class)->approve($correction, $family);
        $this->assertSame(CareBookingTimeCorrection::STATUS_PAYMENT_ACTION_REQUIRED, $result->status);

        app(CareBookingTimeCorrectionService::class)->resumeApproved($result->fresh(), $family);
        app(CareBookingTimeCorrectionService::class)->resumeApproved($result->fresh(), $family);

        $this->assertCount(1, $stripe->authorizations);
        $this->assertSame(9765, $stripe->authorizations[0]['amount']);
        $this->assertStringStartsWith('booking-auth-', (string) $stripe->authorizations[0]['idempotency_key']);
        $this->assertDatabaseHas('care_booking_payments', [
            'care_booking_id' => $booking->id,
            'stripe_payment_intent_id' => 'pi_don_exact',
            'status' => CareBookingPayment::STATUS_AUTHORIZATION_REQUIRED,
        ]);
        $this->assertDatabaseHas('care_booking_payment_attempts', [
            'care_booking_id' => $booking->id,
            'care_booking_time_correction_id' => $correction->id,
            'purpose' => 'time_correction',
            'amount_cents' => 9765,
            'is_active' => true,
        ]);
        $payment = $booking->fresh()->payment;
        $this->assertSame(30.0, (float) data_get($payment?->metadata, 'hourly_rate'));
        $this->assertSame(1.0, (float) data_get($payment?->metadata, 'family_processing_fee_rate'));
        $this->assertSame(0.0, (float) data_get($payment?->metadata, 'platform_fee_percent'));

        $actions = app(FamilyActionInboxBuilder::class)->buildForAccount(
            app(FamilyAccountContext::class)->account($family)
        );
        $this->assertSame(['time_correction'], $actions->pluck('type')->all());

        $component = Livewire::actingAs($family)
            ->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->assertSee('Finish payment for the approved hours.')
            ->assertSee('Confirm $97.65 payment');
        $this->assertGreaterThanOrEqual(1, substr_count($component->html(), 'Confirm $97.65 payment'));
        $this->assertSame(2, substr_count($component->html(), 'wire:click="startPaymentAuthorization"'));
        $this->assertSame(0, substr_count($component->html(), 'wire:click="continueTimeCorrectionPayment'));
        $component->assertDontSee('PAYMENT AUTHORIZATION_REQUIRED');

        $component->call('finalizeStripeAuthorization', 'pi_don_exact');
        $this->assertSame(CareBookingTimeCorrection::STATUS_APPLIED, $correction->fresh()->status);
        $this->assertSame([[
            'payment_intent_id' => 'pi_don_exact',
            'amount' => 9765,
        ]], $stripe->captures);
        $this->assertDatabaseHas('care_booking_payments', [
            'care_booking_id' => $booking->id,
            'status' => CareBookingPayment::STATUS_TRANSFERRED,
            'amount_authorized_cents' => 9765,
            'amount_captured_cents' => 9765,
            'family_care_amount_cents' => 9450,
            'family_processing_fee_cents' => 315,
            'platform_fee_cents' => 1260,
            'caregiver_gross_amount_cents' => 8505,
            'caregiver_amount_cents' => 8505,
        ]);
        $this->assertDatabaseHas('care_booking_payment_attempts', [
            'stripe_payment_intent_id' => 'pi_don_exact',
            'status' => CareBookingPayment::STATUS_CAPTURED,
            'amount_cents' => 9765,
        ]);
    }

    public function test_expired_authorization_is_safely_reauthorized_after_family_approval(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $payment = app(BookingPaymentService::class)->authorizeForBooking($booking);
        $payment->forceFill(['authorization_expires_at' => now()->subMinute()])->save();
        $correction = $this->submit($booking->fresh(), $caregiver);

        $result = app(CareBookingTimeCorrectionService::class)->approve($correction, $family);

        $this->assertSame(CareBookingTimeCorrection::STATUS_APPLIED, $result->status);
        $this->assertContains($booking->fresh()->payment->status, [
            CareBookingPayment::STATUS_CAPTURED,
            CareBookingPayment::STATUS_TRANSFERRED,
            CareBookingPayment::STATUS_TRANSFER_FAILED,
        ]);
        $this->assertDatabaseHas('care_booking_corrections', [
            'time_correction_request_id' => $correction->id,
            'status' => 'succeeded',
        ]);
    }

    public function test_settled_payment_routes_family_agreement_to_exactly_one_admin_ticket(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        app(BookingPaymentService::class)->authorizeForBooking($booking);
        $booking->forceFill([
            'status' => CareBooking::STATUS_COMPLETED,
            'started_at' => $booking->scheduled_start_at,
            'completed_at' => $booking->scheduled_end_at,
            'worked_minutes' => 180,
            'timesheet_submitted_at' => now()->subHour(),
            'family_confirmed_at' => now()->subHour(),
        ])->save();
        app(BookingPaymentService::class)->captureForBooking($booking->fresh());
        $beforeStartedAt = $booking->fresh()->started_at;
        $input = $this->input($booking);
        $input['started_at'] = $booking->scheduled_start_at->copy()->addMinutes(10)->format('Y-m-d\TH:i');
        $input['explanation'] = 'The family and I found that the recorded start was ten minutes early.';
        $correction = app(CareBookingTimeCorrectionService::class)->submit($booking->fresh(), $caregiver, $input, (string) Str::uuid());

        $result = app(CareBookingTimeCorrectionService::class)->approve($correction, $family);
        $again = app(CareBookingTimeCorrectionService::class)->escalate($result, $family, 'Please review the settled payment.');

        $this->assertContains($result->status, [
            CareBookingTimeCorrection::STATUS_APPROVED_ADMIN_REQUIRED,
            CareBookingTimeCorrection::STATUS_ESCALATED,
        ]);
        $this->assertSame($beforeStartedAt?->toIso8601String(), $booking->fresh()->started_at?->toIso8601String());
        $this->assertSame($result->support_ticket_id, $again->support_ticket_id);
        $this->assertDatabaseCount('support_tickets', 1);
        $this->assertDatabaseHas('support_tickets', [
            'id' => $result->support_ticket_id,
            'category' => 'time_correction',
            'priority' => 'normal',
        ]);
    }

    public function test_invalid_future_excessive_and_overlapping_times_are_rejected(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $service = app(CareBookingTimeCorrectionService::class);

        foreach ([
            ['started_at' => now()->addHour()->format('Y-m-d\TH:i'), 'completed_at' => now()->addHours(2)->format('Y-m-d\TH:i')],
            ['started_at' => $booking->scheduled_start_at->format('Y-m-d\TH:i'), 'completed_at' => $booking->scheduled_start_at->copy()->addHours(20)->format('Y-m-d\TH:i')],
            ['started_at' => $booking->scheduled_end_at->format('Y-m-d\TH:i'), 'completed_at' => $booking->scheduled_start_at->format('Y-m-d\TH:i')],
        ] as $changes) {
            try {
                $service->preview($booking, array_merge($this->input($booking), $changes));
                $this->fail('Expected invalid time validation.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }

        $this->otherVisit($booking, [
            'status' => CareBooking::STATUS_COMPLETED,
            'started_at' => $booking->scheduled_start_at->copy()->addHour(),
            'completed_at' => $booking->scheduled_end_at->copy()->addHour(),
        ]);

        $this->expectException(ValidationException::class);
        $service->preview($booking, $this->input($booking));
    }

    public function test_unworked_scheduled_visit_does_not_block_actual_time_correction_or_get_changed(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 09:00:00', 'America/New_York'));
        [$family, $caregiver, $booking] = $this->scenario();
        $booking->forceFill([
            'status' => CareBooking::STATUS_COMPLETED,
            'scheduled_start_at' => now()->subDay()->setTime(11, 45),
            'scheduled_end_at' => now()->subDay()->setTime(15, 45),
            'started_at' => now()->subDay()->setTime(12, 16, 57),
            'completed_at' => now()->subDay()->setTime(17, 18, 51),
            'worked_minutes' => 301,
            'timesheet_submitted_at' => now()->subDay()->setTime(17, 18, 51),
        ])->save();
        $other = $this->otherVisit($booking, [
            'scheduled_start_at' => now()->subDay()->setTime(14, 0),
            'scheduled_end_at' => now()->subDay()->setTime(16, 0),
        ]);
        $otherBefore = $other->fresh()->getAttributes();
        $input = array_merge($this->input($booking), [
            'started_at' => '2026-09-14T11:46',
            'completed_at' => '2026-09-14T17:18',
        ]);
        $service = app(CareBookingTimeCorrectionService::class);

        $correction = $service->submit($booking, $caregiver, $input, (string) Str::uuid());

        $this->assertSame(CareBookingTimeCorrection::STATUS_PENDING_FAMILY, $correction->status);
        $this->assertSame(332, $correction->proposed_worked_minutes);
        $this->assertSame(301, $booking->fresh()->worked_minutes);
        $this->assertDatabaseMissing('care_booking_payments', ['care_booking_id' => $booking->id]);

        $applied = $service->approve($correction, $family);

        $this->assertSame(CareBookingTimeCorrection::STATUS_APPLIED, $applied->status);
        $this->assertSame(332, $booking->fresh()->worked_minutes);
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertDatabaseMissing('care_booking_payments', ['care_booking_id' => $other->id]);
        $this->assertDatabaseMissing('care_booking_time_corrections', ['care_booking_id' => $other->id]);
    }

    #[DataProvider('overlappingCareActivity')]
    public function test_other_visits_with_care_activity_still_block_corrections(string $status, ?string $field): void
    {
        [, $caregiver, $booking] = $this->scenario();
        $activity = ['status' => $status];
        if ($field) {
            $activity[$field] = in_array($field, ['worked_minutes', 'total_paused_seconds'], true)
                ? 60
                : $booking->scheduled_start_at->copy()->addHour();
        }
        $this->otherVisit($booking, $activity);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('These hours overlap care recorded or reported for another visit.');
        $this->submit($booking, $caregiver);
    }

    public static function overlappingCareActivity(): array
    {
        return [
            'in progress' => [CareBooking::STATUS_IN_PROGRESS, null],
            'paused' => [CareBooking::STATUS_PAUSED, null],
            'completed without timestamps' => [CareBooking::STATUS_COMPLETED, null],
            'reviewed without timestamps' => [CareBooking::STATUS_REVIEWED, null],
            'disputed' => [CareBooking::STATUS_DISPUTED, null],
            'start only' => [CareBooking::STATUS_SCHEDULED, 'started_at'],
            'end only' => [CareBooking::STATUS_SCHEDULED, 'completed_at'],
            'pause timestamp' => [CareBooking::STATUS_SCHEDULED, 'paused_at'],
            'pause duration' => [CareBooking::STATUS_SCHEDULED, 'total_paused_seconds'],
            'submitted timesheet' => [CareBooking::STATUS_SCHEDULED, 'timesheet_submitted_at'],
            'worked minutes' => [CareBooking::STATUS_SCHEDULED, 'worked_minutes'],
        ];
    }

    public function test_active_manual_hours_still_block_until_withdrawn(): void
    {
        [, $caregiver, $booking] = $this->scenario();
        $other = $this->otherVisit($booking);
        $service = app(CareBookingTimeCorrectionService::class);
        $reported = $this->submit($other, $caregiver);

        try {
            $this->submit($booking, $caregiver);
            $this->fail('Expected conflicting reported care hours to block submission.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('timeCorrectionStartedAt', $exception->errors());
            $this->assertDatabaseCount('care_booking_time_corrections', 1);
        }

        $service->withdraw($reported, $caregiver);

        $this->assertSame(CareBookingTimeCorrection::STATUS_PENDING_FAMILY, $this->submit($booking, $caregiver)->status);
    }

    public function test_scheduled_overlap_does_not_override_nonoverlapping_recorded_hours(): void
    {
        [, $caregiver, $booking] = $this->scenario();
        $this->otherVisit($booking, [
            'status' => CareBooking::STATUS_COMPLETED,
            'started_at' => $booking->scheduled_start_at->copy()->subHour(),
            'completed_at' => $booking->scheduled_start_at,
        ]);

        $this->assertSame(CareBookingTimeCorrection::STATUS_PENDING_FAMILY, $this->submit($booking, $caregiver)->status);
    }

    public function test_admin_can_finish_a_family_approved_settled_correction_with_linked_audit(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $admin = User::factory()->create(['role' => 'admin']);
        app(BookingPaymentService::class)->authorizeForBooking($booking);
        $booking->forceFill([
            'status' => CareBooking::STATUS_COMPLETED,
            'started_at' => $booking->scheduled_start_at,
            'completed_at' => $booking->scheduled_end_at,
            'worked_minutes' => 180,
            'timesheet_submitted_at' => now()->subHour(),
            'family_confirmed_at' => now()->subHour(),
        ])->save();
        app(BookingPaymentService::class)->captureForBooking($booking->fresh());
        $input = $this->input($booking);
        $input['completed_at'] = $booking->scheduled_end_at->copy()->subMinutes(15)->format('Y-m-d\TH:i');
        $input['explanation'] = 'We agreed that care ended fifteen minutes before the scheduled end.';
        $correction = app(CareBookingTimeCorrectionService::class)->submit($booking->fresh(), $caregiver, $input, (string) Str::uuid());
        $correction = app(CareBookingTimeCorrectionService::class)->approve($correction, $family);
        $ticket = SupportTicket::query()->findOrFail($correction->support_ticket_id);

        Livewire::actingAs($admin)
            ->test(SupportTicketShow::class, ['ticket' => $ticket])
            ->assertSee('Caregiver + family collaboration')
            ->assertSet('correctionFamilyApproved', true)
            ->set('correctionImpactConfirmed', true)
            ->call('applyVisitCorrection')
            ->assertHasNoErrors();

        $this->assertSame(CareBookingTimeCorrection::STATUS_APPLIED, $correction->fresh()->status);
        $this->assertDatabaseHas('care_booking_corrections', [
            'time_correction_request_id' => $correction->id,
            'source' => 'admin_time_correction',
            'requester_user_id' => $caregiver->id,
            'approved_by_user_id' => $family->id,
            'actor_admin_user_id' => $admin->id,
            'status' => 'succeeded',
        ]);
        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->status);
    }

    public function test_active_correction_blocks_timesheet_auto_approval(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $booking->forceFill([
            'status' => CareBooking::STATUS_COMPLETED,
            'started_at' => now()->subDays(2)->setTime(9, 0),
            'completed_at' => now()->subDays(2)->setTime(12, 0),
            'worked_minutes' => 180,
            'timesheet_submitted_at' => now()->subHours(25),
        ])->save();
        $this->submit($booking->fresh(), $caregiver);

        $this->artisan('homecare:auto-approve-timesheets')->assertSuccessful();

        $this->assertNull($booking->fresh()->family_confirmed_at);
        $this->assertDatabaseCount('care_booking_corrections', 0);
    }

    public function test_overnight_and_dst_times_use_the_booking_timezone_safely(): void
    {
        config()->set('app.timezone', 'America/New_York');
        Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'America/New_York'));
        [$family, $caregiver, $booking] = $this->scenario();
        $booking->forceFill([
            'scheduled_start_at' => Carbon::parse('2026-11-01 00:30:00', 'America/New_York'),
            'scheduled_end_at' => Carbon::parse('2026-11-01 02:30:00', 'America/New_York'),
        ])->save();

        $fallBack = app(CareBookingTimeCorrectionService::class)->preview($booking->fresh(), [
            'started_at' => '2026-11-01T00:30',
            'completed_at' => '2026-11-01T02:30',
            'break_minutes' => 0,
        ]);
        $this->assertSame(180, (int) $fallBack['worked_minutes']);

        $booking->forceFill([
            'scheduled_start_at' => Carbon::parse('2026-11-01 23:00:00', 'America/New_York'),
            'scheduled_end_at' => Carbon::parse('2026-11-02 02:00:00', 'America/New_York'),
        ])->save();
        $overnight = app(CareBookingTimeCorrectionService::class)->preview($booking->fresh(), [
            'started_at' => '2026-11-01T23:00',
            'completed_at' => '2026-11-02T02:00',
            'break_minutes' => 30,
        ]);
        $this->assertSame(150, (int) $overnight['worked_minutes']);

        Carbon::setTestNow(Carbon::parse('2026-03-09 12:00:00', 'America/New_York'));
        $booking->forceFill([
            'scheduled_start_at' => Carbon::parse('2026-03-08 01:00:00', 'America/New_York'),
            'scheduled_end_at' => Carbon::parse('2026-03-08 04:00:00', 'America/New_York'),
        ])->save();
        try {
            app(CareBookingTimeCorrectionService::class)->preview($booking->fresh(), [
                'started_at' => '2026-03-08T02:30',
                'completed_at' => '2026-03-08T04:00',
                'break_minutes' => 0,
            ]);
            $this->fail('Expected nonexistent DST time to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('timeCorrectionStartedAt', $exception->errors());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_regular_care_correction_changes_only_one_occurrence_and_shows_plan_banner(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        [$plan, $future] = $this->attachPlan($family, $caregiver, $booking);
        app(BookingPaymentService::class)->authorizeForBooking($booking);
        $futureBefore = [
            'status' => $future->status,
            'scheduled_start_at' => $future->scheduled_start_at?->toIso8601String(),
            'scheduled_end_at' => $future->scheduled_end_at?->toIso8601String(),
            'plan_schedule_version' => $future->plan_schedule_version,
        ];
        $correction = $this->submit($booking->fresh(), $caregiver);

        Livewire::actingAs($family)
            ->test(RegularCareShow::class, ['carePlan' => $plan->id])
            ->assertSee('visit to follow up')
            ->assertSee('Review corrected hours');

        app(CareBookingTimeCorrectionService::class)->approve($correction, $family);

        $future->refresh();
        $this->assertSame($futureBefore, [
            'status' => $future->status,
            'scheduled_start_at' => $future->scheduled_start_at?->toIso8601String(),
            'scheduled_end_at' => $future->scheduled_end_at?->toIso8601String(),
            'plan_schedule_version' => $future->plan_schedule_version,
        ]);
        $this->assertSame(1, $plan->fresh()->schedule_version);
        $this->assertSame(CarePlan::STATUS_ACTIVE, $plan->fresh()->status);
    }

    public function test_extra_care_plan_visit_changes_only_that_occurrence(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        [$plan, $future] = $this->attachPlan($family, $caregiver, $booking);
        $booking->forceFill([
            'plan_visit_kind' => 'extra',
            'occurrence_key' => 'regular-care:'.$plan->id.':extra:past:09:00',
        ])->save();
        app(BookingPaymentService::class)->authorizeForBooking($booking);
        $futureBefore = $future->only(['status', 'plan_visit_kind', 'plan_schedule_version', 'occurrence_key']);

        $correction = $this->submit($booking->fresh(), $caregiver);
        app(CareBookingTimeCorrectionService::class)->approve($correction, $family);

        $this->assertSame(CareBookingTimeCorrection::STATUS_APPLIED, $correction->fresh()->status);
        $this->assertSame('extra', $booking->fresh()->plan_visit_kind);
        $this->assertSame($futureBefore, $future->fresh()->only(array_keys($futureBefore)));
        $this->assertSame(1, $plan->fresh()->schedule_version);
        $this->assertSame(CarePlan::STATUS_ACTIVE, $plan->fresh()->status);
    }

    public function test_scheduler_reminds_then_escalates_idempotently(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $correction = $this->submit($booking, $caregiver);
        DB::table('care_booking_time_corrections')->where('id', $correction->id)->update(['submitted_at' => now()->subHours(13)]);

        $this->artisan('homecare:process-time-corrections')->assertSuccessful();
        $this->assertNotNull($correction->fresh()->first_reminded_at);

        DB::table('care_booking_time_corrections')->where('id', $correction->id)->update(['submitted_at' => now()->subHours(49)]);
        $this->artisan('homecare:process-time-corrections')->assertSuccessful();
        $this->artisan('homecare:process-time-corrections')->assertSuccessful();

        $this->assertSame(CareBookingTimeCorrection::STATUS_ESCALATED, $correction->fresh()->status);
        $this->assertDatabaseCount('support_tickets', 1);
    }

    public function test_scheduler_escalates_a_stalled_approved_finalization_after_safe_retries(): void
    {
        [$family, $caregiver, $booking] = $this->scenario();
        $correction = $this->submit($booking, $caregiver);
        DB::table('care_booking_time_corrections')->where('id', $correction->id)->update([
            'status' => CareBookingTimeCorrection::STATUS_APPROVED_PROCESSING,
            'approved_by_user_id' => $family->id,
            'approved_at' => now()->subHour(),
            'processing_started_at' => now()->subMinutes(20),
            'processing_attempts' => 3,
            'last_error' => 'Previous automatic attempt failed.',
            'updated_at' => now(),
        ]);

        $this->artisan('homecare:process-time-corrections')->assertSuccessful();
        $this->artisan('homecare:process-time-corrections')->assertSuccessful();

        $this->assertSame(CareBookingTimeCorrection::STATUS_ESCALATED, $correction->fresh()->status);
        $this->assertNotNull($correction->fresh()->support_ticket_id);
        $this->assertDatabaseCount('support_tickets', 1);
    }

    public function test_caregiver_and_family_livewire_experiences_are_responsive_workflow_entry_points(): void
    {
        [$family, $caregiver, $booking, $request] = $this->scenario();

        Livewire::actingAs($caregiver)
            ->test(ApplyToCareRequest::class, ['careRequest' => $request->id])
            ->assertSee('Do these hours need fixing?')
            ->assertSee('Add missed hours')
            ->assertSee('Family approval required')
            ->call('openTimeCorrection')
            ->assertSet('showTimeCorrectionPanel', true)
            ->assertSee('Fix visit time')
            ->assertSee('Family approval required');

        $booking->forceFill([
            'status' => CareBooking::STATUS_COMPLETED,
            'started_at' => $booking->scheduled_start_at,
            'completed_at' => $booking->scheduled_end_at,
            'worked_minutes' => 180,
            'timesheet_submitted_at' => now(),
        ])->save();

        Livewire::actingAs($caregiver)
            ->test(ApplyToCareRequest::class, ['careRequest' => $request->id])
            ->assertSee('Do these hours need fixing?')
            ->assertSee('Fix your recorded visit time.')
            ->assertSee('Fix visit time')
            ->assertSee('Family approval required');

        $correction = $this->submit($booking, $caregiver);
        Livewire::actingAs($family)
            ->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->set('activeTab', 'shift')
            ->assertSee('asked you to review visit time')
            ->assertSee('Scheduled')
            ->assertSee('App recorded')
            ->assertSee('Requested')
            ->assertSee('Approve 3 hrs and pay');

        Livewire::actingAs($caregiver)
            ->test(ShiftsIndex::class)
            ->assertSee($correction->statusLabel());
    }

    /** @return array{User,User,CareBooking,CareRequest} */
    private function scenario(): array
    {
        $family = User::factory()->create(['role' => 'family']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::query()->create([
            'user_id' => $caregiver->id,
            'status' => 'active',
            'platform_hourly_rate' => 30,
            'stripe_connect_account_id' => 'acct_time_correction',
            'stripe_charges_enabled' => true,
            'stripe_payouts_enabled' => true,
            'stripe_connect_onboarding_completed_at' => now(),
        ]);
        $request = CareRequest::query()->create([
            'family_user_id' => $family->id,
            'title' => 'Barbara care visit',
            'status' => CareRequest::STATUS_FILLED,
            'request_type' => CareRequest::TYPE_ONE_TIME,
            'requested_start_at' => now()->subDay()->setTime(9, 0),
            'requested_end_at' => now()->subDay()->setTime(12, 0),
            'address_line1' => '123 Test Street',
            'city' => 'Durham',
            'state' => 'NC',
            'zip' => '27703',
        ]);
        $application = CareRequestApplication::query()->create([
            'care_request_id' => $request->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareRequestApplication::STATUS_HIRED,
            'proposed_rate' => 30,
        ]);
        $booking = CareBooking::query()->create([
            'care_request_id' => $request->id,
            'care_request_application_id' => $application->id,
            'family_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareBooking::STATUS_SCHEDULED,
            'scheduled_start_at' => $request->requested_start_at,
            'scheduled_end_at' => $request->requested_end_at,
            'expected_minutes' => 180,
            'family_terms_accepted_at' => now()->subDays(2),
            'caregiver_terms_accepted_at' => now()->subDays(2),
        ]);

        return [$family, $caregiver, $booking, $request];
    }

    private function otherVisit(CareBooking $booking, array $attributes = []): CareBooking
    {
        $family = User::factory()->create(['role' => 'family']);
        $request = CareRequest::query()->create([
            'family_user_id' => $family->id,
            'title' => 'Other family visit',
            'status' => CareRequest::STATUS_FILLED,
            'request_type' => CareRequest::TYPE_ONE_TIME,
            'requested_start_at' => $attributes['scheduled_start_at'] ?? $booking->scheduled_start_at->copy()->addHour(),
            'requested_end_at' => $attributes['scheduled_end_at'] ?? $booking->scheduled_end_at->copy()->addHour(),
            'address_line1' => '456 Overlap Street',
            'city' => 'Durham', 'state' => 'NC', 'zip' => '27703',
        ]);
        $application = CareRequestApplication::query()->create([
            'care_request_id' => $request->id,
            'caregiver_user_id' => $booking->caregiver_user_id,
            'status' => CareRequestApplication::STATUS_HIRED,
            'proposed_rate' => 30,
        ]);

        return CareBooking::query()->create(array_merge([
            'care_request_id' => $request->id,
            'care_request_application_id' => $application->id,
            'family_user_id' => $family->id,
            'caregiver_user_id' => $booking->caregiver_user_id,
            'status' => CareBooking::STATUS_SCHEDULED,
            'scheduled_start_at' => $request->requested_start_at,
            'scheduled_end_at' => $request->requested_end_at,
        ], $attributes));
    }

    /** @return array<string, mixed> */
    private function input(CareBooking $booking): array
    {
        return [
            'reason_code' => CareBookingTimeCorrection::REASON_FORGOT_BOTH,
            'started_at' => $booking->scheduled_start_at->format('Y-m-d\TH:i'),
            'completed_at' => $booking->scheduled_end_at->format('Y-m-d\TH:i'),
            'break_minutes' => 0,
            'explanation' => 'I provided the scheduled care but forgot to use the visit timer.',
            'confirmed' => true,
        ];
    }

    private function submit(CareBooking $booking, User $caregiver): CareBookingTimeCorrection
    {
        return app(CareBookingTimeCorrectionService::class)->submit(
            $booking,
            $caregiver,
            $this->input($booking),
            (string) Str::uuid(),
        );
    }

    /** @return array{CarePlan,CareBooking} */
    private function attachPlan(User $family, User $caregiver, CareBooking $booking): array
    {
        $plan = CarePlan::query()->create([
            'family_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id,
            'source_care_request_id' => $booking->care_request_id,
            'source_care_booking_id' => $booking->id,
            'status' => CarePlan::STATUS_ACTIVE,
            'title' => 'Barbara regular care',
            'schedule_days' => [strtolower(now()->format('l'))],
            'schedule_start_time' => '09:00:00',
            'schedule_end_time' => '12:00:00',
            'starts_on' => now()->subMonth()->toDateString(),
            'timezone' => config('app.timezone'),
            'hourly_rate' => 30,
            'payment_status' => CarePlan::PAYMENT_AUTHORIZED,
            'schedule_version' => 1,
        ]);
        $booking->update([
            'care_plan_id' => $plan->id,
            'occurrence_key' => 'regular-care:'.$plan->id.':regular:past:09:00',
            'plan_visit_kind' => 'regular',
            'plan_schedule_version' => 1,
        ]);
        $booking->careRequest()->update(['care_plan_id' => $plan->id]);

        $futureRequest = CareRequest::query()->create([
            'family_user_id' => $family->id,
            'care_plan_id' => $plan->id,
            'title' => 'Future Barbara regular visit',
            'status' => CareRequest::STATUS_FILLED,
            'request_type' => CareRequest::TYPE_ONE_TIME,
            'requested_start_at' => now()->addWeek()->setTime(9, 0),
            'requested_end_at' => now()->addWeek()->setTime(12, 0),
            'address_line1' => '123 Test Street',
            'city' => 'Durham', 'state' => 'NC', 'zip' => '27703',
        ]);
        $futureApplication = CareRequestApplication::query()->create([
            'care_request_id' => $futureRequest->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareRequestApplication::STATUS_HIRED,
            'proposed_rate' => 30,
        ]);
        $future = CareBooking::query()->create([
            'care_request_id' => $futureRequest->id,
            'care_request_application_id' => $futureApplication->id,
            'care_plan_id' => $plan->id,
            'family_user_id' => $family->id,
            'caregiver_user_id' => $caregiver->id,
            'status' => CareBooking::STATUS_SCHEDULED,
            'scheduled_start_at' => $futureRequest->requested_start_at,
            'scheduled_end_at' => $futureRequest->requested_end_at,
            'plan_visit_kind' => 'regular',
            'plan_schedule_version' => 1,
            'occurrence_key' => 'regular-care:'.$plan->id.':regular:future:09:00',
        ]);
        $plan->forceFill(['next_booking_id' => $future->id])->save();

        return [$plan->fresh(), $future];
    }
}
