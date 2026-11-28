<?php

declare(strict_types=1);

$envFile = dirname(__DIR__) . '/.env.production.neon';
if (! is_file($envFile)) {
    fwrite(STDERR, "Missing production Neon environment file.\n");
    exit(1);
}

foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || ! str_contains($line, '=')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $value = trim($value, " \t\n\r\0\x0B\"'");
    putenv(trim($key) . '=' . $value);
    $_ENV[trim($key)] = $value;
    $_SERVER[trim($key)] = $value;
}
putenv('DB_CONNECTION=pgsql');
$_ENV['DB_CONNECTION'] = 'pgsql';
$_SERVER['DB_CONNECTION'] = 'pgsql';

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (Illuminate\Support\Facades\DB::connection()->getDriverName() !== 'pgsql') {
    fwrite(STDERR, "Refusing to inspect a non-Postgres database.\n");
    exit(3);
}

$id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if (! $id) {
    fwrite(STDERR, "Usage: php scripts/inspect-price-candidate.php <component-id>\n");
    exit(2);
}

$component = App\Models\Component::query()->with(['category', 'manufacturer'])->find($id);
if (! $component) {
    fwrite(STDERR, "Component not found.\n");
    exit(3);
}

echo json_encode([
    'id' => $component->id,
    'name' => $component->name,
    'manufacturer' => $component->manufacturer?->name,
    'category' => $component->category?->slug,
    'model' => $component->model,
    'price' => (float) $component->price,
    'active' => (bool) $component->active,
    'source_url' => $component->source_url,
    'price_checked_at' => $component->price_checked_at,
    'wattage' => $component->wattage,
    'specs' => $component->specs,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
