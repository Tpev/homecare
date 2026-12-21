<?php

use App\Services\MemoryCompetition;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

// Only this standalone CLI test server can move between days. No application route accepts a date override.
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'playwright') {
    exit(1);
}
$root = dirname(__DIR__, 2);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('~^/(?:fonts|images|memories)/[a-zA-Z0-9_./-]+\.(?:js|css|woff|jpg|webp|svg)$~D', $path) && ! str_contains($path, '..')) {
    return false;
}
define('LARAVEL_START', microtime(true));
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->instance(MemoryCompetition::class, new class extends MemoryCompetition
{
    public function today(): CarbonImmutable
    {
        $day = max(1, min(self::YEAR_LENGTH, (int) ($_SERVER['HTTP_X_TEST_DAY'] ?? 1)));

        return CarbonImmutable::parse(self::FIRST_DAY, self::ZONE)->addDays($day - 1);
    }
});
$app->handleRequest(Request::capture());
