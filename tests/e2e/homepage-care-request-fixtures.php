<?php

use App\Models\CaregiverProfile;
use App\Models\Language;
use App\Models\Skill;
use App\Models\User;
use App\Services\FamilyAccounts\FamilyAccountProvisioner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
$preview = PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'preview';
$port = ! $preview && getenv('APP_URL') === 'http://127.0.0.1:8043' ? 8043 : 8042;
$database = str_replace('\\', '/', $root.'/storage/app/homepage-care-request-'.($port === 8043 ? 'browser' : 'qa').'.sqlite');
$cache = str_replace('\\', '/', $root.'/storage/app/homepage-care-request-qa-config.php');
// A repeatable local preview, with the same isolated environment as the browser tests.
if ($preview) {
    foreach ([
        'APP_ENV' => 'testing', 'APP_URL' => 'http://127.0.0.1:8042', 'ASSET_URL' => 'http://127.0.0.1:8042', 'APP_DEBUG' => 'true',
        'APP_KEY' => 'base64:Y3VzdG9tZXItb25ib2FyZGluZy1xYS1rZXktMDAwMDA=', 'APP_CONFIG_CACHE' => $cache,
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '', 'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'database', 'SESSION_COOKIE' => 'homepage_care_request_qa_session', 'SESSION_SECURE_COOKIE' => 'false', 'SESSION_DOMAIN' => '127.0.0.1',
        'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'FILESYSTEM_DISK' => 'local',
        'STRIPE_BYPASS' => 'true', 'STRIPE_SECRET' => '', 'STRIPE_KEY' => '', 'DIDIT_BYPASS' => 'true',
        'TWILIO_BYPASS' => 'true', 'TWILIO_SMS_FROM' => '+19195550000', 'TWILIO_SMS_STATUS_CALLBACK_URL' => '', 'TWILIO_WEBHOOK_BASE_URL' => '',
        'SLACK_OPS_NOTIFICATIONS_ENABLED' => 'false', 'SLACK_OPS_WEBHOOK_URL' => '', 'AI_SUPPORT_PROVIDER_ENABLED' => 'false',
        'AI_SUPPORT_SAFETY_IDENTIFIER_SECRET' => 'homepage-care-request-browser-test-only',
        'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
    ] as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
}
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
    || ! in_array(getenv('APP_URL'), ['http://127.0.0.1:8042', 'http://127.0.0.1:8043'], true)
    || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $database
    || str_replace('\\', '/', (string) getenv('APP_CONFIG_CACHE')) !== $cache
    || getenv('DB_URL') !== '' || getenv('TWILIO_BYPASS') !== 'true' || getenv('STRIPE_BYPASS') !== 'true'
    || getenv('MAIL_MAILER') !== 'array' || is_file($cache)) {
    throw new RuntimeException('Homepage request preview requires its isolated database and simulated messaging.');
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
    'services.twilio.bypass' => true, 'services.stripe.bypass' => true,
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
if (! in_array($argv[1] ?? '', ['serve', 'preview'], true)) {
    throw new RuntimeException('Use the Playwright configuration, or run this file with preview.');
}
if (! is_file($database)) {
    touch($database);
}
Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('db:seed', ['--class' => \Database\Seeders\CareTaskSeeder::class, '--force' => true]);
$family = User::factory()->create(['name' => 'Taylor Test', 'email' => 'family.preview@example.test',
    'password' => 'CarePreview!2026', 'role' => 'family', 'email_verified_at' => now()]);
app(FamilyAccountProvisioner::class)->provisionOwner($family);
foreach (['Morgan', 'Alex', 'Sam'] as $index => $name) {
    $caregiver = User::factory()->create(['role' => 'caregiver', 'name' => $name.' Preview', 'city' => 'Durham', 'state' => 'NC']);
    $profile = CaregiverProfile::create(['user_id' => $caregiver->id, 'slug' => 'homepage-preview-'.$index, 'status' => 'active',
        'screening_initial_approved_at' => now(), 'identity_verified_at' => now(), 'background_check_verified_at' => now(),
        'insurance_status' => CaregiverProfile::INSURANCE_NO, 'years_experience' => 5,
        'bio' => 'Thoughtful support with everyday routines, companionship, and meals.', 'service_area_zip' => '27704',
        'service_radius_miles' => 25, 'is_accepting_new_clients' => true, 'platform_hourly_rate' => 30]);
    $profile->skills()->sync([Skill::firstOrCreate(['name' => 'Companionship'])->id]);
    $profile->languages()->sync([Language::firstOrCreate(['name' => 'English'])->id]);
    $profile->availabilities()->create(['day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '18:00']);
}
fwrite(STDOUT, "Local homepage preview: http://127.0.0.1:{$port}/#booking\nTest family: family.preview@example.test / CarePreview!2026\n");
$server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $root.'/public', __FILE__], $root);
$server->setTimeout(null);
exit($server->run(fn ($type, $buffer) => fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer)));
