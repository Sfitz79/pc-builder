<?php
/**
 * HOW MANY QUERIES DOES ONE recommend() COST?
 *
 * The question behind the outage. If one engine call is cheap, a 324-call sweep is
 * cheap; if it is not, the sweep was never safe against a free-tier quota and the
 * real fix is to make the generator read the catalogue ONCE into memory instead of
 * asking the database for the same rows a few hundred times.
 *
 * Measured on the local SQLite fixture, because the QUANTITY is engine behaviour -
 * the same code path, the same number of round trips - not a property of one
 * database. The absolute per-row cost differs on Neon; the shape does not.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::connection()->enableQueryLog();

$recommendations = app(App\Services\AIRecommendationService::class);

$calls = [];
foreach ([[1200, 'gaming', '1080p'], [1600, 'gaming', '1440p'], [2400, 'gaming', '4k']] as [$budget, $purpose, $tier]) {
    $before = count(DB::getQueryLog());
    $parts = 'ERROR';
    try {
        $result = $recommendations->recommend((float) $budget, $purpose, $tier);
        $parts = count($result['components'] ?? []);
    } catch (Throwable $e) {
        // reported below
    }
    $after = count(DB::getQueryLog());
    $calls[] = sprintf('recommend(%d, %s, %s) -> %s parts, %d queries', $budget, $purpose, $tier, $parts, $after - $before);
}
foreach ($calls as $c) {
    echo $c . PHP_EOL;
}

$total = count(DB::getQueryLog());
$mean = (int) round($total / max(1, count($calls)));
echo PHP_EOL . sprintf('TOTAL for %d engine calls: %d queries (mean %d per call)', count($calls), $total, $mean) . PHP_EOL;
echo 'The sweep that exhausted the quota ran 27 budgets x 12 cells = 324 engine calls.' . PHP_EOL;
echo sprintf('At this mean, that is roughly %d queries.', $mean * 324) . PHP_EOL;