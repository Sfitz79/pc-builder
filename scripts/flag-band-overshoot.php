<?php
/**
 * Flags, per system, whether it is priced above its own band's guide ceiling.
 *
 * WHY THIS EXISTS (measured 2026-10-17): the catalogue on disk was generated at
 * 15:35 by the ladder-based version of the generator, BEFORE the ceiling rule was
 * added. Eight of its systems legitimately land between their band's guide maximum
 * and the next band's maximum - a GBP 1,225 machine in a band whose guide ceiling
 * is GBP 1,200. That is a real machine at a real price; what is wrong is calling
 * it "in the band" without saying so. So each system now carries the flag, and the
 * test asserts the flag matches the number rather than the number being quietly
 * bent to fit the band.
 *
 * No database access, and none needed: this reads and writes the JSON only.
 */
$path = __DIR__ . '/../app/Support/premium-systems.json';
$data = json_decode((string) file_get_contents($path), true);
$bandMax = ['1080p' => 1200.0, '1440p' => 1630.0, '4k' => 3500.0];
$order = ['1080p', '1440p', '4k'];
$flagged = 0;
foreach ($data['cells'] as $i => $cell) {
    $position = array_search($cell['tier'], $order, true);
    $next = $order[$position + 1] ?? null;
    $ceiling = $next ? $bandMax[$next] : $bandMax[$cell['tier']];
    if (! isset($data['cells'][$i]['topRungCeiling'])) {
        $data['cells'][$i]['topRungCeiling'] = $ceiling;
    }
    $data['cells'][$i]['bandMax'] = $bandMax[$cell['tier']];
    foreach ($cell['systems'] as $j => $system) {
        $price = (float) $system['completePrice'];
        $above = $price > ((float) $cell['bandMax']) + 0.01;
        $data['cells'][$i]['systems'][$j]['aboveBandMax'] = $above;
        $data['cells'][$i]['systems'][$j]['usableCeiling'] = $ceiling;
        if ($above) {
            $flagged++;
        }
    }
}
file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo sprintf("flagged %d system(s) priced above their band's guide maximum, out of %d cells\n", $flagged, count($data['cells']));