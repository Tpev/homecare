<?php

use App\Models\CaregiverProfile;
use App\Models\CarePlan;
use App\Models\CareTask;
use App\Models\FamilyCaregiverFavorite;
use App\Models\Language;
use App\Models\Skill;
use App\Models\User;
use App\Services\CustomerCare\ManagedCareService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
$database = str_replace('\\', '/', $root.'/storage/app/cs-invite-sms-qa.sqlite');
$cache = str_replace('\\', '/', $root.'/storage/app/cs-invite-sms-qa-config.php');
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
    || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $database
    || str_replace('\\', '/', (string) getenv('APP_CONFIG_CACHE')) !== $cache
    || getenv('DB_URL') !== '' || getenv('TWILIO_BYPASS') !== 'true'
    || getenv('MAIL_MAILER') !== 'array' || is_file($cache)) {
    throw new RuntimeException('SMS invitation browser tests require their isolated database and simulated messaging.');
}
if (PHP_SAPI === 'cli-server') {
    $requestPath = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    $public = realpath($root.'/public');
    $file = realpath($root.'/public'.$requestPath);
    if ($file && $public && str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $public).'/')
        && is_file($file) && pathinfo($file, PATHINFO_EXTENSION) !== 'php') {
        return false;
    }
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.connections.sqlite.url' => null, 'database.connections.sqlite.database' => $database,
    'services.twilio.bypass' => true, 'services.twilio.sms_from' => '+19195550000',
    'services.slack.ops.enabled' => false, 'marketplace.ops_alert_recipients' => [],
    'marketplace.caregiver_prelaunch_mode' => false]);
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
    throw new RuntimeException('Run through playwright.cs-invite-sms.config.ts.');
}
if (! is_file($database)) {
    touch($database);
}
Artisan::call('migrate:fresh', ['--force' => true]);
$actor = User::factory()->create(['name' => 'SMS Customer Success QA', 'email' => 'cs.sms@example.test',
    'password' => 'InviteSmsQA!2026', 'role' => 'customer_success', 'email_verified_at' => now()]);
foreach (['desktop', 'mobile'] as $index => $variant) {
    $family = User::factory()->create(['role' => 'family', 'name' => 'QA Family '.$variant]);
    $caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Morgan '.$variant, 'city' => 'Durham', 'state' => 'NC',
        'phone' => '+1919555120'.($index + 1), 'sms_opt_in' => true]);
    $profile = CaregiverProfile::create(['user_id' => $caregiver->id, 'slug' => 'invite-sms-'.$variant, 'status' => 'active',
        'screening_initial_approved_at' => now(), 'identity_verified_at' => now(), 'years_experience' => 5,
        'bio' => 'Experienced with companionship and personal care.', 'service_area_zip' => '27704',
        'service_radius_miles' => 20, 'is_accepting_new_clients' => true]);
    $profile->skills()->sync([Skill::firstOrCreate(['name' => 'Personal care'])->id]);
    $profile->languages()->sync([Language::firstOrCreate(['name' => 'English'])->id]);
    $request = app(ManagedCareService::class)->save($actor, $family, [
        'request_key' => (string) Str::uuid(), 'title' => 'Recurring morning care', 'scope_of_work' => 'Help with morning routine.',
        'recipient_name' => 'QA Recipient', 'address_line1' => '100 Test Street', 'city' => 'Durham', 'state' => 'NC', 'zip' => '27704',
        'request_type' => 'recurring', 'recurring_starts_on' => now()->addWeek()->startOfWeek()->toDateString(),
        'recurring_days' => [1, 3, 5], 'recurring_start_time' => '08:00', 'recurring_end_time' => '10:00', 'status' => 'open',
        'tasks' => [CareTask::firstOrCreate(['name' => 'Bathing'])->id, CareTask::firstOrCreate(['name' => 'Meal preparation'])->id],
    ]);
    $request->forceFill(['caregiver_pay_override_cents' => 3000, 'caregiver_pay_key' => (string) Str::uuid()])->save();
    FamilyCaregiverFavorite::create(['family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id]);
    CarePlan::create(['family_user_id' => $family->id, 'caregiver_user_id' => $caregiver->id, 'status' => 'active', 'title' => 'Existing afternoon care',
        'schedule_days' => [1], 'schedule_start_time' => '16:00', 'schedule_end_time' => '18:00',
        'starts_on' => $request->recurring_starts_on, 'timezone' => config('app.timezone'), 'hourly_rate' => 28]);
}
$server = new Process([PHP_BINARY, '-S', '127.0.0.1:8034', '-t', $root.'/public', __FILE__], $root);
$server->setTimeout(null);
exit($server->run(fn ($type, $buffer) => fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer)));
