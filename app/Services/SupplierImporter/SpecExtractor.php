<?php
namespace App\Services\SupplierImporter;

use Illuminate\Support\Arr;

class SpecExtractor
{
    /**
     * Icecat category name -> builder category slug.
     */
    protected function mapCategory(string $cat): string
    {
        $l = strtolower(trim($cat));
        return match (true) {
            str_contains($l, 'case') => 'case',
            str_contains($l, 'motherboard') => 'motherboard',
            str_contains($l, 'memory module') => 'ram',
            str_contains($l, 'power supply') => 'psu',
            str_contains($l, 'graphics card') => 'gpu',
            str_contains($l, 'solid state') => 'storage',
            str_contains($l, 'hard drive') && str_contains($l, 'internal') => 'storage',
            str_contains($l, 'cooling') => 'cooler',
            default => 'unknown',
        };
    }

    public function extract(array $details): array
    {
        $general = Arr::get($details, 'data.GeneralInfo', []);

        $gtin = Arr::first(Arr::get($general, 'GTIN', []));
        $gtin = is_scalar($gtin) && trim((string) $gtin) !== '' ? trim((string) $gtin) : null;

        $brand = trim((string) (Arr::get($general, 'Brand') ?: ''));
        $title = trim((string) (Arr::get($general, 'Title') ?: ''));
        $productName = trim((string) (Arr::get($general, 'ProductName') ?: ''));
        $mpn = trim((string) (Arr::get($general, 'BrandPartCode') ?: ''));
        $catName = trim((string) Arr::get($general, 'Category.Name.Value', ''));

        $name = $productName !== '' ? $productName : $title;

        $spec = [
            'gtin' => $gtin,
            'mpn' => $mpn,
            'brand' => $brand,
            'title' => $title,
            'name' => $name,
            'model' => $title,
            'category' => $this->mapCategory($catName),
            'icecat_category' => $catName,
            'specs' => [],
        ];

        // Flatten features: Feature.Name.Value -> PresentationValue
        $features = [];
        foreach (Arr::get($details, 'data.FeaturesGroups', []) as $group) {
            foreach (Arr::get($group, 'Features', []) as $item) {
                $fname = trim((string) (Arr::get($item, 'Feature.Name.Value') ?: ''));
                $value = trim((string) (Arr::get($item, 'PresentationValue') ?: Arr::get($item, 'Value') ?: ''));
                if ($fname === '' || $value === '') {
                    continue;
                }
                $features[$fname] = $value;
            }
        }

        $colour = $this->extractColour($features, $name);
        if ($colour !== null) {
            $spec['colour'] = $colour;
            $spec['specs']['colour'] = $colour;
        }

        if ($spec['category'] !== 'unknown') {
            $this->applyCategoryFields($spec['category'], $features, $spec);
        }

        $spec['variant_key'] = $this->variantKey($spec);

        return $spec;
    }

    protected function feature(array $features, array $names): ?string
    {
        foreach ($names as $n) {
            foreach ($features as $fname => $val) {
                if (strcasecmp(trim($fname), $n) === 0) {
                    return $val;
                }
            }
        }
        // substring fallback
        foreach ($names as $n) {
            foreach ($features as $fname => $val) {
                if (stripos($fname, $n) !== false) {
                    return $val;
                }
            }
        }
        return null;
    }

    protected function extractColour(array $features, string $name): ?string
    {
        $raw = $this->feature($features, ['Product colour', 'Product color', 'Colour', 'Color']);
        if ($raw !== null && trim($raw) !== '') {
            $c = $this->canonicalColour($raw);
            if ($c !== null) return $c;
        }
        // fallback: parse from name
        $colourWords = ['Black', 'White', 'Grey', 'Gray', 'Red', 'Blue', 'Green', 'Pink', 'Purple', 'Yellow', 'Orange', 'Silver', 'Gold', 'Brown', 'RGB'];
        foreach ($colourWords as $w) {
            if (preg_match('/\b' . preg_quote($w, '/') . '\b/i', $name)) {
                return $this->canonicalColour($w);
            }
        }
        return null;
    }

