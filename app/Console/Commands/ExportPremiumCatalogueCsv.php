<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * EXPORTS THE PREMIUM CATALOGUE FOR THE BOSS TO ADD IMAGES TO.
 *
 * WHAT THIS IS FOR (Boss, 2026-10-17): "add the catalogue to a csv where i can add
 * images then can post to website/shopify and system builder featured builds".
 *
 * TWO FILES, ON PURPOSE
 * ---------------------
 *   1. premium-catalogue.csv       the working sheet. One row per system, with the
 *                                   IMAGE URL and ALT TEXT columns EMPTY for the
 *                                   Boss to fill in a spreadsheet.
 *   2. shopify-premium-systems.csv Shopify's own product-import format, same rows,
 *                                   ready to upload once the image URLs are in.
 *
 * IMAGES LIVE IN A SIDECAR, NOT IN THE CATALOGUE
 * -----------------------------------------------
 * The obvious design - regenerate the catalogue, then export - destroys the Boss's
 * images every time a price moves, and price moves are the normal case here. So
 * anything the Boss fills in is read back from the filled CSV into
 * app/Support/premium-system-media.json, keyed by the system ref, and merged into
 * every export. Regenerating the catalogue can never lose an image, and the CSV
 * comes back pre-filled with what he already added. That is the difference between
 * a workflow that survives a month and one that gets abandoned after the first
 * price refresh.
 *
 * Usage:
 *   php artisan premium:csv                       export, preserving any existing images
 *   php artisan premium:csv --import=path.csv     read the Boss's filled CSV back first
 *   php artisan premium:csv --path=...            write somewhere else
 */
class ExportPremiumCatalogueCsv extends Command
{
    protected $signature = 'premium:csv
        {--import= : Read a filled-in CSV back into the media sidecar before exporting}
        {--path= : Directory to write the CSVs into (default database/scraped)}
        {--dry-run : Print a preview of the rows, write nothing}';

    protected $description = 'Export the premium catalogue to a fillable CSV and a Shopify import CSV.';

