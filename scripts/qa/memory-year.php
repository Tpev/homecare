<?php

// This standalone review copy contains future answers. Never serve it through the app.
use App\Services\MemoryCompetition;
use App\Services\MemoryPuzzles;
use Carbon\CarbonImmutable;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';

$games = (require config_path('memories.php'))['games'];
$bank = new MemoryPuzzles;
$competition = new MemoryCompetition;
$start = CarbonImmutable::parse(MemoryCompetition::FIRST_DAY, MemoryCompetition::ZONE);
$days = [];
for ($i = 0; $i < MemoryCompetition::YEAR_LENGTH; $i++) {
    $day = $start->addDays($i);
    $date = $day->toDateString();
    $game = $competition->game($day);
    $days[] = [
        'number' => $i + 1, 'date' => $date, 'label' => $day->format('D, M j, Y'), 'game' => $game,
        'tip' => $bank->tip($date), 'puzzle' => $bank->forDay($game, $date),
    ];
}

function asData(string $file, string $mime): string
{
    if (! is_file($file)) {
        throw new RuntimeException("Missing offline asset $file");
    }

    return "data:$mime;base64,".base64_encode(file_get_contents($file));
}

function forBrowser(array $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
}

// Native module imports keep this copy playable from disk with no network or server.
$dir = public_path('memories');
$art = [];
foreach (glob("$dir/art/*.webp") as $file) {
    $key = pathinfo($file, PATHINFO_FILENAME);
    if (! str_starts_with($key, 'hero-')) {
        $art[$key] = asData($file, 'image/webp');
    }
}
$art['back'] = asData("$dir/flower.svg", 'image/svg+xml');
$imports = [];
foreach (['week', 'bee-trail', 'timeline', 'postcard', 'games', 'assets'] as $name) {
    $code = $name === 'assets'
        ? 'const art = JSON.parse(document.getElementById("art").textContent);
           export const artwork = name => art[name];
           export const cardBack = art.back;'
        : file_get_contents("$dir/$name.js");
    $code = preg_replace("~from '\./([a-z-]+)\.js(?:\?v=\d+)?'~", "from 'memories/$1'", $code);
    $imports["memories/$name"] = 'data:text/javascript;charset=utf-8;base64,'.base64_encode($code);
}
$style = preg_replace_callback('~url\(/fonts/([^)]+)\)~',
    fn ($match) => 'url('.asData(public_path('fonts/'.$match[1]), 'font/woff').')',
    file_get_contents("$dir/style.css").file_get_contents("$dir/bee-trail.css"));
$blade = file_get_contents(resource_path('views/play-for-memories.blade.php'));
if (! preg_match('~<svg [^>]+class="icons"[^>]*>.*?</svg>~s', $blade, $icons)) {
    throw new RuntimeException('Missing game icons');
}
$logo = asData(public_path('images/marketing/lolo/lolo-wordmark-evergreen.svg'), 'image/svg+xml');
$folder = base_path('outputs/play-for-memories');
if (! is_dir($folder)) {
    mkdir($folder, 0755, true);
}
$file = "$folder/Year-in-Review.html";
ob_start();
require __DIR__.'/memory-year.view.php';
if (file_put_contents($file, ob_get_clean()) === false) {
    throw new RuntimeException("Could not write $file");
}
echo 'Packaged '.count($days)." days in $file\n";