    protected function canonicalColour(string $raw): ?string
    {
        $l = strtolower(trim($raw));
        if ($l === '' || $l === 'n/a' || $l === 'not specified') {
            return null;
        }
        $map = [
            'black' => 'Black', 'white' => 'White', 'grey' => 'Grey', 'gray' => 'Grey',
            'red' => 'Red', 'blue' => 'Blue', 'green' => 'Green', 'pink' => 'Pink',
            'purple' => 'Purple', 'yellow' => 'Yellow', 'orange' => 'Orange',
            'silver' => 'Silver', 'gold' => 'Gold', 'brown' => 'Brown',
            'rgb' => 'RGB', 'argb' => 'ARGB',
        ];
        foreach ($map as $needle => $canon) {
            if (str_contains($l, $needle)) {
                return $canon;
            }
        }
        // keep short raw values verbatim
        if (strlen($raw) <= 24) {
            return trim($raw);
        }
        return null;
    }

    protected function applyCategoryFields(string $category, array $features, array &$spec): void
    {
        $s = &$spec['specs'];
        switch ($category) {
            case 'ram':
                $cap = $this->feature($features, ['Internal memory']);
                if ($cap) { $s['capacity'] = $cap; }
                $type = $this->feature($features, ['Internal memory type']);
                if ($type) {
                    $s['type'] = $type;
                    $spec['memory_type'] = $type;
                }
                $ff = $this->feature($features, ['Memory form factor']);
                if ($ff) { $s['form_factor'] = $ff; }
                $layout = $this->feature($features, ['Memory layout (modules x size)']);
                if ($layout) {
                    $spec['module_config'] = $layout;
                    $s['module_config'] = $layout;
                }
                $clk = $this->feature($features, ['Memory clock speed']);
                if ($clk) {
                    $num = (int) preg_replace('/[^0-9]/', '', $clk);
                    $gen = $type ?: '';
                    if ($num > 0) {
                        $speed = ($gen !== '' ? $gen . '-' : '') . $num;
                        $s['speed'] = $speed;
                        $spec['memory_speed'] = $speed;
                    }
                }
                $cl = $this->feature($features, ['CAS latency']);
                if ($cl) {
                    $n = (int) preg_replace('/[^0-9]/', '', $cl);
                    if ($n > 0) {
                        $spec['cas_latency'] = $n;
                        $s['cas_latency'] = $n;
                    }
                }
                $volt = $this->feature($features, ['Memory voltage']);
                if ($volt) { $s['voltage'] = $volt; }
                $buf = $this->feature($features, ['Buffered memory type']);
                if ($buf) { $s['buffered'] = $buf; }
                $ecc = $this->feature($features, ['ECC']);
                if ($ecc) { $s['ecc'] = $ecc; }
                break;

            case 'gpu':
                $mem = $this->feature($features, ['Discrete graphics card memory']);
                if ($mem) { $s['memory'] = $mem; }
                $chipset = $this->feature($features, ['Graphics processor', 'Graphics processor family']);
                if ($chipset) {
                    $s['chipset'] = $chipset;
                    $spec['chipset'] = $chipset;
                }
                $iface = $this->feature($features, ['Interface type']);
                if ($iface) { $s['interface'] = $iface; }
                $len = $this->feature($features, ['Length']);
                if ($len) { $s['length'] = $len; }
                $slots = $this->feature($features, ['Number of slots']);
                if ($slots) { $s['slots'] = $slots; }
                $fans = $this->feature($features, ['Number of fans']);
                if ($fans) { $s['fans'] = $fans; }
                $minPsu = $this->feature($features, ['Minimum system power supply']);
                if ($minPsu) { $s['min_psu'] = $minPsu; }
                $coreClk = $this->feature($features, ['Processor boost clock speed', 'Processor frequency']);
                if ($coreClk) { $s['boost_clock'] = $coreClk; }
                break;

            case 'storage':
                $cap = $this->feature($features, ['SSD capacity', 'HDD capacity', 'Storage drive capacity']);
                if ($cap) {
                    $s['capacity_raw'] = $cap;
                    $s['capacity'] = $this->normaliseStorageCapacity($cap) ?? '';
                }
                $ff = $this->feature($features, ['SSD form factor', 'HDD size', 'Form factor']);
                if ($ff) { $s['form_factor'] = $ff; }
                $iface = $this->feature($features, ['Interface']);
                if ($iface) {
                    $interface = preg_replace('/\bPCI[ -]?EXPRESS\b/i', 'PCIe', $iface) ?? $iface;
                    $interface = preg_replace('/\bSERIAL ATA\b/i', 'SATA', $interface) ?? $interface;
                    $s['interface'] = $interface;
                    $spec['interface'] = $interface;
                }
                $memType = $this->feature($features, ['Memory type']);
                if ($memType) { $s['memory_type'] = $memType; }
                $read = $this->feature($features, ['Read speed']);
                if ($read) { $s['read_speed'] = $read; }
                $write = $this->feature($features, ['Write speed']);
                if ($write) { $s['write_speed'] = $write; }
                $nvme = $this->feature($features, ['NVMe']);
                if ($nvme) { $s['nvme'] = $nvme; }
                // storage_type column
                $isSsd = stripos($spec['icecat_category'] ?? '', 'solid state') !== false;
                $spec['storage_type'] = $isSsd ? 'SSD' : 'HDD';
                $s['storage_type'] = $spec['storage_type'];
                break;

            case 'motherboard':
                $socket = $this->feature($features, ['Processor socket', 'Supported processor sockets']);
                if ($socket) { $s['socket'] = $socket; }
                $chipset = $this->feature($features, ['Motherboard chipset', 'Motherboard chipset family']);
                if ($chipset) {
                    $s['chipset'] = $chipset;
                    $spec['chipset'] = $chipset;
                }
                $ff = $this->feature($features, ['Motherboard form factor']);
                if ($ff) {
                    $s['form_factor'] = $ff;
                    $spec['form_factor'] = $ff;
                }
                $memType = $this->feature($features, ['Supported memory types', 'Memory slots type']);
                if ($memType) { $s['memory_type'] = $memType; }
                $slots = $this->feature($features, ['Number of memory slots']);
                if ($slots) { $s['memory_slots'] = $slots; }
                $maxMem = $this->feature($features, ['Maximum internal memory']);
                if ($maxMem) { $s['max_memory'] = $maxMem; }
                $sata = $this->feature($features, ['Number of SATA III connectors']);
                if ($sata) { $s['sata'] = $sata; }
                $m2 = $this->feature($features, ['Number of M.2 (M) slots']);
                if ($m2) { $s['m2_slots'] = $m2; }
                $colour = $spec['colour'] ?? null;
                break;

            case 'psu':
                $w = $this->feature($features, ['Total power']);
                if ($w) {
                    $n = (int) preg_replace('/[^0-9]/', '', $w);
                    if ($n > 0) {
                        $spec['wattage'] = $n;
                        $s['wattage'] = $n;
                    }
                }

                $eff = $this->feature($features, ['80 PLUS certification', 'Efficiency']);
                if ($eff) {
                    $s['efficiency_rating'] = $eff;
                }
                $form = $this->feature($features, ['Power supply unit (PSU) form factor']);
                if ($form) { $s['form_factor'] = $form; }
                $modular = $this->feature($features, ['Cabling type']);
                if ($modular) { $s['cabling'] = $modular; }
                $fan = $this->feature($features, ['Number of fans']);
                if ($fan) { $s['fans'] = $fan; }
                break;

            case 'case':
                $type = $this->feature($features, ['Type', 'Form factor']);
                if ($type) {
                    $spec['case_type'] = $type;
                    $s['case_type'] = $type;
                }
                $ff = $this->feature($features, ['Supported motherboard form factors']);
                if ($ff) {
                    $s['supported_form_factors'] = $ff;
                    $spec['form_factor'] = $ff;
                }
                $side = $this->feature($features, ['Side panel', 'Side panel window']);
                if ($side) { $spec['side_panel'] = $side; }
                $fans = $this->feature($features, ['Rear fans installed', 'Number of front fans supported (max)']);
                // not reliable; leave included_fans null unless explicit
                $gpuLen = $this->feature($features, ['Maximum graphics card length']);
                if ($gpuLen) { $s['max_gpu_length'] = $gpuLen; }
                $coolerH = $this->feature($features, ['Maximum CPU cooler height']);
                if ($coolerH) { $s['max_cooler_height'] = $coolerH; }
                $psuLen = $this->feature($features, ['Maximum PSU length']);
                if ($psuLen) { $s['max_psu_length'] = $psuLen; }
                $dims = $this->feature($features, ['Width']);
                if ($dims) { $s['width'] = $dims; }
                break;

            case 'cooler':
                $type = $this->feature($features, ['Type']);
                if ($type) { $s['type'] = $type; }
                $rad = $this->feature($features, ['Radiator width', 'Radiator size']);
                // radiator size from fan diameter? Use radiator depth/width
                $fanD = $this->feature($features, ['Fan diameter']);
                if ($fanD) { $s['fan_diameter'] = $fanD; }
                $sockets = $this->feature($features, ['Supported processor sockets']);
                if ($sockets) { $s['sockets'] = $sockets; }
                $height = $this->feature($features, ['Height', 'Radiator height']);
                if ($height) { $s['height'] = $height; }
                break;
        }
    }

