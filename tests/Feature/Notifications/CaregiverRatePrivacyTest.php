<?php

namespace Tests\Feature\Notifications;

use App\Livewire\Family\ManageCareRequest;
use App\Models\CareBooking;
use App\Models\CareBookingChangeRequest;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\User;
use App\Notifications\MarketplaceEventNotification;
use App\Services\CustomerCare\CaregiverPayService;
use App\Services\Notifications\MarketplaceNotificationService;
use App\Support\MarketplaceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CaregiverRatePrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $family;

    private User $caregiver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(9, 0));
        config(['services.stripe.bypass' => true, 'marketplace.caregiver_prelaunch_mode' => false]);
        Notification::fake();
        $this->family = User::factory()->create(['role' => 'family']);
        $this->caregiver = User::factory()->create(['role' => 'caregiver']);
    }

    public static function offers(): array
    {
        return [
            'one-time offer' => [false, '24.00'],
            'recurring offer with custom pay' => [true, '31.25'],
        ];
    }

    #[DataProvider('offers')]
    public function test_match_and_invitation_show_only_the_caregiver_offer(bool $recurring, string $rate): void
    {
        $request = $this->careRequest($recurring);
        if ($recurring) {
            $this->setPay($request, $rate);
            $request->refresh();
        }
        $notifications = app(MarketplaceNotificationService::class);
        $notifications->notify($this->caregiver, MarketplaceEvent::MATCHING_REQUEST_REMINDER,
            'New request', 'Review and apply.', subject: $request);

        $invitation = $request->invitations()->create([
            'family_user_id' => $this->family->id, 'invited_by_user_id' => $this->family->id,
            'caregiver_user_id' => $this->caregiver->id, 'status' => 'pending',
        ]);
        $notifications->notify($invitation->caregiver()->firstOrFail(['id', 'name', 'email']),
            MarketplaceEvent::INVITATION_RECEIVED, 'Care invitation', 'Review this offer.', subject: $invitation);

        $this->assertCaregiverRate(MarketplaceEvent::MATCHING_REQUEST_REMINDER, $rate);
        $this->assertCaregiverRate(MarketplaceEvent::INVITATION_RECEIVED, $rate);
    }

    public function test_application_and_one_time_hire_keep_pay_and_family_price_separate(): void
    {
        CaregiverProfile::create(['user_id' => $this->caregiver->id, 'status' => 'active',
            'screening_initial_approved_at' => now(), 'platform_hourly_rate' => 30]);
        $request = $this->careRequest();
        $application = $request->applications()->create([
            'caregiver_user_id' => $this->caregiver->id, 'status' => 'applied', 'proposed_rate' => 30,
        ]);
        $notifications = app(MarketplaceNotificationService::class);
        $notifications->notify($request->family()->firstOrFail(['id', 'email', 'name']),
            MarketplaceEvent::NEW_APPLICANT, 'New application', 'A caregiver applied.', subject: $application);
        foreach ($this->messages($this->family, MarketplaceEvent::NEW_APPLICANT) as $message) {
            $this->assertStringContainsString('$30.00/hour', $message);
            $this->assertStringNotContainsString('Caregiver gross rate', $message);
            $this->assertStringNotContainsString('$24.00', $message);
        }
        $notifications->notify($this->caregiver, MarketplaceEvent::APPLICATION_SUBMITTED,
            'Application submitted', 'Application sent.', subject: $application);

        Livewire::actingAs($this->family)->test(ManageCareRequest::class, ['careRequest' => $request->id])
            ->call('hire', $application->id)->assertHasNoErrors();
        $this->assertCaregiverRate(MarketplaceEvent::CAREGIVER_HIRED, '24.00');
        $this->assertCaregiverRate(MarketplaceEvent::APPLICATION_SUBMITTED, '24.00', email: false);
    }

    public function test_reminders_and_rescheduling_use_the_increased_pay_for_that_visit(): void
    {
        $request = $this->careRequest();
        $booking = $this->booking($request);
        $this->setPay($booking, '32.75');
        $this->assertSame(2400, $request->fresh()->caregiver_pay_override_cents);
        $this->assertCaregiverRate(MarketplaceEvent::CAREGIVER_PAY_UPDATED, '32.75');

        $this->artisan('homecare:dispatch-notifications --type=shift-soon')->assertSuccessful();
        foreach ($this->messages($this->family, MarketplaceEvent::SHIFT_REMINDER_24H) as $message) {
            $this->assertStringNotContainsString('$32.75', $message);
            $this->assertStringNotContainsString('Caregiver gross rate', $message);
        }
        $change = CareBookingChangeRequest::create([
            'care_booking_id' => $booking->id, 'requester_user_id' => $this->family->id,
            'type' => 'reschedule', 'status' => 'pending', 'reason' => 'Moving the visit to Saturday.',
            'proposed_start_at' => now()->addDays(2), 'proposed_end_at' => now()->addDays(2)->addHours(2),
        ]);
        app(MarketplaceNotificationService::class)->notify($this->caregiver, MarketplaceEvent::BOOKING_CHANGE_REQUESTED,
            'Visit change', 'Review the proposed time.', subject: $change);

        $this->assertCaregiverRate(MarketplaceEvent::SHIFT_REMINDER_24H, '32.75');
        $this->assertCaregiverRate(MarketplaceEvent::BOOKING_CHANGE_REQUESTED, '32.75');
    }

    public function test_visit_uses_saved_agreement_pay_and_filters_explicit_family_prices(): void
    {
        $booking = $this->booking($this->careRequest());
        $booking->forceFill([
            'caregiver_gross_rate_cents' => null, 'caregiver_pay_override_cents' => null,
            'agreement_snapshot' => ['proposed_rate' => 30, 'caregiver_compensation' => ['gross_hourly_cents' => 2650]],
        ])->saveQuietly();
        $partialBooking = CareBooking::query()->findOrFail($booking->id, ['id', 'family_user_id', 'caregiver_user_id']);
        app(MarketplaceNotificationService::class)->notify(
            $this->caregiver, MarketplaceEvent::SHIFT_STARTING_SOON, 'Visit starting soon', 'Review the visit.',
            payload: ['email_details' => [
                ['label' => 'Hourly rate', 'value' => '$30.00/hour'],
                ['label' => 'Family budget', 'value' => '$30.00/hour'],
            ]],
            subject: $partialBooking,
        );

        $this->assertCaregiverRate(MarketplaceEvent::SHIFT_STARTING_SOON, '26.50');
    }

    public function test_legacy_visit_without_recorded_pay_never_quotes_client_price_or_todays_default(): void
    {
        $booking = $this->booking($this->careRequest());
        $booking->forceFill([
            'caregiver_gross_rate_cents' => null, 'caregiver_pay_override_cents' => null,
            'agreement_snapshot' => ['proposed_rate' => 30],
        ])->saveQuietly();
        app(MarketplaceNotificationService::class)->notify(
            $this->caregiver, MarketplaceEvent::SHIFT_STARTING_SOON, 'Visit starting soon', 'Review the visit.',
            subject: $booking,
        );

        foreach ($this->messages($this->caregiver, MarketplaceEvent::SHIFT_STARTING_SOON) as $message) {
            $this->assertStringNotContainsString('/hour', $message);
            $this->assertStringNotContainsString('Caregiver gross rate', $message);
        }
    }

    public function test_payout_and_family_receipt_show_only_the_recipients_amounts(): void
    {
        $booking = $this->booking($this->careRequest());
        $booking->payment()->create([
            'family_user_id' => $this->family->id, 'caregiver_user_id' => $this->caregiver->id,
            'status' => 'transferred', 'currency' => 'usd', 'amount_captured_cents' => 6200,
            'caregiver_gross_amount_cents' => 4800, 'stripe_processing_fee_cents' => 210, 'caregiver_amount_cents' => 4590,
        ]);
        $notifications = app(MarketplaceNotificationService::class);
        $notifications->notify($this->caregiver, MarketplaceEvent::PAYOUT_TRANSFERRED,
            'Earnings available', 'Your earnings were transferred.', subject: $booking);
        $notifications->notify($this->family, MarketplaceEvent::PAYMENT_CAPTURED,
            'Payment received', 'The visit was charged.', subject: $booking);

        foreach ($this->messages($this->caregiver, MarketplaceEvent::PAYOUT_TRANSFERRED) as $message) {
            $this->assertStringContainsString('$24.00/hour', $message);
            $this->assertStringContainsString('$45.90', $message);
            $this->assertStringNotContainsString('$62.00', $message);
        }
        foreach ($this->messages($this->family, MarketplaceEvent::PAYMENT_CAPTURED) as $message) {
            $this->assertStringContainsString('$62.00', $message);
            $this->assertStringNotContainsString('$24.00', $message);
            $this->assertStringNotContainsString('$45.90', $message);
        }
    }

    private function booking(CareRequest $request): CareBooking
    {
        $application = $request->applications()->create([
            'caregiver_user_id' => $this->caregiver->id, 'status' => 'hired', 'proposed_rate' => 30,
        ]);

        return CareBooking::create([
            'care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $this->family->id, 'caregiver_user_id' => $this->caregiver->id,
            'status' => 'scheduled', 'scheduled_start_at' => $request->requested_start_at,
            'scheduled_end_at' => $request->requested_end_at, 'expected_minutes' => 120,
        ]);
    }

    private function careRequest(bool $recurring = false): CareRequest
    {
        return CareRequest::create([
            'family_user_id' => $this->family->id, 'created_by_user_id' => $this->family->id,
            'title' => 'Morning care', 'status' => 'open', 'budget_min' => 30, 'budget_max' => 30,
            'address_line1' => '100 Main St', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            ...($recurring ? [
                'request_type' => 'recurring', 'recurring_starts_on' => '2026-12-14', 'recurring_days' => [1],
                'recurring_start_time' => '09:00', 'recurring_end_time' => '11:00',
            ] : [
                'request_type' => 'one_time', 'requested_start_at' => now()->addDay(), 'requested_end_at' => now()->addDay()->addHours(2),
            ]),
        ]);
    }

    private function setPay(CareRequest|CareBooking $target, string $rate): void
    {
        $service = app(CaregiverPayService::class);
        $staff = User::factory()->create(['role' => 'customer_success']);
        $service->save($staff, $target, $rate, $service->version($target));
    }

    private function assertCaregiverRate(string $event, string $rate, bool $email = true): void
    {
        foreach ($this->messages($this->caregiver, $event, $email) as $message) {
            $this->assertStringContainsString('Caregiver gross rate', $message);
            preg_match_all('/\$[\d,]+\.\d{2}\/hour/', $message, $hourlyRates);
            $this->assertSame(['$'.$rate.'/hour'], $hourlyRates[0]);
            $this->assertStringNotContainsString('Family budget', $message);
            $this->assertStringNotContainsString('$30.00', $message);
        }
    }

    /** @return list<string> */
    private function messages(User $user, string $event, bool $email = true): array
    {
        $notifications = Notification::sent($user, MarketplaceEventNotification::class,
            fn ($notification) => $notification->toArray($user)['event_key'] === $event);
        $database = $notifications->sole(fn ($notification) => in_array('database', $notification->via($user), true));
        $messages = [json_encode($database->toArray($user), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
        if ($email) {
            $mail = $notifications->sole(fn ($notification) => in_array('mail', $notification->via($user), true))->toMail($user);
            foreach (['html', 'text'] as $format) {
                $messages[] = html_entity_decode(view($mail->view[$format], $mail->viewData)->render());
            }
        }

        return $messages;
    }
}
