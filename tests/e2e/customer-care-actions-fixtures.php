<?php

use App\Models\CareBooking;
use App\Models\CareRequest;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
$database = str_replace('\\', '/', $root.'/storage/app/customer-care-actions-qa.sqlite');
$cache = str_replace('\\', '/', $root.'/storage/app/customer-care-actions-qa-config.php');

// These checks run before Laravel loads any environment or touches a database.
if (getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'sqlite'
    || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $database
    || str_replace('\\', '/', (string) getenv('APP_CONFIG_CACHE')) !== $cache
    || getenv('DB_URL') !== ''
    || getenv('STRIPE_BYPASS') !== 'true'
    || getenv('MAIL_MAILER') !== 'array'
    || is_file($cache)
) {
    throw new RuntimeException('Customer care actions QA requires its isolated SQLite database and uncached testing environment.');
}

if (PHP_SAPI === 'cli-server') {
    $requestPath = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    $public = realpath($root.'/public');
    $file = realpath($root.'/public'.$requestPath);

    if ($file && $public
        && str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $public).'/')
        && is_file($file)
        && pathinfo($file, PATHINFO_EXTENSION) !== 'php'
    ) {
        return false;
    }
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || config('database.default') !== 'sqlite') {
    throw new RuntimeException('Unexpected application environment in customer care actions QA.');
}

config([
    'database.connections.sqlite.url' => null,
    'database.connections.sqlite.database' => $database,
    'mail.default' => 'array',
    'services.stripe.bypass' => true,
    'services.stripe.secret' => null,
    'services.stripe.publishable_key' => null,
    'services.twilio.bypass' => true,
    'services.twilio.sms_from' => '+19195550101',
    'services.slack.ops.enabled' => false,
    'marketplace.ops_alert_recipients' => [],
    'marketplace.caregiver_prelaunch_mode' => false,
]);

// All outbound notifications and Laravel HTTP calls stay in this process.
Mail::fake();
Notification::fake();
Http::preventStrayRequests();

if (PHP_SAPI === 'cli-server') {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root.'/public/index.php';
    $app->handleRequest(Request::capture());

    return;
}

if (($argv[1] ?? '') !== 'serve') {
    throw new RuntimeException('Run this guarded fixture through playwright.customer-care-actions.config.ts.');
}

if (! is_file($database)) {
    touch($database);
}

Artisan::call('migrate:fresh', ['--force' => true]);
fwrite(STDOUT, Artisan::output());

