<?php

namespace Tests\Feature\Admin;

use App\Jobs\DeleteCaregiverAccountFiles;
use App\Livewire\Admin\UserShow;
use App\Livewire\Admin\UsersIndex;
use App\Models\CaregiverProfile;
use App\Models\CaregiverProfileVersion;
use App\Models\User;
use App\Services\Admin\AdminUserDeletionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AdminCaregiverDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
    }

    #[DataProvider('profileStatuses')]
    public function test_admin_can_delete_caregiver_from_profile_view(?string $status): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        if ($status !== null) {
            CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => $status]);
        }

        Livewire::actingAs($admin)->test(UserShow::class, ['user' => $caregiver])
            ->assertSee('Delete caregiver account')
            ->assertSee('wire:confirm=', false)
            ->call('deleteCaregiver')->assertHasNoErrors()
            ->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseMissing('users', ['id' => $caregiver->id]);
        $this->assertDatabaseMissing('caregiver_profiles', ['user_id' => $caregiver->id]);
        $this->get(route('admin.users.index'))->assertSee('Caregiver account deleted.')
            ->assertDontSee($caregiver->email);
        $this->get(route('admin.users.show', $caregiver->id))->assertNotFound();
        $this->assertAuthenticatedAs($admin);
    }

    public static function profileStatuses(): array
    {
        return [[null], ['draft'], ['under_review'], ['active'], ['suspended'], ['rejected']];
    }

    public function test_list_deletion_removes_caregiver_data_and_files_without_affecting_other_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $other = User::factory()->create(['role' => 'caregiver']);
        $otherProfile = CaregiverProfile::create(['user_id' => $other->id, 'profile_photo_path' => 'caregiver-photos/other.jpg']);
        Storage::disk('public')->put('caregiver-photos/other.jpg', 'other photo');

        $profile = CaregiverProfile::create([
            'user_id' => $caregiver->id, 'profile_photo_path' => 'caregiver-photos/deleted.jpg',
            'intro_video_path' => 'caregiver-intro-videos/deleted.mp4',
            'insurance_document_path' => 'caregiver-insurance/deleted.pdf',
        ]);
        $publicPaths = [
            'caregiver-photos/deleted.jpg', 'caregiver-photos/deleted-480.webp', 'caregiver-photos/deleted-768.webp',
            'caregiver-photos/previous.jpg', 'caregiver-intro-videos/deleted.mp4', 'caregiver-insurance/deleted.pdf',
        ];
        foreach ($publicPaths as $path) {
            Storage::disk('public')->put($path, 'test upload');
        }
        Storage::disk('local')->put('caregiver-certifications/deleted.pdf', 'credential');
        $profile->certifications()->create([
            'caregiver_certification_type_id' => DB::table('caregiver_certification_types')->value('id'),
            'document_path' => 'caregiver-certifications/deleted.pdf',
        ]);
        $profile->availabilities()->create(['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '17:00']);
        CaregiverProfileVersion::create([
            'caregiver_profile_id' => $profile->id, 'user_id' => $caregiver->id,
            'snapshot' => ['profile' => ['profile_photo_path' => 'caregiver-photos/previous.jpg']],
        ]);
        DB::table('caregiver_crm_records')->insert(['caregiver_user_id' => $caregiver->id, 'notes' => 'Setup notes']);
        DB::table('caregiver_crm_activities')->insert([
            'caregiver_user_id' => $caregiver->id, 'actor_user_id' => $admin->id,
            'type' => 'note', 'body' => 'Setup activity', 'occurred_at' => now(),
        ]);
        DB::table('sessions')->insert(['id' => 'caregiver-session', 'user_id' => $caregiver->id, 'payload' => '', 'last_activity' => time()]);
        DB::table('password_reset_tokens')->insert(['email' => $caregiver->email, 'token' => 'test-token']);
        $notification = $caregiver->notifications()->create(['id' => Str::uuid(), 'type' => 'test', 'data' => ['message' => 'Welcome']]);
        $otherNotification = $other->notifications()->create(['id' => Str::uuid(), 'type' => 'test', 'data' => []]);

        Livewire::actingAs($admin)->test(UsersIndex::class)->set('role', 'caregiver')
            ->call('deleteUser', $caregiver->id)->assertHasNoErrors()
            ->assertDontSee($caregiver->email)->assertSee($other->email);

        foreach (['caregiver_certifications', 'caregiver_availabilities', 'caregiver_profile_versions'] as $table) {
            $this->assertDatabaseMissing($table, ['caregiver_profile_id' => $profile->id]);
        }
        foreach (['caregiver_crm_records', 'caregiver_crm_activities'] as $table) {
            $this->assertDatabaseMissing($table, ['caregiver_user_id' => $caregiver->id]);
        }
        $this->assertDatabaseMissing('users', ['id' => $caregiver->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $caregiver->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $caregiver->email]);
        $this->assertDatabaseMissing('notifications', ['id' => $notification->id]);
        Queue::assertPushed(DeleteCaregiverAccountFiles::class, 1);
        Queue::pushed(DeleteCaregiverAccountFiles::class)->first()->handle();
        Storage::disk('public')->assertMissing($publicPaths);
        Storage::disk('local')->assertMissing('caregiver-certifications/deleted.pdf');
        Storage::disk('public')->assertExists('caregiver-photos/other.jpg');
        $this->assertDatabaseHas('caregiver_profiles', ['id' => $otherProfile->id]);
        $this->assertDatabaseHas('notifications', ['id' => $otherNotification->id]);
    }

    public function test_failed_profile_deletion_preserves_account_and_does_not_queue_file_removal(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $profile = CaregiverProfile::create(['user_id' => $caregiver->id, 'profile_photo_path' => 'caregiver-photos/keep.jpg']);
        Storage::disk('public')->put('caregiver-photos/keep.jpg', 'photo');
        $notification = $caregiver->notifications()->create(['id' => Str::uuid(), 'type' => 'test', 'data' => []]);
        $family = User::factory()->create(['role' => 'family']);
        $records = $this->recruitment($caregiver, $family, $this->request($family), $admin);
        $records += $this->supportHistory($caregiver);
        Schema::create('caregiver_deletion_test_dependencies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
        });
        try {
            DB::table('caregiver_deletion_test_dependencies')->insert(['user_id' => $caregiver->id]);
            Livewire::actingAs($admin)->test(UserShow::class, ['user' => $caregiver])
                ->call('deleteCaregiver')->assertHasErrors('delete')->assertSee('Nothing was deleted.')
                ->assertNoRedirect();

            $this->assertDatabaseHas('users', ['id' => $caregiver->id]);
            $this->assertDatabaseHas('caregiver_profiles', ['id' => $profile->id]);
            $this->assertDatabaseHas('notifications', ['id' => $notification->id]);
            foreach ($records as $table => $id) {
                $this->assertDatabaseHas($table, ['id' => $id]);
            }
            Storage::disk('public')->assertExists('caregiver-photos/keep.jpg');
            Queue::assertNotPushed(DeleteCaregiverAccountFiles::class);
        } finally {
            Schema::drop('caregiver_deletion_test_dependencies');
        }
    }

    public function test_file_cleanup_waits_for_outer_transaction_commit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        CaregiverProfile::create(['user_id' => $caregiver->id, 'profile_photo_path' => 'caregiver-photos/keep.jpg']);

        DB::beginTransaction();
        try {
            app(AdminUserDeletionService::class)->delete($admin, $caregiver->id);
            Queue::assertNotPushed(DeleteCaregiverAccountFiles::class);
        } finally {
            DB::rollBack();
        }
        Queue::assertNotPushed(DeleteCaregiverAccountFiles::class);
        $this->assertDatabaseHas('users', ['id' => $caregiver->id]);
    }

    #[DataProvider('deleteSurfaces')]
    public function test_caregiver_deletion_removes_recruitment_without_removing_the_family_request_or_other_caregivers(string $surface): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $family = User::factory()->create(['role' => 'family']);
        $other = User::factory()->create(['role' => 'caregiver']);
        $requestId = $this->request($family);
        $removed = $this->recruitment($caregiver, $family, $requestId, $admin);
        $retained = $this->recruitment($other, $family, $requestId, $admin);
        $removed += $this->supportHistory($caregiver);
        $retained += $this->supportHistory($other);

        if ($surface === 'profile') {
            Livewire::actingAs($admin)->test(UserShow::class, ['user' => $caregiver])
                ->call('deleteCaregiver')->assertHasNoErrors()->assertRedirect(route('admin.users.index'));
        } else {
            Livewire::actingAs($admin)->test(UsersIndex::class)
                ->call('deleteUser', $caregiver->id)->assertHasNoErrors()->assertDontSee($caregiver->email);
        }

        $this->assertDatabaseMissing('users', ['id' => $caregiver->id]);
        $this->assertDatabaseHas('users', ['id' => $family->id]);
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertDatabaseHas('care_requests', ['id' => $requestId, 'status' => 'open']);
        foreach ($removed as $table => $id) {
            $this->assertDatabaseMissing($table, ['id' => $id]);
        }
        $this->assertDatabaseMissing('care_request_messages', ['care_request_conversation_id' => $removed['care_request_conversations']]);
        foreach ($retained as $table => $id) {
            $this->assertDatabaseHas($table, ['id' => $id]);
        }
    }

    public static function deleteSurfaces(): array
    {
        return [['profile'], ['list']];
    }

    public function test_booking_history_still_protects_the_caregiver_and_all_recruitment_data(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $family = User::factory()->create(['role' => 'family']);
        $requestId = $this->request($family);
        $records = $this->recruitment($caregiver, $family, $requestId, $admin);
        $records += $this->supportHistory($caregiver);
        $bookingId = DB::table('care_bookings')->insertGetId([
            'care_request_id' => $requestId, 'care_request_application_id' => $records['care_request_applications'],
            'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'cancelled',
        ]);

        Livewire::actingAs($admin)->test(UserShow::class, ['user' => $caregiver])
            ->call('deleteCaregiver')->assertHasErrors('delete')->assertSee('payment history')->assertNoRedirect();

        $this->assertDatabaseHas('users', ['id' => $caregiver->id]);
        $this->assertDatabaseHas('care_bookings', ['id' => $bookingId, 'care_request_application_id' => $records['care_request_applications']]);
        foreach ($records as $table => $id) {
            $this->assertDatabaseHas($table, ['id' => $id]);
        }
    }

    #[DataProvider('nonAdminRoles')]
    public function test_profile_delete_action_requires_an_administrator(string $role): void
    {
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $component = app(UserShow::class);
        $component->mount($caregiver);
        $this->actingAs(User::factory()->create(['role' => $role]));
        try {
            $component->deleteCaregiver();
            $this->fail('A non-administrator deleted a caregiver.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseHas('users', ['id' => $caregiver->id]);
    }

    public static function nonAdminRoles(): array
    {
        return [['caregiver'], ['family'], ['sales'], ['sdr'], ['customer_success']];
    }

    public function test_profile_action_is_hidden_and_rejected_for_staff_and_family_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['admin', 'sales', 'sdr', 'customer_success', 'family'] as $role) {
            $target = User::factory()->create(['role' => $role]);
            Livewire::actingAs($admin)->test(UserShow::class, ['user' => $target])
                ->assertDontSee('Delete caregiver account')->call('deleteCaregiver')->assertForbidden();
            $this->assertDatabaseHas('users', ['id' => $target->id]);
        }
    }

    public function test_support_tickets_opened_by_other_users_survive_caregiver_deletion(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $caregiver = User::factory()->create(['role' => 'caregiver']);
        $family = User::factory()->create(['role' => 'family']);
        $retained = $this->supportHistory($family);
        DB::table('support_tickets')->where('id', $retained['support_tickets'])->update([
            'counterparty_user_id' => $caregiver->id, 'last_public_message_sender_id' => $caregiver->id,
        ]);
        $replyId = DB::table('support_ticket_messages')->insertGetId([
            'support_ticket_id' => $retained['support_tickets'], 'sender_user_id' => $caregiver->id,
            'body' => 'Caregiver reply on the family ticket',
        ]);

        Livewire::actingAs($admin)->test(UserShow::class, ['user' => $caregiver])
            ->call('deleteCaregiver')->assertHasNoErrors()->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseMissing('users', ['id' => $caregiver->id]);
        foreach ($retained as $table => $id) {
            $this->assertDatabaseHas($table, ['id' => $id]);
        }
        $this->assertDatabaseHas('support_tickets', [
            'id' => $retained['support_tickets'], 'opener_user_id' => $family->id,
            'counterparty_user_id' => null, 'last_public_message_sender_id' => null,
        ]);
        $this->assertDatabaseHas('support_ticket_messages', [
            'id' => $replyId, 'sender_user_id' => null, 'body' => 'Caregiver reply on the family ticket',
        ]);
    }

    /** @return array<string, int|string> */
    private function supportHistory(User $opener): array
    {
        $records = [];
        $records['support_tickets'] = DB::table('support_tickets')->insertGetId([
            'opener_user_id' => $opener->id, 'status' => 'open', 'subject' => 'Account help', 'description' => 'Help with setup.',
        ]);
        $ticket = ['support_ticket_id' => $records['support_tickets']];
        $records['support_ticket_messages'] = DB::table('support_ticket_messages')->insertGetId($ticket + [
            'sender_user_id' => $opener->id, 'body' => 'A support conversation',
        ]);
        $records['support_ticket_activities'] = DB::table('support_ticket_activities')->insertGetId($ticket + [
            'actor_user_id' => $opener->id, 'action' => 'opened',
        ]);
        foreach ([
            'ai_support_request_drafts' => [],
            'ai_support_message_actions' => ['support_ticket_message_id' => $records['support_ticket_messages'], 'action_type' => 'navigate'],
            'ai_support_guided_tasks' => ['task_type' => 'profile', 'state' => 'active', 'navigation_target_id' => 'profile'],
            'ai_support_preparations' => [
                'contract_id' => 'profile', 'contract_version' => '1', 'state' => 'ready', 'navigation_target_id' => 'profile',
                'payload' => '{}', 'fields_hash' => hash('sha256', 'test'),
            ],
            'ai_support_goal_journeys' => [
                'journey_type' => 'profile', 'journey_version' => '1', 'state' => 'active', 'step_key' => 'start',
                'started_at' => now(), 'last_activity_at' => now(),
            ],
        ] as $table => $attributes) {
            $records[$table] = (string) Str::uuid();
            DB::table($table)->insert($ticket + $attributes + [
                'id' => $records[$table], 'actor_user_id' => $opener->id, 'expires_at' => now()->addDay(),
            ]);
        }

        return $records;
    }

    private function request(User $family): int
    {
        return DB::table('care_requests')->insertGetId([
            'family_user_id' => $family->id, 'title' => 'Care request', 'status' => 'open',
            'address_line1' => '123 Oak Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
        ]);
    }

    /** @return array<string, int> */
    private function recruitment(User $caregiver, User $family, int $requestId, User $admin): array
    {
        $records = [];
        $scope = ['care_request_id' => $requestId, 'caregiver_user_id' => $caregiver->id];
        $records['care_request_applications'] = DB::table('care_request_applications')->insertGetId($scope + ['status' => 'applied']);
        $participants = $scope + ['family_user_id' => $family->id, 'care_request_application_id' => $records['care_request_applications']];
        $records['care_request_conversations'] = DB::table('care_request_conversations')->insertGetId($participants);
        $records['care_request_invitations'] = DB::table('care_request_invitations')->insertGetId($participants + ['status' => 'pending']);
        $records['care_request_recruitments'] = DB::table('care_request_recruitments')->insertGetId($scope + ['status' => 'queued']);
        $thread = ['care_request_conversation_id' => $records['care_request_conversations']];
        foreach ([$caregiver, $family, $admin] as $sender) {
            $records['care_request_messages'] = DB::table('care_request_messages')->insertGetId($thread + [
                'sender_user_id' => $sender->id, 'body' => 'Recruitment message',
            ]);
        }
        $records['family_conversation_reads'] = DB::table('family_conversation_reads')->insertGetId($thread + ['user_id' => $family->id]);
        $rosterId = DB::table('caregiver_rosters')->insertGetId([
            'care_request_id' => $requestId, 'created_by_user_id' => $admin->id, 'request_fingerprint' => 'test',
        ]);
        $records['caregiver_roster_entries'] = DB::table('caregiver_roster_entries')->insertGetId([
            'caregiver_roster_id' => $rosterId, 'caregiver_user_id' => $caregiver->id, 'rank' => 1, 'action' => 'invite',
            'assessment' => '{}', 'evidence' => '{}', 'invitation_body' => 'Invitation', 'sms_body' => 'Message',
            'sms_request_key' => (string) Str::uuid(), 'care_request_invitation_id' => $records['care_request_invitations'],
        ]);

        return $records;
    }
}
