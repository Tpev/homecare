<?php

use App\Models\CaregiverProfile;
use App\Models\Lead;
use App\Models\SmsMessage;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\Process\Process;

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$database = $root.'/storage/app/contact-center-qa.sqlite';
$mobile = $root.'/storage/app/contact-center-qa-mobile.sqlite';
$cache = $root.'/storage/app/contact-center-qa-config.php';
$hot = $root.'/storage/app/contact-center-qa.hot';
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
    || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $database
    || str_replace('\\', '/', (string) getenv('APP_CONFIG_CACHE')) !== $cache
    || (string) getenv('DB_URL') !== '' || getenv('TWILIO_BYPASS') !== 'true'
    || getenv('MAIL_MAILER') !== 'array' || is_file($cache) || is_file($hot)
    || is_link($database) || is_link($mobile)) {
    throw new RuntimeException('Contact Center tests require isolated SQLite fixtures and simulated messaging.');
}
if (PHP_SAPI === 'cli-server') {
    $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    $file = realpath($root.'/public'.$path);
    if ($file && str_starts_with(str_replace('\\', '/', $file), $root.'/public/')
        && is_file($file) && pathinfo($file, PATHINFO_EXTENSION) !== 'php') {
        return false;
    }
    if (($_SERVER['HTTP_X_CONTACT_CENTER_DEVICE'] ?? '') === 'mobile') {
        $database = $mobile;
    }
} elseif (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== 'serve') {
    throw new RuntimeException('Run through playwright.contact-center.config.ts.');
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$line = '+16175550100';
config([
    'database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
    'database.connections.sqlite.database' => $database,
    'filesystems.disks.local.root' => $root.'/storage/framework/testing/disks/contact-center-browser',
    'filesystems.disks.tmp-for-tests' => ['driver' => 'local', 'root' => $root.'/storage/framework/testing/disks/contact-center-uploads'],
    'services.twilio.bypass' => true, 'services.twilio.sms_from' => $line,
    'services.twilio.account_sid' => '', 'services.twilio.auth_token' => '',
    'services.slack.ops.enabled' => false, 'marketplace.ops_alert_recipients' => [],
]);
DB::purge('sqlite');
Vite::useHotFile($hot);
Mail::fake();
Notification::fake();
Http::preventStrayRequests();
if (PHP_SAPI === 'cli-server') {
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root.'/public/index.php';
    $app->handleRequest(Request::capture());

    return;
}

if (! is_file($database)) {
    touch($database);
}
if (DB::connection()->getDatabaseName() !== $database || Artisan::call('migrate:fresh', ['--database' => 'sqlite', '--force' => true])) {
    throw new RuntimeException('Could not prepare the isolated Contact Center database.');
}

$alex = User::factory()->create(['role' => 'customer_success', 'name' => 'Alex Rivera',
    'email' => 'alex@contact-center.example.test', 'password' => 'ContactCenter!2026']);
$jordan = User::factory()->create(['role' => 'admin', 'name' => 'Jordan Ellis', 'email' => 'jordan@contact-center.example.test']);
User::factory()->create(['role' => 'family', 'name' => 'Maya Chen', 'phone' => '(617) 555-0142', 'email' => 'maya@example.test']);
$caregiver = User::factory()->create(['role' => 'caregiver', 'name' => 'Nina Brooks', 'phone' => '617-555-0118',
    'email' => 'nina@example.test', 'city' => 'Cambridge', 'state' => 'MA']);
CaregiverProfile::create(['user_id' => $caregiver->id, 'status' => 'active', 'service_area_zip' => '02139',
    'screening_initial_approved_at' => now(), 'years_experience' => 6]);
$lead = Lead::create(['lead_type' => Lead::TYPE_FAMILY, 'name' => 'Luis Ortiz', 'email' => 'luis@example.test',
    'phone' => '+1 617 555 0139', 'location' => 'Boston, MA', 'status' => 'contacted', 'source' => 'manual_crm']);
User::factory()->create(['role' => 'family', 'name' => 'Helen Price', 'phone' => '6175550116', 'email' => 'helen@example.test']);
User::factory()->create(['role' => 'family', 'name' => 'Sam Parker', 'phone' => '6175550188', 'email' => 'sam@example.test']);
User::factory()->create(['role' => 'caregiver', 'name' => 'Casey Parker', 'phone' => '6175550188', 'email' => 'casey@example.test']);
DB::table('contact_center_contacts')->insert(['phone' => '+16175550163', 'name' => 'Harbor Senior Center',
    'type' => 'other', 'updated_by' => $alex->id, 'created_at' => now(), 'updated_at' => now()]);

// Each entry gives the minutes before now, the sender (null for inbound), and the text.
$now = now();
$conversation = function (string $number, array $texts, array $links = []) use ($line, $now): void {
    $incomingId = null;
    foreach ($texts as [$minutes, $sender, $body]) {
        $at = $now->copy()->subMinutes($minutes);
        $sms = SmsMessage::forceCreate($links + [
            'direction' => $sender ? 'outgoing' : 'incoming', 'status' => $sender ? 'delivered' : 'received',
            'from_phone' => $sender ? $line : $number, 'to_phone' => $sender ? $number : $line,
            'body' => $body, 'sent_by_user_id' => $sender?->id, 'sent_at' => $sender ? $at : null,
            'received_at' => $sender ? null : $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        if (! $sender) {
            $incomingId = $sms->id;
        }
    }
    if ($sender && $incomingId) {
        DB::table('contact_center_threads')->insert(['line_phone' => $line, 'contact_phone' => $number,
            'resolved_through_id' => $incomingId, 'updated_by' => $sender->id, 'created_at' => $at, 'updated_at' => $at]);
    }
};
$conversation('+16175550142', [
    [42, null, 'Hi! Could we move Mom’s Thursday visit to the morning?'],
    [39, $alex, 'Hi Maya, I can check with Nina. What time would work best?'],
    [33, null, 'Around 9 would be perfect. She has an appointment after lunch.'],
    [16, $jordan, 'Nina just confirmed. I moved the visit to Thursday at 9 AM.'],
    [3, null, 'Thank you! Can we keep that time next week too?'],
]);
$conversation('+16175550118', [
    [32, $alex, 'Would 9 AM on Thursday work for you?'],
    [19, null, 'Yes, I can be there at 9.'],
    [13, $alex, 'Thanks, Nina! Your schedule is updated.'],
], ['caregiver_user_id' => $caregiver->id]);
$conversation('+16175550139', [
    [81, $alex, 'Hi Luis, what would you like to know about care at home?'],
    [26, null, 'Do you offer visits on weekends?'],
], ['lead_id' => $lead->id]);
$conversation('+16175550174', [
    [58, null, 'Hi, I’m calling about care for my dad. Could we talk this afternoon?'],
]);
$conversation('+16175550116', [
    [195, null, 'Is the Tuesday visit still on?'],
    [170, $jordan, 'Yes, we’ll see you on Tuesday at 2 PM.'],
]);
$conversation('+16175550163', [
    [1460, null, 'Could you send us your updated brochure?'],
    [1440, $alex, 'Of course! I sent it to the front desk.'],
]);
$conversation('+16175550188', [
    [1800, null, 'We share this phone. Please ask for Sam when you call.'],
]);

// Each viewport starts with the same inbox, independently of tags and replies in the other run.
DB::disconnect('sqlite');
if (! copy($database, $mobile)) {
    throw new RuntimeException('Could not isolate mobile browser data.');
}
$server = new Process([PHP_BINARY, '-S', '127.0.0.1:8059', '-t', $root.'/public', __FILE__], $root);
$server->setTimeout(null);
exit($server->run(fn ($type, $buffer) => fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer)));
