<?php
/**
 * READ-ONLY production read of the 8 components of PCTechGuy Apex 4K #3.
 * Loads .env.production.neon BEFORE bootstrap so the pgsql connection is Neon.
 */
declare(strict_types=1);

$envFile = __DIR__ . '/.env.production.neon';
if (! is_file($envFile)) { fwrite(STDERR, "no .env.production.neon\n"); exit(1); }

foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#') { continue; }
    if (str_starts_with($line, 'export ')) { $line = substr($line, 7); }
    if (! str_contains($line, '=')) { continue; }
    [$k, $v] = explode('=', $line, 2);
    $k = trim($k);
    $v = trim($v, " \t\n\r\0\x0B\"'");
    putenv("$k=$v");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
putenv('DB_CONNECTION=pgsql');
$_ENV['DB_CONNECTION'] = 'pgsql';
$_SERVER['DB_CONNECTION'] = 'pgsql';

require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/scripts/genie-prod-guard.php';

use Illuminate\Support\Facades\DB;

$host = DB::connection()->getConfig('host');
echo "PRODUCTION DB: {$host} / " . DB::connection()->getDatabaseName() . "\n";
echo 'components count = ' . DB::table('components')->count() . "\n\n";

$ids = [38987, 40095, 40584, 40811, 41160, 41334, 39898, 39372];
$rows = DB::table('components')->whereIn('id', $ids)->get()->keyBy('id');
$cats = DB::table('categories')->get()->keyBy('id');

$sum = 0.0;
$cols = DB::getSchemaBuilder()->getColumnListing('components');
echo 'component columns: ' . implode(', ', $cols) . "\n\n";
$get = function ($row, $key) use ($cols) {
    return in_array($key, $cols, true) ? $row->{$key} : null;
};
foreach ($ids as $id) {
    $r = $rows->get($id);
    if (! $r) { echo "$id | MISSING\n"; continue; }
    $sum += (float) $r->price;
    $c = $cats[$r->category_id] ?? null;
    echo str_pad((string) $id, 7) . ' | ' . str_pad((string) ($c->slug ?? '?'), 12) . ' | ' . $r->name . "\n";
    echo '    price   : ' . $r->price . '   currency: ' . ($get($r, 'currency') ?? '-') . '   checked: ' . ($get($r, 'price_checked_at') ?? '-') . "\n";
    echo '    active  : ' . (int) $get($r, 'active') . '  stock: ' . ($get($r, 'stock') ?? '-') . '  mfr: ' . ($get($r, 'manufacturer') ?? '-') . '  sku: ' . ($get($r, 'sku') ?? '-') . "\n";
    echo '    wattage : ' . ($get($r, 'wattage') ?? '-') . '  socket: ' . ($get($r, 'socket') ?? '-') . '  chipset: ' . ($get($r, 'chipset') ?? '-') . "\n";
    $specs = json_decode($get($r, 'specs') ?? '{}', true) ?: [];
    echo '    specs   : ' . json_encode($specs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    echo '    ppp     : ' . ($get($r, 'pcpartpicker_url') ?? $get($r, 'source_url') ?? '-') . "\n";
    echo '    image   : ' . ($get($r, 'image_url') ?? '-') . "\n";
    echo "    ---\n";
}
echo "SUM of live prices = " . number_format($sum, 2, '.', '') . "\n";
$parts = $sum;
$del = (float) config('pricing.build_delivery', 250);
$margin = (float) config('pricing.margin_rate', 0.05);
$fee = (float) config('pricing.merchant_fee_rate', 0.03);
echo "config: delivery={$del} margin={$margin} fee={$fee}\n";
echo 'complete price = ' . number_format((($parts + $del) * (1 + $margin)) / (1 - $fee), 2, '.', '') . "\n";
