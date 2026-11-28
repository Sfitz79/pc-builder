<?php
declare(strict_types=1);
$envFile = __DIR__ . '/.env.production.neon';
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#') { continue; }
    if (str_starts_with($line, 'export ')) { $line = substr($line, 7); }
    if (! str_contains($line, '=')) { continue; }
    [$k, $v] = explode('=', $line, 2);
    $k = trim($k); $v = trim($v, " \t\n\r\0\x0B\"'");
    putenv("$k=$v"); $_ENV[$k] = $v; $_SERVER[$k] = $v;
}
putenv('DB_CONNECTION=pgsql'); $_ENV['DB_CONNECTION'] = 'pgsql'; $_SERVER['DB_CONNECTION'] = 'pgsql';
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/scripts/genie-prod-guard.php';

use Illuminate\Support\Facades\DB;
$fields = ['memory_speed', 'memory_type', 'cas_latency', 'module_config', 'interface', 'storage_type', 'case_type', 'side_panel', 'included_fans', 'radiator_size', 'segments', 'mpn', 'description'];
foreach ([40584 => 'RAM', 40811 => 'SSD', 41160 => 'PSU', 39372 => 'COOLER', 41334 => 'CASE'] as $id => $label) {
    $r = DB::table('components')->where('id', $id)->first();
    echo "=== $label id=$id : {$r->name}\n";
    foreach ($fields as $f) {
        if (! property_exists($r, $f)) { echo "   $f: (no column)\n"; continue; }
        $v = $r->{$f};
        echo "   $f: " . (is_null($v) ? 'NULL' : (is_string($v) && strlen($v) > 300 ? substr($v, 0, 300) . '...' : (is_scalar($v) ? $v : json_encode($v)))) . "\n";
    }
}