    public function handle(): int
    {
        $cataloguePath = base_path('app/Support/premium-systems.json');
        if (! is_file($cataloguePath)) {
            $this->error('No catalogue yet. Run: php artisan premium:catalogue');
            return 1;
        }
        $catalogue = json_decode((string) file_get_contents($cataloguePath), true);
        if (! is_array($catalogue)) {
            $this->error('The catalogue file is not valid JSON.');
            return 1;
        }

        $mediaPath = base_path('app/Support/premium-system-media.json');
        $media = is_file($mediaPath)
            ? json_decode((string) file_get_contents($mediaPath), true)
            : [];
        if (! is_array($media)) {
            $media = [];
            $this->warn('The media sidecar was unreadable, so it has been started empty.');
        }

        if ($import = $this->option('import')) {
            if (! is_file($import)) {
                $this->error('Import file not found: ' . $import);
                return 1;
            }
            $imported = $this->readFilledCsv($import);
            $this->info(sprintf('Read %d row(s) from %s.', count($imported), basename($import)));
            foreach ($imported as $ref => $fields) {
                $media[$ref] = array_merge($media[$ref] ?? [], array_filter($fields, fn ($v) => $v !== null && $v !== ''));
            }
            if (! $this->option('dry-run')) {
                file_put_contents($mediaPath, json_encode($media, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
                $this->info('Media sidecar updated: ' . basename($mediaPath) . ' (' . count($media) . ' system(s) carry media).');
            }
        }

        $rows = [];
        foreach ($catalogue['cells'] ?? [] as $cell) {
            foreach ($cell['systems'] ?? [] as $system) {
                $ref = $system['ref'];
                $m = $media[$ref] ?? [];
                $rows[] = [
                    'ref' => $ref,
                    'usage_type' => $system['usageType'],
                    'usage_label' => $cell['usageLabel'],
                    'tier' => $system['tier'],
                    'tier_label' => $cell['tierLabel'],
                    'product_name' => $system['name'],
                    'complete_price_gbp' => number_format((float) $system['completePrice'], 2, '.', ''),
                    'parts_cost_gbp' => number_format((float) $system['partsCost'], 2, '.', ''),
                    'cpu' => $system['cpu']['name'] ?? '',
                    'gpu' => $system['gpu']['name'] ?? '',
                    'gpu_tier' => $system['gpu']['performanceTier'] ?? '',
                    'ram' => $system['ram']['name'] ?? '',
                    'storage' => implode(' + ', array_column($system['storage'] ?? [], 'name')),
                    'parts_full' => $this->partsLine($system),
                    'component_ids' => implode(' ', $system['componentIds']),
                    // THE BOSS'S COLUMNS.
                    'image_url' => $m['image_url'] ?? '',
                    'image_alt' => $m['image_alt'] ?? '',
                    'gallery_images' => $m['gallery_images'] ?? '',
                    'shopify_handle' => $m['shopify_handle'] ?? $this->handleFor($system),
                    'publish_to_shopify' => $m['publish_to_shopify'] ?? '',
                    'featured_in_builder' => $m['featured_in_builder'] ?? '',
                    'notes' => $m['notes'] ?? '',
                ];
            }
        }

        $this->line(sprintf('%d system(s) across %d cell(s).', count($rows), count($catalogue['cells'] ?? [])));
        $withImages = count(array_filter($rows, fn ($r) => $r['image_url'] !== ''));
        $this->line(sprintf('image URLs already on file: %d of %d.', $withImages, count($rows)));

        if ($this->option('dry-run')) {
            $this->table(
                ['ref', 'usage', 'tier', 'price', 'image_url'],
                array_map(fn ($r) => [$r['ref'], $r['usage_type'], $r['tier'], $r['complete_price_gbp'], $r['image_url'] ?: '(empty)'], $rows)
            );
            $this->comment('dry run: nothing written.');
            return 0;
        }

        $dir = $this->option('path') ?: database_path('scraped');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $working = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'premium-catalogue.csv';
        $shopify = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'shopify-premium-systems.csv';

        $this->writeCsv($working, array_keys($rows[0] ?? []), $rows);
        $this->info('written: ' . $working);
        $this->info('Add the image URLs and alt text in that file, then run: php artisan premium:csv --import=' . $working);

        $this->writeShopifyCsv($shopify, $rows, $catalogue);
        $this->info('written: ' . $shopify . ' (upload in Shopify > Products > Import)');

        return 0;
    }

    protected function partsLine(array $system): string
    {
        $order = ['cpu', 'motherboard', 'memory', 'ram', 'storage', 'ssd', 'gpu', 'psu', 'case', 'cooler'];
        $lines = [];
        foreach ($system['parts'] as $part) {
            $lines[] = sprintf('%s: %s (GBP %s)', ucfirst((string) $part['category']), $part['name'], number_format((float) $part['price'], 2));
        }
        return implode(' | ', $lines);
    }

    protected function handleFor(array $system): string
    {
        $usage = ['gaming' => 'gaming', 'egaming' => 'egaming', 'streaming' => 'streaming', 'creation' => 'creator'][$system['usageType']] ?? 'system';
        $tier = ['1080p' => '1080p', '1440p' => '1440p', '4k' => '4k'][$system['tier']] ?? 'pc';
        return sprintf('pctg-%s-%s-%d', $usage, $tier, (int) substr(strrchr($system['ref'], '-'), 1));
    }

    /**
     * Shopify's product CSV format. Only the columns Shopify reads for a plain
     * single-variant product; the parts list goes in the body rather than into
     * invented variants, because these systems are sold as one configured machine
     * and splitting them into option rows would be a different product.
     */
    protected function writeShopifyCsv(string $path, array $rows, array $catalogue): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            $this->error('Could not open ' . $path . ' for writing.');
            return;
        }
        $header = [
            'Handle', 'Title', 'Body (HTML)', 'Vendor', 'Product Category', 'Type', 'Tags',
            'Published', 'Option1 Name', 'Option1 Value', 'Variant SKU', 'Variant Price',
            'Variant Inventory Tracker', 'Variant Inventory Qty', 'Image Src', 'Image Position',
            'Image Alt Text', 'Gift Card', 'SEO Title', 'SEO Description',
        ];
        fputcsv($handle, $header);

        foreach ($rows as $row) {
            $body = $this->shopifyBody($row);
            fputcsv($handle, [
                $row['shopify_handle'],
                $row['product_name'],
                $body,
                'PCTechGuy',
                'Electronics > Computers > Desktop Computers',
                'Custom Gaming PC',
                sprintf('pctg, %s, %s, custom-build, built-and-tested', $row['usage_type'], $row['tier_label']),
                // NOT published by default: the Boss approves what goes live.
                'FALSE',
                'Title', 'Default Title',
                strtoupper($row['shopify_handle']),
                $row['complete_price_gbp'],
                'shopify',
                '0',
                $row['image_url'],
                '1',
                $row['image_alt'] !== '' ? $row['image_alt'] : $row['product_name'],
                'FALSE',
                $row['product_name'],
                sprintf('%s custom gaming PC built and tested by PCTechGuy. Complete system price GBP %s including build, testing and delivery.', $row['usage_label'], $row['complete_price_gbp']),
            ]);
        }
        fclose($handle);
    }

