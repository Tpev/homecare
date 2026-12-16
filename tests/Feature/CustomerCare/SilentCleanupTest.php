<?php

namespace Tests\Feature\CustomerCare;

use App\Models\CareBooking;
use App\Models\CareBookingPayment;
use App\Models\CareRequest;
use App\Models\CareRequestRecruitment;
use App\Models\User;
use App\Services\Notifications\CustomerCareNotificationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SilentCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 16)->setTime(12, 0));
        Http::preventStrayRequests();
        Notification::fake();
        Mail::fake();
        Queue::fake();
    }

    private function actor(string $role = 'admin'): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function posting(array $extra = []): CareRequest
    {
        return CareRequest::create(['title' => 'Original test posting', 'family_user_id' => $this->actor('family')->id,
            'status' => 'open', 'request_type' => 'one_time', 'staff_managed' => false,
            'address_line1' => '12 Test Road', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            'requested_start_at' => now()->subDays(10), 'requested_end_at' => now()->subDays(10)->addHour(), ...$extra]);
    }

    private function visit(CareRequest $post, array $extra = []): CareBooking
    {
        return CareBooking::create(['family_user_id' => $post->family_user_id, 'family_account_id' => $post->family_account_id,
            'caregiver_user_id' => $this->actor('caregiver')->id, 'care_request_id' => $post->id,
            'scheduled_start_at' => now()->subDays(4), 'scheduled_end_at' => now()->subDays(4)->addHours(2),
            'status' => 'scheduled', ...$extra]);
    }

    private function apply(string $token)
    {
        return $this->post(route('customer-care.cleanup.apply'), ['preview' => $token, 'verified' => '1',
            'reason' => 'Verified duplicate, no service.']);
    }

    private function assertSilent(): void
    {
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('marketplace_notification_deliveries', 0);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['admin', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['customer_success', true])]
    public function test_archive_closes_outreach_without_taking_over_or_sending_anything(string $role, bool $managed): void
    {
        $this->actingAs($actor = $this->actor($role));
        $post = $this->posting(['staff_managed' => $managed]);
        $cg = $this->actor('caregiver');
        $app = $post->applications()->create(['caregiver_user_id' => $cg->id, 'status' => 'applied', 'proposed_rate' => 30]);
        $inv = $post->invitations()->create(['family_user_id' => $post->family_user_id, 'caregiver_user_id' => $this->actor('caregiver')->id, 'status' => 'pending']);
        $mail = CareRequestRecruitment::create(['care_request_id' => $post->id, 'caregiver_user_id' => $this->actor('caregiver')->id, 'invited_by_user_id' => $actor->id, 'status' => 'queued']);
        Queue::fake();
        Mail::fake();
        $preview = $this->get(route('customer-care.cleanup.archive', $post))->assertOk()
            ->assertSee('Application #'.$app->id)->assertSee('Invitation #'.$inv->id)->assertSee('Recruitment email #'.$mail->id);
        $this->assertSame('open', $post->fresh()->status);
        $token = $preview->viewData('token');
        $this->apply($token)->assertSessionHasNoErrors()->assertRedirect(route('customer-care.cleanup'));
        $this->assertNotNull($post->fresh()->staff_archived_at);
        $this->assertSame($managed, (bool) $post->fresh()->staff_managed);
        $this->assertSame('cancelled', $post->fresh()->status);
        $this->assertSame('not_selected', $app->fresh()->status);
        $this->assertSame('cancelled', $inv->fresh()->status);
        $this->assertSame('skipped', $mail->fresh()->status);
        $this->assertDatabaseHas('customer_care_actions', ['actor_user_id' => $actor->id, 'care_request_id' => $post->id, 'action' => 'silent_request_cleanup']);
        $this->apply($token)->assertSessionHasErrors('preview');
        $this->assertSilent();
        $this->assertTrue(app(CustomerCareNotificationPolicy::class)->suppresses($cg, $inv));
        $this->get(route('customer-care.index', ['view' => 'archived']))->assertOk()->assertSee($post->title);
        $this->get(route('admin.requests.index'))->assertOk()->assertDontSee($post->title);
        Queue::fake();
        $this->post(route('customer-care.action', $post), ['action' => 'restore'])->assertSessionHasNoErrors()->assertRedirect();
        Queue::assertNothingPushed();
        $this->assertNull($post->fresh()->staff_archived_at);
        $this->assertSame('cancelled', $post->fresh()->status);
    }

    public function test_batch_only_cancels_the_approved_visits_and_keeps_all_history(): void
    {
        $this->actingAs($this->actor('customer_success'));
        $post = $this->posting(['status' => 'filled']);
        $a = $this->visit($post);
        $b = $this->visit($this->posting(['staff_managed' => true]));
        $other = $this->visit($this->posting());
        $payment = $this->payment($b, 'cancelled');
        Queue::fake();
        Mail::fake();
        $this->get(route('customer-care.cleanup'))->assertOk()->assertSee('Select visit #'.$a->id);
        $preview = $this->post(route('customer-care.cleanup.preview'), ['bookings' => [$a->id, $b->id]])
            ->assertOk()->assertSee('2 visits to cancel')->assertSee('Card #'.$payment->id);
        $this->assertSame('scheduled', $a->fresh()->status);
        $this->apply($preview->viewData('token'))->assertSessionHasNoErrors();
        foreach ([$a, $b] as $booking) {
            $this->assertSame('cancelled', $booking->fresh()->status);
            $this->assertTrue($booking->events()->where('event_type', 'silent_cleanup')->exists());
        }
        $this->assertSame('scheduled', $other->fresh()->status);
        $this->assertSame('filled', $post->fresh()->status);
        $this->assertNull($post->fresh()->staff_archived_at);
        $this->assertSame($payment->getRawOriginal(), $payment->fresh()->getRawOriginal());
        $this->assertSilent();
        $this->assertTrue(app(CustomerCareNotificationPolicy::class)->suppresses($a->caregiver, payload: ['care_booking_id' => $a->id]));
        $this->assertFalse(app(CustomerCareNotificationPolicy::class)->suppresses($other->caregiver, $other));
    }

    private function payment(CareBooking $b, string $status): CareBookingPayment
    {
        return CareBookingPayment::create(['care_booking_id' => $b->id, 'family_user_id' => $b->family_user_id,
            'family_account_id' => $b->family_account_id, 'caregiver_user_id' => $b->caregiver_user_id,
            'status' => $status, 'currency' => 'usd'])->refresh();
    }

    public function test_mixed_selection_and_live_or_financial_work_are_blocked(): void
    {
        $this->actingAs($this->actor());
        $clean = $this->visit($this->posting());
        $card = $this->visit($this->posting());
        $this->payment($card, 'authorized');
        $started = $this->visit($this->posting(), ['started_at' => now()->subDays(4)]);
        $future = $this->visit($this->posting(), ['scheduled_start_at' => now()->addDay(), 'scheduled_end_at' => now()->addDay()->addHour()]);
        $gps = $this->visit($this->posting(), ['check_in_lat' => 35.1]);
        $this->post(route('customer-care.cleanup.preview'), ['bookings' => [$gps->id]])->assertSee('Care or hours evidence');
        $this->post(route('customer-care.cleanup.preview'), ['bookings' => [$clean->id, $card->id, $started->id, $future->id]])
            ->assertOk()->assertSee('Cleanup blocked')->assertSee('Card review')->assertSee('Care or hours evidence')
            ->assertSee('Only visits that ended before today')->assertViewHas('token', null)->assertDontSee('name="preview"', false);
        $this->get(route('customer-care.cleanup.archive', $future->care_request_id))->assertSee('Cleanup blocked');
        $this->assertSame('scheduled', $clean->fresh()->status);
    }

    public function test_preview_cannot_be_forged_reused_by_another_user_or_applied_after_changes(): void
    {
        $this->actingAs($actor = $this->actor());
        $a = $this->visit($this->posting());
        $b = $this->visit($this->posting());
        $token = $this->post(route('customer-care.cleanup.preview'), ['bookings' => [$a->id, $b->id]])->viewData('token');
        $this->apply('bad')->assertSessionHasErrors('preview');
        $this->actingAs($this->actor('customer_success'));
        $this->apply($token)->assertForbidden();
        $this->actingAs($actor);
        $b->update(['worked_minutes' => 35]);
        $this->apply($token)->assertSessionHasErrors('preview');
        $this->assertSame('scheduled', $a->fresh()->status);
        $this->assertSame('scheduled', $b->fresh()->status);
        $token = $this->get(route('customer-care.cleanup.archive', $a->care_request_id))->viewData('token');
        $this->travel(16)->minutes();
        $this->apply($token)->assertSessionHasErrors('preview');
        $this->assertNull($a->careRequest->staff_archived_at);
    }

    public function test_an_ended_series_can_be_archived_but_active_schedules_and_completed_history_are_protected(): void
    {
        $post = $this->posting(['staff_managed' => true, 'request_type' => 'recurring',
            'requested_start_at' => null, 'requested_end_at' => null, 'recurring_days' => [1, 3, 5],
            'recurring_start_time' => '10:00', 'recurring_end_time' => '12:00',
            'recurring_starts_on' => '2026-12-18', 'recurring_ends_on' => '2027-01-15']);
        $cg = $this->actor('caregiver');
        \App\Models\CaregiverProfile::create(['user_id' => $cg->id, 'status' => 'active', 'screening_initial_approved_at' => now(), 'platform_hourly_rate' => 30]);
        $application = $post->applications()->create(['caregiver_user_id' => $cg->id, 'status' => 'applied', 'proposed_rate' => 30]);
        $plan = app(\App\Services\RegularCare\CarePlanService::class)->activateFromRecurringRequest($post, $application, $post->family);
        $this->actingAs($this->actor());
        $url = route('customer-care.cleanup.archive', $post);
        $this->get($url)->assertOk()->assertSee('Cleanup blocked')->assertDontSee('name="preview"', false);
        $visits = $plan->generatedBookings()->get();
        $this->assertGreaterThan(1, count($visits));
        $plan->update(['status' => 'ended', 'ended_at' => now()->subDay(), 'next_booking_id' => null]);
        $plan->generatedBookings()->update(['status' => 'cancelled']);
        $past = $visits->last();
        $past->refresh()->update(['status' => 'scheduled', 'scheduled_start_at' => now()->subDays(3), 'scheduled_end_at' => now()->subDays(3)->addHour()]);
        $done = $visits->first()->refresh();
        $done->update(['status' => 'completed', 'worked_minutes' => 60, 'family_confirmed_at' => now()->subDay()]);
        $original = $done->fresh()->getRawOriginal();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        $preview = $this->get($url)->assertOk()->assertSee('Keep unchanged')->assertSee('1 visit to cancel');
        $this->apply($preview->viewData('token'))->assertSessionHasNoErrors();
        $this->assertSame($original, $done->fresh()->getRawOriginal());
        $this->assertSame('cancelled', $past->fresh()->status);
        $this->assertNotNull($past->careRequest->fresh()->staff_archived_at);
        $this->assertSame('ended', $plan->fresh()->status);
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_prepaid_funding_and_pending_changes_are_protected(): void
    {
        $this->actingAs($actor = $this->actor());
        $post = $this->posting(['status' => 'filled', 'staff_managed' => true]);
        $b = $this->visit($post, ['expected_minutes' => 120, 'caregiver_gross_rate_cents' => 2700]);
        $account = app(\App\Services\CareHours\ManualCareHourCreditService::class)->credit($actor, $post->family, [
            'request_key' => (string) \Illuminate\Support\Str::uuid(), 'hours' => 5, 'amount' => '155.00',
            'reference' => 'CLEANUP-TEST', 'reason' => 'Offline payment already received.',
        ]);
        $funding = app(\App\Services\CareHours\PrepaidBookingFundingService::class);
        $funding->selectForBooking($b, $account, $actor);
        $funding->prepare($b);
        $b->changeRequests()->create(['requester_user_id' => $b->caregiver_user_id,
            'type' => 'cancel', 'status' => 'pending', 'reason' => 'Check cancellation.']);
        $this->get(route('customer-care.cleanup.archive', $post))->assertOk()->assertSee('120 min reserved')
            ->assertSee('Pending change')->assertDontSee('name="preview"', false);
        $this->post(route('customer-care.cleanup.preview'), ['bookings' => [$b->id]])
            ->assertSee('Prepaid allocation')->assertDontSee('name="preview"', false);
        $this->assertSame(120, (int) $account->balance()['reserved_minutes']);
    }

    public function test_new_applicants_invalidate_the_entire_preview_and_expired_posts_keep_their_status(): void
    {
        $this->actingAs($this->actor());
        $post = $this->posting(['status' => 'expired']);
        $url = route('customer-care.cleanup.archive', $post);
        $token = $this->get($url)->viewData('token');
        $app = $post->applications()->create(['caregiver_user_id' => $this->actor('caregiver')->id, 'status' => 'applied', 'proposed_rate' => 30]);
        $this->apply($token)->assertSessionHasErrors('preview');
        $this->assertNull($post->fresh()->staff_archived_at);
        $this->assertSame('applied', $app->fresh()->status);
        $this->apply($this->get($url)->viewData('token'))->assertSessionHasNoErrors();
        $this->assertSame('expired', $post->fresh()->status);
        $this->assertNotNull($post->fresh()->staff_archived_at);
    }

    public function test_no_access_for_customer_caregiver_sdr_or_revoked_admin(): void
    {
        $post = $this->posting();
        foreach (['family', 'caregiver', 'sdr'] as $role) {
            $this->actingAs($this->actor($role));
            $this->get(route('customer-care.cleanup'))->assertForbidden();
            $this->get(route('customer-care.cleanup.archive', $post))->assertForbidden();
            $this->post(route('customer-care.cleanup.preview'))->assertForbidden();
            $this->post(route('customer-care.cleanup.apply'))->assertForbidden();
        }
        $this->actingAs($actor = $this->actor());
        $actor->forceFill(['access_revoked_at' => now()])->save();
        $this->get(route('customer-care.cleanup'))->assertRedirect();
    }
}
