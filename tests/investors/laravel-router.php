<?php

// This router is exclusively for the loopback PHP test server. It is never loaded by Laravel.
use App\Mail\Fundraising\FundraisingNotice;
use App\Mail\Fundraising\InvestorAccessCode;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

$run = getenv('LOLO_INVESTOR_TEST_ID');
if (PHP_SAPI !== 'cli-server' || ! preg_match('/^[a-f0-9]{32}$/D', (string) $run)
    || ($_SERVER['SERVER_NAME'] ?? '') !== '127.0.0.1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:'.$_SERVER['SERVER_PORT']) {
    http_response_code(404);
    exit;
}

$base = 'http://'.$_SERVER['HTTP_HOST'];
$path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
if (preg_match('~^/(?:build/assets|images|fonts)/[a-zA-Z0-9/_-][a-zA-Z0-9./_-]*\.(?:css|js|png|jpe?g|woff2?|svg|webp|avif)$~D', $path)
    && ! str_contains($path, '..')) {
    return false;
}
if (! preg_match('~^/(?:login|livewire/(?:livewire(?:\.min)?\.js|update)|tallstackui/(?:script|style)/[\w.-]+\.(?:js|css)|_test/inbox|admin/fundraising(?:/.*)?|investors?/[a-zA-Z0-9-]+(?:/.*)?)$~D', $path)) {
    http_response_code(404);
    exit;
}
if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== $base) {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__, 2);
$dir = $root.'/.tmp/investors-'.$run;
$database = $dir.'/test.sqlite';
if (! is_dir($dir)) {
    foreach (['framework/sessions', 'framework/cache/data', 'framework/views', 'logs'] as $folder) {
        mkdir($dir.'/'.$folder, 0700, true);
    }
    file_put_contents($dir.'/key', 'base64:'.base64_encode(random_bytes(32)));
    touch($database);
}

foreach ([
    'APP_ENV' => 'testing', 'APP_URL' => $base, 'APP_DEBUG' => 'false',
    'APP_KEY' => trim(file_get_contents($dir.'/key')),
    'APP_CONFIG_CACHE' => $dir.'/config.php', 'APP_ROUTES_CACHE' => $dir.'/routes.php',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '(null)',
    'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file', 'SESSION_COOKIE' => 'lolo_investors_'.substr($run, 0, 10),
    'SESSION_SECURE_COOKIE' => 'false', 'MAIL_MAILER' => 'array',
    'MAIL_FROM_ADDRESS' => 'investors@example.test', 'QUEUE_CONNECTION' => 'sync',
] as $name => $value) {
    $_SERVER[$name] = $_ENV[$name] = $value;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($dir);
$app->useStoragePath($dir);
$request = Request::capture();
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing') || config('mail.default') !== 'array'
    || DB::connection()->getDriverName() !== 'sqlite'
    || DB::connection()->getDatabaseName() !== $database) {
    throw new RuntimeException('Unexpected investor test environment.');
}
// This isolated fixture uses a different administrator from the live app.
config([
    'fundraising.founder_ids' => ['777'],
    'fundraising.notification_founder_id' => '777',
    'fundraising.notification_email' => 'founder@example.test',
]);
Vite::useHotFile($dir.'/hot');
if (! file_exists($dir.'/ready')) {
    DB::transaction(function () {
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, password TEXT, role TEXT, access_revoked_at DATETIME, remember_token TEXT, created_at DATETIME, updated_at DATETIME)');
        DB::statement('CREATE TABLE staff_access_blocks (kind TEXT, value TEXT)');
        DB::table('users')->insert([
            'id' => 777, 'name' => 'Test Founder', 'email' => 'founder@example.test',
            'password' => Hash::make('LocalRound-777'), 'role' => 'admin',
        ]);
        (require database_path('migrations/2026_12_18_180000_create_fundraising_tables.php'))->up();
    });
    touch($dir.'/ready');
}

// Codes stay in the requesting session. Notices are addressed to the recipient,
// which is generally a different browser from the one that triggered the email.
$mailbox = static fn (string $scope, string $email) => 'fixture.mail.'.$scope.'.'.hash('sha256', strtolower($email));
Event::listen(MessageSent::class, function (MessageSent $event) use ($request, $mailbox) {
    $class = $event->data['__laravel_mailable'] ?? null;
    $text = $event->message->getTextBody();
    if ($class === InvestorAccessCode::class && $request->routeIs('investors.access.send', 'legacy.investors.access.send')) {
        $request->session()->put('test.codes.'.$request->route('roundId'), $text);

        return;
    }

    $to = $event->message->getTo();
    if ($class !== FundraisingNotice::class || count($to) !== 1 || ! is_string($text)) {
        return;
    }
    $kind = $event->data['kind'] ?? null;
    if (in_array($kind, [FundraisingNotice::REQUEST, FundraisingNotice::RESERVATION], true)) {
        $scope = 'founder';
    } elseif ($kind === FundraisingNotice::APPROVED
        && preg_match('~/investor/([a-zA-Z0-9-]+)\?returning=1~', $event->data['url'], $match)) {
        $scope = 'investor.'.$match[1];
    } else {
        return;
    }
    $key = $mailbox($scope, $to[0]->getAddress());
    Cache::put($key, array_slice([$text, ...Cache::get($key, [])], 0, 20), 3600);
});
Route::middleware('web')->get('/_test/inbox', function (Request $request) use ($mailbox) {
    $messages = [];
    $session = $request->session();
    foreach ($session->get('fundraising.challenges', []) as $round => $challenge) {
        if ($challenge['expires'] > time() && $session->has('test.codes.'.$round)) {
            $messages[] = $session->get('test.codes.'.$round);
        }
    }
    $user = $request->user();
    if ($user?->isAdministrator() && in_array((string) $user->getKey(), config('fundraising.founder_ids'), true)) {
        array_push($messages, ...Cache::get($mailbox('founder', $user->email), []));
    }
    foreach ($session->get('fundraising.investors', []) as $round => $id) {
        $email = DB::table('fundraising_investors')
            ->where(['round_id' => $round, 'id' => $id, 'status' => 'approved'])->value('email');
        if ($email) {
            array_push($messages, ...Cache::get($mailbox('investor.'.$round, $email), []));
        }
    }

    return response($messages ? implode("\n---\n\n", $messages) : 'No mail in this browser session.', 200, [
        'Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store, private',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
    ]);
});

// Keep the normal staff sign-in form and send this fixture account to fundraising instead of CRM.
Route::getRoutes()->getByName('login')->middleware(LocalInvestorDestination::class);
class LocalInvestorDestination
{
    public function handle(Request $request, Closure $next)
    {
        $request->session()->put('url.intended', route('fundraising.manage'));

        return $next($request);
    }
}

$response = $kernel->handle($request);
$response->headers->set('X-LoLo-Investor-Test', 'isolated');
if ($path === '/login') {
    $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; frame-ancestors 'none'");
}
$response->send();
$kernel->terminate($request, $response);
