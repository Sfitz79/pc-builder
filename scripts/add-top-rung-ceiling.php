<?php
// Adds the topRungCeiling field to a catalogue generated before that field
// existed, so the file on disk matches what the generator now emits. No database
// access: this reads and writes the JSON only.
$path = __DIR__ . '/../app/Support/premium-systems.json';
$data = json_decode((string) file_get_contents($path), true);
$bandMax = ['1080p' => 1200.0, '1440p' => 1630.0, '4k' => 3500.0];
$order = ['1080p', '1440p', '4k'];
foreach ($data['cells'] as $i => $cell) {
    if (isset($cell['topRungCeiling'])) {
        continue;
    }
    $position = array_search($cell['tier'], $order, true);
    $next = $order[$position + 1] ?? null;
    $data['cells'][$i]['topRungCeiling'] = $next ? $bandMax[$next] : $bandMax[$cell['tier']];
}
file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'topRungCeiling added to ' . count($data['cells']) . ' cells' . PHP_EOL;