    protected function shopifyBody(array $row): string
    {
        $parts = array_filter(array_map('trim', explode('|', $row['parts_full'])));
        $html = [];
        $html[] = sprintf('<p><strong>%s</strong> &mdash; %s, complete system price <strong>&pound;%s</strong>.</p>', $row['product_name'], $row['usage_label'], $row['complete_price_gbp']);
        $html[] = '<h3>What is inside</h3><ul>';
        foreach ($parts as $part) {
            $html[] = '<li>' . htmlspecialchars($part, ENT_QUOTES) . '</li>';
        }
        $html[] = '</ul>';
        $html[] = '<p>Built, tested and delivered by PCTechGuy. Every system is assembled and stress-tested before it ships.</p>';
        return implode("\n", $html);
    }

    /**
     * Read the Boss's filled CSV back. Unknown columns and empty cells are
     * ignored rather than blanking something he already set, so a partial edit
     * cannot destroy earlier work.
     */
    protected function readFilledCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }
        $header = fgetcsv($handle);
        if (! is_array($header)) {
            fclose($handle);
            return [];
        }
        // A BOM MUST BE STRIPPED. Measured 2026-10-17: the Boss (correctly) opens
        // this in Excel, which saves UTF-8 WITH a BOM, and the first column came
        // back as "\uFEFFref" - so every row had an empty ref and the importer
        // reported "Read 0 row(s)" and then wrote an export with no images in it.
        // Silent, total data loss on the exact workflow this command exists for.
        // Normalise every cell. TWO bugs were measured here, not one:
        //   (1) a BOM saved by Excel becomes the first field's first CHARACTER, and
        //       ltrim($cell, "\uFEFF") does NOT remove it - proven in a scratch
        //       script: the value came back unchanged;
        //   (2) once a BOM precedes the opening quote, fgetcsv stops treating the
        //       field as quoted at all, so the quotes survive as literal
        //       characters and the header becomes '"ref"' rather than 'ref'.
        // Together those made a perfectly good Excel-edited file import as zero
        // rows, silently. So: strip the BOM with a regex, then strip whitespace
        // and any surrounding quotes from every cell.
        $normalise = fn ($value) => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $value), " \t\n\r\"\0\x0B");
        $header = array_map(fn ($h) => strtolower($normalise($h)), $header);
        $mediaColumns = ['image_url', 'image_alt', 'gallery_images', 'publish_to_shopify', 'featured_in_builder', 'notes'];
        $out = [];
        $rowCount = 0;
        while (($row = fgetcsv($handle)) !== false) {
            $rowCount++;
            $assoc = [];
            foreach ($header as $i => $column) {
                $assoc[$column] = $normalise($row[$i] ?? '');
            }
            $ref = $assoc['ref'] ?? '';
            if ($ref === '') {
                continue;
            }
            $fields = [];
            foreach ($mediaColumns as $column) {
                if (! empty($assoc[$column])) {
                    $fields[$column] = $assoc[$column];
                }
            }
            if (! empty($assoc['shopify_handle'])) {
                $fields['shopify_handle'] = $assoc['shopify_handle'];
            }
            if ($fields) {
                $out[$ref] = $fields;
            }
        }
        fclose($handle);

        // And a file with data in it must not quietly import as nothing.
        if ($rowCount > 0 && ! $out) {
            $this->error(sprintf(
                '%s has %d row(s) but NONE of them carried a usable ref, so nothing was imported. The header row must still start with "ref".',
                basename($path),
                $rowCount
            ));
        }

        return $out;
    }

    protected function writeCsv(string $path, array $header, array $rows): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            $this->error('Could not open ' . $path . ' for writing.');
            return;
        }
        fputcsv($handle, $header);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($h) => $row[$h] ?? '', $header));
        }
        fclose($handle);
    }
}