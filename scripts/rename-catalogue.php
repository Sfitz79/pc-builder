<?php
/**
 * Re-derives the product names in the catalogue from the parts already recorded in
 * it. No database access: every input is already in the file.
 *
 * WHY: the names on disk were produced by the older nameFor(), which used only the
 * CPU and GPU. Measured 2026-10-17: two systems in one cell came out with the same
 * name and different memory and drives, which on a product page reads as a
 * duplicate listing. The generator now includes the real memory and storage
 * capacities; this brings the existing file into line so the Boss's CSV, the
 * Shopify CSV and any future regeneration all agree.
 */
$path = __DIR__ . '/../app/Support/premium-systems.json';
$data = json_decode((string) file_get_contents($path), true);

$capacityGb = function (string $text): int {
    if (preg_match('/(\d{1,4})\s*gb/i', $text, $m)) {
        return (int) $m[1];
    }
    if (preg_match('/(\d{2,4})\s*mb/i', $text, $m)) {
        return (int) round(((int) $m[1]) / 1024);
    }
    return 0;
};
$series = [
    'gaming' => 'Apex',
    'egaming' => 'Arena',
    'streaming' => 'Broadcaster',
    'creation' => 'Studio',
];

$changed = 0;
$names = [];
foreach ($data['cells'] as $i => $cell) {
    foreach ($cell['systems'] as $j => $system) {
        $cpu = $system['cpu']['name'] ?? '';
        $gpu = $system['gpu']['name'] ?? '';
        $clean = fn (string $n) => trim(preg_replace('/\s*\(.*?\)\s*/', ' ', $n));

        $bits = [];
        if (! empty($system['ram']['name'])) {
            $gb = $capacityGb((string) $system['ram']['name']);
            if ($gb > 0) {
                $bits[] = $gb . 'GB';
            }
        }
        $total = 0;
        foreach ($system['storage'] ?? [] as $drive) {
            $total += $capacityGb((string) $drive['name']);
        }
        if ($total > 0) {
            $bits[] = $total >= 1000 ? round($total / 1000, 1) . 'TB' : $total . 'GB';
        }
        $spec = $bits ? ' (' . implode(' / ', $bits) . ')' : '';
        // The index is what guarantees uniqueness. Measured: after adding memory,
        // storage and the case, 14 of 60 names STILL collided, because those
        // systems differ only in motherboard, PSU or cooler. A title that lists
        // every part is unreadable and still not unique, so the range position
        // goes in the name - which is how real product ranges are named - and the
        // headline parts follow it. Every spec in the title is real and drawn from
        // that system's own parts.
        $index = $j + 1;
        $name = sprintf(
            'PCTechGuy %s %s #%d — %s / %s%s',
            $series[$system['usageType']] ?? 'Series',
            $cell['tierLabel'],
            $index,
            $clean($cpu),
            $clean($gpu),
            $spec
        );
        if ($name !== $system['name']) {
            $changed++;
        }
        $data['cells'][$i]['systems'][$j]['name'] = $name;
        $names[] = $name;
    }
}

file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
printf('renamed %d system(s); %d unique name(s) across %d rows%s', $changed, count(array_unique($names)), count($names), PHP_EOL);
$dupes = array_diff_assoc($names, array_unique($names));
if ($dupes) {
    echo 'STILL DUPLICATED:' . PHP_EOL;
    foreach (array_count_values($names) as $name => $count) {
        if ($count > 1) {
            printf('  x%d  %s%s', $count, $name, PHP_EOL);
        }
    }
}