foreach (['admin', 'customer_success'] as $role) {
    User::factory()->create(['name' => 'Quick Actions '.$role, 'email' => $role.'@example.test', 'password' => 'CustomerCareQA!2026', 'role' => $role]);
    foreach (['desktop', 'mobile'] as $device) {
        $family = User::factory()->create(['role' => 'family', 'email' => 'family.pay.'.$role.'.'.$device.'@example.test', 'password' => 'CustomerCareQA!2026']);
        $stale = CareRequest::create(['family_user_id' => $family->id, 'title' => 'Cleanup '.$role.' '.$device,
            'request_type' => 'one_time', 'status' => 'filled', 'staff_managed' => false,
            'requested_start_at' => now()->subDays(7), 'requested_end_at' => now()->subDays(7)->addHour(),
            'address_line1' => '123 Test Road', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        CareBooking::create(['care_request_id' => $stale->id, 'family_account_id' => $stale->family_account_id,
            'family_user_id' => $family->id, 'caregiver_user_id' => User::factory()->create(['role' => 'caregiver',
                'name' => 'Cleanup '.$role.' '.$device])->id, 'status' => 'scheduled',
            'scheduled_start_at' => $stale->requested_start_at, 'scheduled_end_at' => $stale->requested_end_at]);
        $caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Alex Caregiver']);
        App\Models\CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'platform_hourly_rate' => 30]);
        foreach (['one_time', 'recurring'] as $type) {
            $familyRequest = CareRequest::create(['family_user_id' => $family->id, 'created_by_user_id' => $family->id,
                'title' => 'Family pay '.$type.' '.$role.' '.$device, 'scope_of_work' => 'Companionship.', 'request_type' => $type, 'status' => 'open',
                'requested_start_at' => $type === 'one_time' ? now()->addDays(2)->setTime(10, 0) : null,
                'requested_end_at' => $type === 'one_time' ? now()->addDays(2)->setTime(12, 0) : null,
                'recurring_days' => $type === 'recurring' ? [1, 3] : null,
                'recurring_start_time' => $type === 'recurring' ? '10:00' : null, 'recurring_end_time' => $type === 'recurring' ? '12:00' : null,
                'recurring_starts_on' => $type === 'recurring' ? now()->addDay()->toDateString() : null,
                'address_line1' => '123 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
            $familyRequest->recipient()->create(['full_name' => 'Pat Family', 'relationship_to_family' => 'Parent']);
            $familyRequest->tasks()->attach(App\Models\CareTask::firstOrCreate(['name' => 'Companionship'])->id);
            $familyRequest->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'applied', 'proposed_rate' => 24]);
        }
        $request = CareRequest::create(['family_user_id' => $family->id, 'title' => 'Quick care '.$role.' '.$device, 'scope_of_work' => 'Help at home.', 'request_type' => 'one_time', 'status' => 'filled', 'staff_managed' => true,
            'requested_start_at' => now()->addDay()->setTime(10, 0), 'requested_end_at' => now()->addDay()->setTime(12, 0),
            'address_line1' => '123 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601']);
        $request->recipient()->create(['full_name' => 'Pat Family', 'relationship_to_family' => 'Parent']);
        $request->tasks()->attach(App\Models\CareTask::firstOrCreate(['name' => 'Companionship'])->id);
        $application = $request->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 30]);
        CareBooking::create(['care_request_id' => $request->id, 'care_request_application_id' => $application->id,
            'family_user_id' => $family->id, 'family_account_id' => $request->family_account_id, 'caregiver_user_id' => $caregiver->id,
            'status' => 'scheduled', 'scheduled_start_at' => $request->requested_start_at, 'scheduled_end_at' => $request->requested_end_at]);

        foreach (['authorization', 'payment'] as $purpose) {
            $family->update(['phone' => '+19195550112', 'name' => 'Sarah Parker']);
            $recoveryRequest = $request->replicate()->unsetRelations();
            $recoveryRequest->forceFill(['title' => 'Payment recovery '.$purpose.' '.$role.' '.$device, 'staff_managed' => false])->save();
            $recoveryApplication = $recoveryRequest->applications()->create(['caregiver_user_id' => $caregiver->id, 'status' => 'hired', 'proposed_rate' => 24]);
            $recoveryBooking = CareBooking::create(['care_request_id' => $recoveryRequest->id, 'care_request_application_id' => $recoveryApplication->id,
                'family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id, 'status' => $purpose === 'payment' ? 'completed' : 'scheduled',
                'scheduled_start_at' => $purpose === 'payment' ? now()->subDay()->setTime(10, 0) : now()->addDay()->setTime(10, 0),
                'scheduled_end_at' => $purpose === 'payment' ? now()->subDay()->setTime(12, 0) : now()->addDay()->setTime(12, 0),
                'expected_minutes' => 120, 'worked_minutes' => $purpose === 'payment' ? 120 : null,
                'timesheet_submitted_at' => $purpose === 'payment' ? now()->subDay()->setTime(12, 0) : null]);
            App\Models\CareBookingPayment::create(['care_booking_id' => $recoveryBooking->id, 'family_user_id' => $family->id,
                'caregiver_user_id' => $caregiver->id, 'status' => 'failed', 'currency' => 'usd', 'stripe_customer_id' => 'cus_recovery_qa']);
        }

        $scheduleCaregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Jordan Updated Schedule']);
        App\Models\CaregiverProfile::create(['user_id' => $scheduleCaregiver->id, 'status' => 'active', 'platform_hourly_rate' => 28,
            'screening_initial_approved_at' => now()]);
        $changed = $request->replicate()->unsetRelations();
        $changed->forceFill(['title' => 'Changed schedule '.$role.' '.$device, 'request_type' => 'recurring', 'status' => 'open',
            'requested_start_at' => null, 'requested_end_at' => null, 'recurring_days' => [1, 3],
            'recurring_start_time' => '08:00', 'recurring_end_time' => '10:00', 'recurring_starts_on' => now()->toDateString()])->save();
        $changed->recipient()->create(['full_name' => 'Schedule Family', 'relationship_to_family' => 'Parent']);
        $changed->tasks()->sync($request->tasks->modelKeys());
        $shared = app(App\Services\RegularCare\SharedCareService::class);
        $changed->applications()->create(['caregiver_user_id' => $scheduleCaregiver->id, 'status' => 'shortlisted', 'proposed_rate' => 28,
            'selected_days' => [1, 3], 'offered_schedule' => $shared->offer($changed, [1, 3]), 'schedule_fingerprint' => $shared->fingerprint($changed)]);
        $changed->update(['recurring_start_time' => '17:00', 'recurring_end_time' => '19:00']);

        $weekdayCaregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Morgan Weekday '.str_replace('_', ' ', $role).' '.$device]);
        $weekdayProfile = App\Models\CaregiverProfile::create(['user_id' => $weekdayCaregiver->id,
            'slug' => 'weekday-'.$weekdayCaregiver->id, 'status' => 'active', 'platform_hourly_rate' => 28,
            'screening_initial_approved_at' => now(), 'identity_verified_at' => now(), 'years_experience' => 5,
            'bio' => 'Experienced caregiver offering companionship and practical help.',
            'service_area_zip' => '27601', 'service_radius_miles' => 10, 'is_accepting_new_clients' => true]);
        $weekdayProfile->skills()->sync([App\Models\Skill::firstOrCreate(['name' => 'Companionship'])->id]);
        $weekdayProfile->languages()->sync([App\Models\Language::firstOrCreate(['name' => 'English'])->id]);
        $weekdayProfile->availabilities()->create(['day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '18:00']);
        $weekdayRequest = $changed->replicate()->unsetRelations();
        $weekdayRequest->forceFill(['title' => 'Weekday shifts '.$role.' '.$device, 'recurring_days' => [1, 3, 5],
            'recurring_start_time' => '08:00', 'recurring_end_time' => '10:00'])->save();
        $weekdayRequest->recipient()->create(['full_name' => 'Weekday Family', 'relationship_to_family' => 'Parent']);
        $weekdayRequest->tasks()->sync($request->tasks->modelKeys());
        $occupiedCustomer = User::factory()->create(['role' => 'family', 'name' => 'Jordan Customer '.$role.' '.$device]);
        App\Models\CarePlan::create(['family_user_id' => $occupiedCustomer->id, 'caregiver_user_id' => $weekdayCaregiver->id,
            'status' => 'active', 'title' => 'Existing afternoon commitment', 'starts_on' => now()->toDateString(),
            'timezone' => config('app.timezone'), 'schedule_days' => [1, 5],
            'schedule_start_time' => '16:00', 'schedule_end_time' => '18:00', 'hourly_rate' => 28]);

        $removal = $changed->replicate()->unsetRelations();
        $removal->forceFill(['title' => 'End and remove '.$role.' '.$device, 'recurring_days' => [2, 4],
            'recurring_start_time' => '10:00', 'recurring_end_time' => '12:00'])->save();
        $removalApplication = $removal->applications()->create(['caregiver_user_id' => $scheduleCaregiver->id,
            'status' => 'applied', 'proposed_rate' => 28]);
        $removalPlan = app(App\Services\RegularCare\CarePlanService::class)
            ->activateFromRecurringRequest($removal, $removalApplication, $family);
        $removalPlan->generatedBookings()->firstOrFail()->update([
            'scheduled_start_at' => now()->subDays(3)->setTime(10, 0), 'scheduled_end_at' => now()->subDays(3)->setTime(12, 0),
        ]);
    }
}
fwrite(STDOUT, "Customer care actions synthetic fixtures ready; external services are disabled.\n");
$server = new Process([
    PHP_BINARY,
    '-S', '127.0.0.1:8021',
    '-t', $root.'/public',
    __FILE__,
], $root, timeout: null);
$server->run(static function (string $type, string $buffer): void {
    foreach (explode("\n", $buffer) as $line) {
        if ($line !== '' && ! preg_match('/^\[[^\]]+\] 127\.0\.0\.1:[0-9]+ (?:Accepted|Closing|\[[0-9]+\]:)/', $line)) {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $line."\n");
        }
    }
});
exit($server->getExitCode() ?? 1);
