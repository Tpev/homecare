<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\Family\ManageCareRequest;
use App\Models\CareBooking;
use App\Models\CaregiverProfile;
use App\Models\CarePlan;
use App\Models\CareRequest;
use App\Models\CareReview;
use App\Models\FamilyAccountMember;
use App\Models\User;
use App\Notifications\MarketplaceEventNotification;
use App\Support\MarketplaceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class RecordFamilyReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $family;

    private User $caregiver;

    private CareRequest $request;

    private CareBooking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['marketplace.caregiver_prelaunch_mode' => false]);

        $this->staff = User::factory()->create(['role' => 'customer_success', 'name' => 'Internal Recorder']);
        $this->family = User::factory()->create(['role' => 'family', 'name' => 'Riley Smith']);
        $this->caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Pat Davis']);
        CaregiverProfile::create(['user_id' => $this->caregiver->id, 'slug' => 'pat-davis', 'status' => 'active',
            'platform_hourly_rate' => 28, 'years_experience' => 5, 'bio' => 'Experienced companion.']);
        $start = now()->subDays(3)->setTime(10, 0);
        $end = $start->copy()->addHours(2);
        $this->request = CareRequest::create([
            'family_user_id' => $this->family->id, 'staff_managed' => true, 'title' => 'Morning care',
            'request_type' => 'one_time', 'status' => 'filled', 'requested_start_at' => $start, 'requested_end_at' => $end,
            'address_line1' => '100 Main St', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
        ]);
        $application = $this->request->applications()->create([
            'caregiver_user_id' => $this->caregiver->id, 'status' => 'hired', 'proposed_rate' => 28,
        ]);
        $this->booking = $this->request->booking()->create([
            'family_user_id' => $this->family->id, 'caregiver_user_id' => $this->caregiver->id,
            'care_request_application_id' => $application->id, 'status' => 'completed',
            'scheduled_start_at' => $start, 'scheduled_end_at' => $end, 'started_at' => $start, 'completed_at' => $end,
            'worked_minutes' => 120, 'timesheet_submitted_at' => $end, 'family_confirmed_at' => $end->copy()->addHour(),
            'family_confirmed_by_user_id' => $this->family->id,
        ]);
        $this->actingAs($this->staff);
    }

    public function test_review_credits_the_family_and_keeps_staff_details_in_the_private_audit(): void
    {
        $visits = route('customer-care.show', ['careRequest' => $this->request, 'panel' => 'visits']);
        $this->get($visits)->assertOk()->assertSeeText('Record family review')
            ->assertSee('value="record_family_review"', false)->assertSee('name="consent"', false);
        $approval = $this->booking->family_confirmed_at;
        $input = $this->input();
        $this->post(route('customer-care.action', $this->request), $input + [
            'reviewer_user_id' => $this->staff->id, 'reviewee_user_id' => $this->family->id,
        ])->assertRedirect($visits.'#visit-'.$this->booking->id)->assertSessionHasNoErrors();

        $review = CareReview::sole();
        $this->assertSame($this->booking->id, $review->care_booking_id);
        $this->assertSame($this->family->id, $review->reviewer_user_id);
        $this->assertSame($this->caregiver->id, $review->reviewee_user_id);
        $this->assertSame($input['comment'], $review->comment);
        $this->assertSame(5, $review->rating);
        $this->assertDatabaseHas('caregiver_profiles', ['user_id' => $this->caregiver->id, 'average_rating' => 5, 'reviews_count' => 1]);
        $this->assertSame('reviewed', $this->booking->refresh()->status);
        $this->assertTrue($approval->equalTo($this->booking->family_confirmed_at));
        $this->assertSame($this->family->id, $this->booking->family_confirmed_by_user_id);
        $this->assertDatabaseCount('care_booking_payments', 0);

        $audit = DB::table('customer_care_actions')->where('action', 'family_review_recorded')->sole();
        $this->assertSame($this->staff->id, $audit->actor_user_id);
        $this->assertSame($this->request->id, $audit->care_request_id);
        $metadata = json_decode($audit->metadata, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($review->id, $metadata['review_id']);
        $this->assertSame($this->booking->id, $metadata['booking_id']);
        $this->assertSame('phone', $metadata['channel']);
        $this->assertTrue($metadata['consent']);
        $this->assertDatabaseHas('care_booking_events', [
            'care_booking_id' => $this->booking->id, 'event_type' => 'review_submitted_by_family',
            'actor_user_id' => $this->family->id, 'actor_role' => 'family',
        ]);

        $this->get($visits)->assertOk()->assertDontSeeText('Record family review')->assertSeeText($input['comment']);
        $this->post(route('customer-care.action', $this->request), ['rating' => 1] + $input)
            ->assertSessionHasErrors('review');
        $this->assertSame(5, CareReview::sole()->rating);
        $this->assertSame(1, DB::table('customer_care_actions')->where('action', 'family_review_recorded')->count());
        $this->assertSame(1, DB::table('marketplace_notification_deliveries')
            ->where('event_key', MarketplaceEvent::REVIEW_RECEIVED)->where('channel', 'in_app')->count());
        Notification::assertNotSentTo($this->family, MarketplaceEventNotification::class);
        Notification::assertSentTo($this->caregiver, MarketplaceEventNotification::class, function ($notification) {
            $data = $notification->toArray($this->caregiver);

            return $data['event_key'] === MarketplaceEvent::REVIEW_RECEIVED
                && $data['url'] === route('care-requests.apply', $this->request)
                && $data['body'] === $this->family->name.' left feedback after visit #'.$this->booking->id.'.';
        });
    }

    public function test_customer_facing_screens_show_the_same_feedback_as_a_family_submission(): void
    {
        $this->post(route('customer-care.action', $this->request), $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->caregiver)->get(route('care-requests.apply', $this->request))
            ->assertOk()->assertSeeText('Family feedback on this visit')->assertSeeText($this->input()['comment'])
            ->assertDontSeeText($this->staff->name)->assertDontSeeText('Customer Success');
        $this->actingAs($this->family)->get(route('family.requests.show', $this->request))
            ->assertOk()->assertSeeText($this->input()['comment'])->assertDontSeeText('Leave a caregiver review')
            ->assertDontSeeText($this->staff->name)->assertDontSeeText('Customer Success');
        auth()->logout();
        $this->get(route('caregivers.show', 'pat-davis'))->assertOk()->assertSeeText('5.0 (1 review)')
            ->assertDontSeeText($this->input()['comment'])->assertDontSeeText($this->staff->name)->assertDontSeeText('Customer Success');
    }

    public function test_only_authorized_staff_can_record_reviews_within_an_active_managed_request(): void
    {
        $url = route('customer-care.action', $this->request);
        $sdr = User::factory()->create(['role' => 'sdr']);
        $this->actingAs($sdr)->get(route('customer-care.show', ['careRequest' => $this->request, 'panel' => 'visits']))
            ->assertOk()->assertDontSeeText('Record family review');
        $this->post($url, $this->input())->assertForbidden();
        $this->actingAs($this->family)->post($url, $this->input())->assertForbidden();
        $this->actingAs($this->staff);
        $other = $this->request->replicate();
        $other->save();
        $this->post(route('customer-care.action', $other), $this->input())->assertNotFound();
        $this->request->update(['staff_managed' => false]);
        $this->post($url, $this->input())->assertForbidden();
        $this->request->update(['staff_managed' => true, 'staff_archived_at' => now()]);
        $this->post($url, $this->input())->assertStatus(409);
        $this->request->update(['staff_archived_at' => null]);
        User::whereKey($this->staff->id)->update(['access_revoked_at' => now()]);
        $this->post($url, $this->input())->assertRedirect();
        $this->assertDatabaseCount('care_reviews', 0);
        Notification::assertNothingSent();
    }

    public function test_recording_feedback_never_approves_hours_or_initiates_a_payment(): void
    {
        $url = route('customer-care.action', $this->request);
        $this->booking->update(['family_confirmed_at' => null, 'family_confirmed_by_user_id' => null]);
        $this->get(route('customer-care.show', ['careRequest' => $this->request, 'panel' => 'visits']))
            ->assertOk()->assertDontSeeText('Record family review');
        $this->post($url, $this->input())->assertSessionHasErrors('review');
        $this->assertNull($this->booking->refresh()->family_confirmed_at);
        $this->assertNull($this->booking->family_confirmed_by_user_id);
        $this->booking->update(['family_confirmed_at' => now(), 'status' => 'cancelled']);
        $this->post($url, $this->input())->assertSessionHasErrors('review');
        $this->booking->update(['status' => 'completed', 'dispute_status' => 'open']);
        $this->post($url, $this->input())->assertSessionHasErrors('review');
        $this->assertDatabaseCount('care_booking_payments', 0);
        $this->assertDatabaseCount('care_reviews', 0);
        Notification::assertNothingSent();
    }

    public function test_staff_must_supply_a_valid_rating_channel_and_permission(): void
    {
        $url = route('customer-care.action', $this->request);
        $this->post($url, ['action' => 'record_family_review', 'booking_id' => $this->booking->id])
            ->assertSessionHasErrors(['rating', 'channel', 'consent']);
        $this->post($url, ['rating' => 6, 'comment' => str_repeat('x', 1501), 'channel' => 'unknown', 'consent' => 'no'] + $this->input())
            ->assertSessionHasErrors(['rating', 'comment', 'channel', 'consent']);
        $this->assertDatabaseCount('care_reviews', 0);
        Notification::assertNothingSent();
    }

    public function test_existing_review_from_another_family_member_is_never_overwritten_or_counted_twice(): void
    {
        $member = $this->addFamilyMember();
        $this->booking->reviews()->create(['care_request_id' => $this->request->id, 'reviewer_user_id' => $member->id,
            'reviewee_user_id' => $this->caregiver->id, 'rating' => 3, 'comment' => 'Original feedback.']);
        $this->get(route('customer-care.show', ['careRequest' => $this->request, 'panel' => 'visits']))
            ->assertOk()->assertDontSeeText('Record family review');
        $this->post(route('customer-care.action', $this->request), $this->input())->assertSessionHasErrors('review');
        $this->assertSame('Original feedback.', CareReview::sole()->comment);
        Notification::assertNothingSent();
    }

    public function test_a_second_family_member_with_an_open_review_form_cannot_duplicate_staff_recorded_feedback(): void
    {
        $member = $this->addFamilyMember();
        $form = Livewire::actingAs($member)->test(ManageCareRequest::class, ['careRequest' => $this->request->id])
            ->assertSee('Leave a caregiver review')->set('reviewRating', 2);

        $this->actingAs($this->staff)->post(route('customer-care.action', $this->request), $this->input())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($member);
        $form->call('submitReview')->assertDontSee('Leave a caregiver review')->assertSee($this->input()['comment']);
        $this->assertSame(5, CareReview::sole()->rating);
    }

    public function test_admin_can_review_a_recurring_visit_from_its_source_after_the_caregiver_reviewed_first(): void
    {
        $source = $this->request->replicate()->fill(['request_type' => 'recurring']);
        $source->save();
        $plan = CarePlan::create([
            'source_care_request_id' => $source->id, 'family_user_id' => $this->family->id, 'caregiver_user_id' => $this->caregiver->id,
            'title' => 'Weekly morning care', 'status' => 'active', 'starts_on' => now()->subWeek()->toDateString(),
            'timezone' => 'America/New_York', 'hourly_rate' => 28, 'schedule_days' => [1],
            'schedule_start_time' => '10:00', 'schedule_end_time' => '12:00',
        ]);
        $this->request->update(['is_system_generated' => true, 'care_plan_id' => $plan->id]);
        $this->booking->update(['care_plan_id' => $plan->id, 'status' => 'reviewed', 'reviewed_at' => now()->subDay()]);
        $this->booking->reviews()->create(['care_request_id' => $this->request->id, 'reviewer_user_id' => $this->caregiver->id,
            'reviewee_user_id' => $this->family->id, 'rating' => 3]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('customer-care.action', $source), ['channel' => 'text', 'rating' => 4, 'comment' => ''] + $this->input())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('care_reviews', 2);
        $this->assertDatabaseHas('care_reviews', ['care_request_id' => $this->request->id, 'care_booking_id' => $this->booking->id,
            'reviewer_user_id' => $this->family->id, 'reviewee_user_id' => $this->caregiver->id, 'rating' => 4, 'comment' => null]);
        $this->assertDatabaseHas('caregiver_profiles', ['user_id' => $this->caregiver->id, 'average_rating' => 4, 'reviews_count' => 1]);
        Notification::assertSentTo($this->caregiver, MarketplaceEventNotification::class,
            fn ($notification) => $notification->toArray($this->caregiver)['url'] === route('care-requests.apply', $this->request));
    }

    private function addFamilyMember(): User
    {
        $member = User::factory()->create(['role' => 'family']);
        FamilyAccountMember::create(['family_account_id' => $this->request->family_account_id,
            'user_id' => $member->id, 'access_level' => 'member', 'status' => 'active', 'joined_at' => now()]);

        return $member;
    }

    private function input(): array
    {
        return [
            'action' => 'record_family_review', 'booking_id' => $this->booking->id,
            'rating' => 5, 'comment' => 'Pat was calm and kind.', 'channel' => 'phone', 'consent' => '1',
        ];
    }
}
