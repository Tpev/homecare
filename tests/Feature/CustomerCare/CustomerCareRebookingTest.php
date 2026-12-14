<?php

namespace Tests\Feature\CustomerCare;

use App\Livewire\CustomerCare\BookAgain;
use App\Models\CareBooking;
use App\Models\CaregiverProfile;
use App\Models\CareRequest;
use App\Models\CareTask;
use App\Models\User;
use App\Notifications\MarketplaceEventNotification;
use App\Support\MarketplaceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerCareRebookingTest extends TestCase
{
    use RefreshDatabase;

    private User $family;

    private User $caregiver;

    private CareRequest $source;

    private CareBooking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['marketplace.caregiver_prelaunch_mode' => false]);
        $this->family = User::factory()->create(['role' => 'family', 'name' => 'Riley Smith']);
        $this->caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Pat Davis']);
        CaregiverProfile::create([
            'user_id' => $this->caregiver->id, 'status' => 'active', 'slug' => 'pat-davis',
            'platform_hourly_rate' => 28, 'screening_initial_approved_at' => now()->subMonth(),
        ]);
        $start = now()->subDays(3)->setTime(10, 0);
        $end = $start->copy()->addHours(2);
        $this->source = CareRequest::create([
            'family_user_id' => $this->family->id, 'staff_managed' => true, 'title' => 'Morning care',
            'request_type' => 'one_time', 'status' => 'filled', 'requested_start_at' => $start, 'requested_end_at' => $end,
            'address_line1' => '100 Main St', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
            'scope_of_work' => 'Prepare lunch and take a walk.',
        ]);
        $this->source->recipient()->create(['full_name' => 'Alex Smith', 'relationship_to_family' => 'Parent']);
        $task = CareTask::firstOrCreate(['name' => 'Meal preparation']);
        $this->source->tasks()->attach($task->id, ['task_note' => 'Prepare lunch.']);
        $application = $this->source->applications()->create([
            'caregiver_user_id' => $this->caregiver->id, 'status' => 'hired', 'proposed_rate' => 28,
        ]);
        $this->booking = $this->source->booking()->create([
            'family_user_id' => $this->family->id, 'caregiver_user_id' => $this->caregiver->id,
            'care_request_application_id' => $application->id, 'status' => 'completed',
            'scheduled_start_at' => $start, 'scheduled_end_at' => $end, 'started_at' => $start, 'completed_at' => $end,
            'worked_minutes' => 120, 'timesheet_submitted_at' => $end, 'family_confirmed_at' => $end->copy()->addHour(),
        ]);
    }

    public static function staffRoles(): array
    {
        return [['sdr'], ['customer_success'], ['admin']];
    }

    #[DataProvider('staffRoles')]
    public function test_book_again_opens_the_staff_form_and_sends_a_private_invite_for_the_original_family(string $role): void
    {
        $staff = User::factory()->create(['role' => $role, 'name' => 'Staff Operator']);
        $url = route('customer-care.book-again', $this->source);
        $visit = $this->actingAs($staff)->get(route('customer-care.show', $this->source))
            ->assertOk()->assertSeeText('Book Pat again')->assertSee($url)
            ->assertDontSee(route('family.requests.book_again', $this->source));
        if ($role === 'sdr') {
            $visit->assertDontSeeText('Record family review');
        } else {
            $visit->assertSeeText('Record family review');
        }
        $this->get($url)->assertOk()->assertSeeLivewire(BookAgain::class)
            ->assertSeeText('Alex Smith')->assertSeeText('Pat Davis')->assertSeeText('100 Main St')
            ->assertSee(route('customer-care.show', $this->source))
            ->assertDontSee(route('family.care.compose', $this->source));
        $before = $this->booking->fresh()->getRawOriginal();
        $next = now()->addWeek()->setTime(13, 30);
        $component = Livewire::actingAs($staff)->test(BookAgain::class, ['careRequest' => $this->source->id])
            ->assertSet('visitDate', $this->booking->scheduled_start_at->copy()->addWeek()->toDateString())
            ->assertSet('startTime', '10:00')->assertSet('durationMinutes', '120')
            ->set('visitDate', $next->toDateString())->set('startTime', '13:30')->set('durationMinutes', '90')
            ->set('message', 'Can you help again this week?')
            ->call('sendOneTimeInvite')->assertHasNoErrors();

        $new = CareRequest::whereKeyNot($this->source->id)->sole();
        $component->assertRedirect(route('customer-care.show', $new));
        $this->assertTrue($new->staff_managed);
        $this->assertTrue($new->is_private);
        $this->assertSame($this->family->id, $new->family_user_id);
        $this->assertSame($this->source->family_account_id, $new->family_account_id);
        $this->assertSame($staff->id, $new->created_by_user_id);
        $this->assertSame('one_time', $new->request_type);
        $this->assertSame('open', $new->status);
        $this->assertTrue($next->equalTo($new->requested_start_at));
        $this->assertTrue($next->copy()->addMinutes(90)->equalTo($new->requested_end_at));
        $this->assertSame($this->source->scope_of_work, $new->scope_of_work);
        $this->assertSame('Alex Smith', $new->recipient->full_name);
        $this->assertSame('Prepare lunch.', $new->tasks->sole()->pivot->task_note);
        $invitation = $new->invitations()->sole();
        $this->assertSame($this->caregiver->id, $invitation->caregiver_user_id);
        $this->assertSame($staff->id, $invitation->invited_by_user_id);
        $this->assertSame($this->family->id, $invitation->family_user_id);
        $this->assertSame('pending', $invitation->status);
        $this->assertSame('Can you help again this week?', $invitation->message);
        $this->assertSame($before, $this->booking->fresh()->getRawOriginal());
        $this->assertDatabaseCount('care_bookings', 1);
        $this->assertDatabaseCount('care_booking_payments', 0);
        $audit = DB::table('customer_care_actions')->where('care_request_id', $new->id)->where('action', 'caregiver_rebooked')->sole();
        $this->assertSame($staff->id, $audit->actor_user_id);
        $metadata = json_decode($audit->metadata, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($this->source->id, $metadata['source_request_id']);
        $this->assertSame($this->caregiver->id, $metadata['caregiver_user_id']);
        Notification::assertNotSentTo($this->family, MarketplaceEventNotification::class);
        Notification::assertSentTo($this->caregiver, MarketplaceEventNotification::class, function ($notification) use ($staff) {
            $data = $notification->toArray($this->caregiver);

            return $data['event_key'] === MarketplaceEvent::INVITATION_RECEIVED
                && str_contains($data['title'], $this->family->name)
                && ! str_contains($data['title'], $staff->name);
        });
    }

    public function test_a_weekly_invitation_keeps_the_same_family_and_caregiver_without_booking_or_billing(): void
    {
        $staff = User::factory()->create(['role' => 'sdr']);
        $start = now()->addWeek();
        $end = $start->copy()->addWeeks(4)->toDateString();
        $page = Livewire::actingAs($staff)->test(BookAgain::class, ['careRequest' => $this->source->id])
            ->set('visitDate', $start->toDateString())->set('startTime', '14:00')->set('durationMinutes', '90')
            ->set('weekly', true)->set('weekdays', [(string) (($start->dayOfWeek + 1) % 7)])->set('endsOn', $end)
            ->call('sendOneTimeInvite')->assertHasErrors('weekly')
            ->call('sendWeeklyInvite')->assertHasErrors('weekdays');
        $this->assertDatabaseCount('care_requests', 1);
        $page->set('weekdays', [(string) $start->dayOfWeek])
            ->call('sendWeeklyInvite')->assertHasNoErrors();

        $new = CareRequest::whereKeyNot($this->source->id)->sole();
        $page->assertRedirect(route('customer-care.show', $new));
        $this->assertTrue($new->staff_managed);
        $this->assertTrue($new->is_private);
        $this->assertSame($this->source->family_account_id, $new->family_account_id);
        $this->assertSame($this->family->id, $new->family_user_id);
        $this->assertSame($staff->id, $new->created_by_user_id);
        $this->assertSame('recurring', $new->request_type);
        $this->assertNull($new->requested_start_at);
        $this->assertNull($new->requested_end_at);
        $this->assertSame([$start->dayOfWeek], $new->recurring_days);
        $this->assertSame($start->toDateString(), $new->recurring_starts_on->toDateString());
        $this->assertSame($end, $new->recurring_ends_on->toDateString());
        $this->assertSame($this->caregiver->id, $new->invitations()->sole()->caregiver_user_id);
        $this->assertDatabaseCount('care_plans', 0);
        $this->assertDatabaseCount('care_bookings', 1);
        $this->assertDatabaseCount('care_booking_payments', 0);
    }

    public function test_resubmitting_the_same_form_does_not_duplicate_requests_invitations_or_audits(): void
    {
        $staff = User::factory()->create(['role' => 'sdr']);
        $form = Livewire::actingAs($staff)->test(BookAgain::class, ['careRequest' => $this->source->id]);
        $form->call('sendOneTimeInvite')->assertHasNoErrors();
        $form->call('sendOneTimeInvite');
        $this->assertDatabaseCount('care_requests', 2);
        $this->assertDatabaseCount('care_request_invitations', 1);
        $this->assertSame(1, DB::table('customer_care_actions')->where('action', 'caregiver_rebooked')->count());
        $this->assertSame(1, DB::table('marketplace_notification_deliveries')
            ->where('event_key', MarketplaceEvent::INVITATION_RECEIVED)->where('channel', 'in_app')->count());
    }

    public function test_the_family_and_staff_use_separate_rebooking_routes_after_a_review(): void
    {
        $this->booking->update(['status' => 'reviewed', 'reviewed_at' => now()]);
        $staff = User::factory()->create(['role' => 'sdr']);
        $staffLink = route('customer-care.book-again', $this->source);
        $familyLink = route('family.requests.book_again', $this->source);
        $this->actingAs($staff)->get(route('customer-care.show', $this->source))
            ->assertOk()->assertSee($staffLink)->assertDontSee($familyLink);
        $this->actingAs($this->family)->get($staffLink)->assertForbidden();
        $this->get($familyLink)->assertOk()->assertSee(route('family.care.compose', $this->source));
        $this->actingAs($this->caregiver)->get($staffLink)->assertForbidden();
        $this->actingAs($staff);
        $this->source->update(['staff_managed' => false]);
        $this->get($staffLink)->assertForbidden();
        $this->source->update(['staff_managed' => true, 'staff_archived_at' => now()]);
        $this->get($staffLink)->assertForbidden();
        $this->assertDatabaseCount('care_request_invitations', 0);
    }

    public function test_staff_cannot_rebook_an_unconfirmed_or_disputed_visit_even_if_the_caregiver_reviewed_it(): void
    {
        $staff = User::factory()->create(['role' => 'sdr']);
        $visit = route('customer-care.show', $this->source);
        $rebook = route('customer-care.book-again', $this->source);
        $this->booking->update(['status' => 'reviewed', 'reviewed_at' => now(), 'family_confirmed_at' => null]);
        $this->actingAs($staff)->get($visit)->assertOk()->assertDontSee($rebook);
        $this->get($rebook)->assertNotFound();
        $this->booking->update(['family_confirmed_at' => now(), 'dispute_status' => 'open']);
        $this->get($visit)->assertOk()->assertDontSee($rebook);
        $this->get($rebook)->assertNotFound();
        $this->assertDatabaseCount('care_requests', 1);
        $this->assertDatabaseCount('care_request_invitations', 0);
    }

    public function test_the_staff_form_rechecks_request_access_and_visit_eligibility_before_sending(): void
    {
        $staff = User::factory()->create(['role' => 'sdr']);
        $params = ['careRequest' => $this->source->id];
        $form = Livewire::actingAs($staff)->test(BookAgain::class, $params);
        User::whereKey($staff->id)->update(['access_revoked_at' => now()]);
        $form->call('sendOneTimeInvite')->assertForbidden();
        User::whereKey($staff->id)->update(['access_revoked_at' => null]);
        $form = Livewire::actingAs($staff)->test(BookAgain::class, $params);
        $this->source->update(['staff_archived_at' => now()]);
        $form->call('sendOneTimeInvite')->assertForbidden();
        $this->source->update(['staff_archived_at' => null]);
        $form = Livewire::actingAs($staff)->test(BookAgain::class, $params);
        $this->booking->update(['status' => 'cancelled']);
        $form->call('sendOneTimeInvite')->assertNotFound();
        $this->assertDatabaseCount('care_requests', 1);
        $this->assertDatabaseCount('care_request_invitations', 0);
        Notification::assertNothingSent();
    }

    public function test_suspended_caregivers_cannot_receive_new_work_from_an_open_form(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $form = Livewire::actingAs($staff)->test(BookAgain::class, ['careRequest' => $this->source->id]);
        $this->caregiver->caregiverProfile->update(['screening_suspended_at' => now()]);
        $form->call('sendOneTimeInvite')->assertHasErrors('caregiver');
        $this->assertDatabaseCount('care_requests', 1);
        $this->assertDatabaseCount('care_request_invitations', 0);
        Notification::assertNothingSent();
    }
}