    protected function normaliseStorageCapacity(string $capacity): ?string
    {
        if (! preg_match('/^\s*(\d{1,3}(?:,\d{3})*|\d+(?:[.,]\d+)?)\s*(TB|TIB|GB|GIB|MB|MIB)\b/i', $capacity, $matches)) {
            return null;
        }

        $number = $matches[1];
        if (str_contains($number, ',')) {
            $number = preg_match('/^\d{1,3}(?:,\d{3})+$/', $number)
                ? str_replace(',', '', $number)
                : str_replace(',', '.', $number);
        }

        $scale = match (strtoupper($matches[2])) {
            'TB' => 1000,
            'TIB' => 1024,
            'GB' => 1,
            'GIB' => 1.073741824,
            'MB' => 0.001,
            'MIB' => 0.001048576,
        };
        $capacityGb = (int) round((float) $number * $scale);

        return $capacityGb > 0 ? $capacityGb . ' GB' : null;
    }

    public function variantKey(array $spec): string
    {
        $colourWords = ['black', 'white', 'grey', 'gray', 'red', 'blue', 'green', 'pink', 'purple', 'yellow', 'orange', 'silver', 'gold', 'brown', 'rgb', 'argb'];
        $name = strtolower((string) ($spec['name'] ?? ''));
        foreach ($colourWords as $w) {
            $name = preg_replace('/\b' . preg_quote($w, '/') . '\b/i', '', $name);
        }
        $name = preg_replace('/\s+/', ' ', trim($name));

        $parts = [
            $spec['category'] ?? '',
            strtolower((string) ($spec['brand'] ?? '')),
            $name,
        ];

        $sig = [];
        $haystack = array_merge($spec, $spec['specs'] ?? []);
        foreach (['capacity', 'memory', 'speed', 'wattage', 'chipset', 'form_factor', 'interface', 'storage_type', 'case_type', 'memory_type', 'cas_latency'] as $k) {
            if (isset($haystack[$k]) && $haystack[$k] !== '' && $haystack[$k] !== null) {
                $sig[] = $k . '=' . $haystack[$k];
            }
        }
        $parts[] = implode(',', $sig);

        return md5(implode('|', $parts));
    }
}
