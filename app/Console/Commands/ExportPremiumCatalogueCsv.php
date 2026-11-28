<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * EXPORTS THE PREMIUM CATALOGUE FOR THE BOSS TO ADD IMAGES TO.
 *
 * WHAT THIS IS FOR (Boss, 2026-10-17): "add the catalogue to a csv where i can add
 * images then can post to website/shopify and system builder featured builds".
 *
 * FIVE FILES, ON PURPOSE (Boss, 2026-10-19: "add to shopify/whatsapp/facebook/
 * tiktok shops and my website store" - the website store being the GoDaddy
 * Websites + Marketing shop at pctechguyonline.com/shop)
 * ---------------------------------------------
 *   1. premium-catalogue.csv        the working sheet. One row per system, with the
 *                                    IMAGE URL and ALT TEXT columns EMPTY for the
 *                                    Boss to fill in a spreadsheet.
 *   2. shopify-premium-systems.csv  Shopify's own product-import format, same rows,
 *                                    ready to upload once the image URLs are in.
 *   3. meta-premium-systems.csv     Meta's catalog data feed. ONE file feeds
 *                                    Facebook Shop, Instagram Shop AND the WhatsApp
 *                                    catalogue - WhatsApp commerce runs off the
 *                                    same Meta catalog, there is no separate
 *                                    WhatsApp product file. Format verified against
 *                                    Meta's published commerce catalog field spec
 *                                    (id/title/description/availability/condition/
 *                                    price/link/image_link + brand-or-gtin-or-mpn).
 *   4. tiktok-premium-systems.csv   a STAGING sheet for TikTok Shop. TikTok does not
 *                                    accept a universal CSV: since June 2025 each
 *                                    bulk template is tied to ONE leaf category and
 *                                    is downloaded inside Seller Center, with the
 *                                    Category cell a locked dropdown. So this file
 *                                    carries every value TikTok asks for that we
 *                                    can truthfully know, and leaves the cells only
 *                                    the Boss can fill (leaf category, quantity,
 *                                    package weight/dimensions) EMPTY rather than
 *                                    inventing them.
 *   5. godaddy-premium-systems.csv  the GoDaddy Websites + Marketing store at
 *                                    pctechguyonline.com/shop. A sixth format:
 *                                    only SKU/Name/Price are required, its SEO
 *                                    Title / SEO Desc columns are DEPRECATED and
 *                                    make the import fail if present, and every
 *                                    row lands HIDDEN so the Boss reviews and
 *                                    unhides in the store - same draft-first rule
 *                                    as the Shopify file's Published=FALSE.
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

    protected $description = 'Export the premium catalogue to a fillable working sheet plus Shopify, Meta (Facebook/Instagram/WhatsApp), TikTok and GoDaddy import files.';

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
                    'psu' => $this->componentNamesFor($system, ['psu']),
                    'case' => $this->componentNamesFor($system, ['case']),
                    'motherboard' => $this->componentNamesFor($system, ['motherboard']),
                    'cooler' => $this->componentNamesFor($system, ['cooler']),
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

        $meta = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'meta-premium-systems.csv';
        $this->writeMetaCsv($meta, $rows);
        $this->info('written: ' . $meta . ' (Commerce Manager > Data sources > Upload - covers Facebook, Instagram AND WhatsApp)');

        $tiktok = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'tiktok-premium-systems.csv';
        $this->writeTiktokCsv($tiktok, $rows);
        $this->info('written: ' . $tiktok . ' (staging sheet for the Seller Center bulk template)');

        $godaddy = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'godaddy-premium-systems.csv';
        $this->writeGoDaddyCsv($godaddy, $rows);
        $this->info('written: ' . $godaddy . ' (GoDaddy Commerce > Products > Import - pctechguyonline.com/shop)');
        $this->comment('godaddy: every row imports HIDDEN - review the listings in the store, then unhide.');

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

    protected function componentNamesFor(array $system, array $categories): string
    {
        $names = [];
        $categories = array_map('strtolower', $categories);

        foreach ($system['parts'] ?? [] as $part) {
            if (in_array(strtolower((string) ($part['category'] ?? '')), $categories, true)) {
                $names[] = (string) ($part['name'] ?? '');
            }
        }

        return implode(' + ', array_filter($names));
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
        $parts = array_filter(array_map('trim', explode('|', $this->partsDescription($row))));
        $html = [];
        $html[] = sprintf('<p><strong>%s</strong> &mdash; %s, complete system price <strong>&pound;%s</strong>.</p>', $row['product_name'], $row['usage_label'], $row['complete_price_gbp']);
        $html[] = '<h3>What is inside</h3><ul>';
        foreach ($parts as $part) {
            $html[] = '<li>' . htmlspecialchars($part, ENT_QUOTES) . '</li>';
        }
        $html[] = '</ul>';
        $html[] = '<p>Assembled and stress-tested by PCTechGuy before delivery.</p>';
        if (filled($row['image_url'] ?? null)) {
            $html[] = '<p>The product image is an AI-generated illustrative concept, not a photograph of the assembled system; actual component appearance may vary.</p>';
        }
        return implode("\n", $html);
    }

    protected function partsDescription(array $row): string
    {
        $parts = array_filter(array_map('trim', explode('|', $row['parts_full'])));
        $parts = array_map(
            fn ($part) => preg_replace('/\s+\(GBP [\d,]+\.\d{2}\)$/', '', $part),
            $parts
        );

        return implode(' | ', $parts);
    }

    /**
     * META'S CATALOG DATA FEED (Facebook Shop, Instagram Shop, WhatsApp catalogue
     * - one feed serves all three, because WhatsApp commerce reads the same Meta
     * catalog).
     *
     * Format from Meta's published commerce catalog field reference: the required
     * set is id, title, description, availability, condition, price, link,
     * image_link plus at least one of brand/gtin/mpn. These are custom-built
     * systems with no manufacturer GTIN, so brand + MPN carries the identity
     * (MPN = the stable handle). price is "amount SPACE ISO-4217" with a period
     * decimal - NOT a currency symbol. description must be plain text (no HTML)
     * and different from the title. availability/condition are US-English enums
     * even for a UK catalogue. custom_label_0..4 are the fields ad sets filter
     * on, so usage type, tier and ref go there for later catalogue sales.
     *
     * Rows without an image_url are HELD BACK, not written: Meta rejects items
     * with a missing or broken image_link, so a feed full of empty image cells
     * would fail wholesale and bury the real errors. The count held back is
     * printed instead.
     */
    protected function writeMetaCsv(string $path, array $rows): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            $this->error('Could not open ' . $path . ' for writing.');
            return;
        }
        $header = [
            'id', 'title', 'description', 'availability', 'condition', 'price',
            'link', 'image_link', 'additional_image_link', 'brand', 'mpn',
            'google_product_category', 'custom_label_0', 'custom_label_1', 'custom_label_2',
        ];
        fputcsv($handle, $header);

        $written = 0;
        $heldBack = 0;
        foreach ($rows as $row) {
            if ($row['image_url'] === '') {
                $heldBack++;
                continue;
            }
            $gallery = $row['gallery_images'] !== '' ? $row['gallery_images'] : '';
            fputcsv($handle, [
                $row['shopify_handle'],
                $row['product_name'],
                $this->plainDescription($row),
                'in stock',
                'new',
                // Meta's format: "1094.36 GBP" - amount, space, ISO code. No symbol.
                $row['complete_price_gbp'] . ' GBP',
                sprintf('https://pctechguy.app/premium/%s/preset', $row['ref']),
                $row['image_url'],
                $gallery,
                'PCTechGuy',
                strtoupper($row['shopify_handle']),
                'Electronics > Computers > Desktop Computers',
                $row['usage_type'],
                $row['tier_label'],
                $row['ref'],
            ]);
            $written++;
        }
        fclose($handle);

        if ($heldBack > 0) {
            $this->warn(sprintf(
                'meta: %d system(s) written, %d HELD BACK with no image_url - Meta rejects items without a working image, so add images and re-export.',
                $written,
                $heldBack
            ));
        } else {
            $this->info(sprintf('meta: %d system(s) written.', $written));
        }
    }

    /**
     * TIKTOK SHOP STAGING SHEET, using the column names of the UK Seller Center
     * bulk-listing template (verified 2026-10-19 against seller-uk.tiktok.com
     * university article 7753847099885314).
     *
     * WHY THIS IS A STAGING SHEET AND NOT A READY UPLOAD: since June 2025 TikTok
     * binds every bulk template to ONE leaf category, downloaded inside Seller
     * Center with Category as a locked dropdown - a universal CSV cannot exist,
     * and shipping one that pretended to would fail at upload. So every value
     * TikTok asks for that the catalogue genuinely knows is filled here, and the
     * three cells only the Boss can truthfully fill are left EMPTY rather than
     * invented:
     *   - Category            pick the leaf category in the real template
     *   - Quantity            these are built-to-order; the Boss sets stock policy
     *   - Package weight/size varies by build; no catalogue field carries it
     * The workflow: download the template for the chosen category in Seller
     * Center, then copy this sheet's columns across, then upload.
     *
     * TikTok wants text-only descriptions of 500+ characters and prices as bare
     * numbers (no symbol) - both handled here.
     */
    protected function writeTiktokCsv(string $path, array $rows): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            $this->error('Could not open ' . $path . ' for writing.');
            return;
        }
        $header = [
            'Product Name', 'Product Description', 'Retail Price', 'Quantity',
            'Seller SKU', 'Main Product Image', 'Product Image 2', 'Product Image 3',
            'Product Image 4', 'Product Image 5', 'Product Image 6', 'Product Image 7',
            'Product Image 8', 'Product Image 9',
            'Package Weight (g)', 'Package Length (cm)', 'Package Width (cm)', 'Package Height (cm)',
            'Category', 'Brand',
        ];
        fputcsv($handle, $header);

        $written = 0;
        $heldBack = 0;
        foreach ($rows as $row) {
            if ($row['image_url'] === '') {
                $heldBack++;
                continue;
            }
            $gallery = array_values(array_filter(array_map('trim', explode('|', $row['gallery_images']))));
            fputcsv($handle, [
                $row['product_name'],
                $this->plainDescription($row),
                $row['complete_price_gbp'],
                '', // Quantity: the Boss sets it. Built-to-order, not invented here.
                strtoupper($row['shopify_handle']),
                $row['image_url'],
                $gallery[0] ?? '', $gallery[1] ?? '', $gallery[2] ?? '', $gallery[3] ?? '',
                $gallery[4] ?? '', $gallery[5] ?? '', $gallery[6] ?? '', $gallery[7] ?? '',
                '', '', '', '', // Package weight/length/width/height: no catalogue field carries these.
                '', // Category: locked dropdown in TikTok's real template; the Boss picks it there.
                'PCTechGuy',
            ]);
            $written++;
        }
        fclose($handle);

        if ($heldBack > 0) {
            $this->warn(sprintf(
                'tiktok: %d system(s) written, %d HELD BACK with no image_url (Main Product Image is mandatory).',
                $written,
                $heldBack
            ));
        } else {
            $this->info(sprintf('tiktok: %d system(s) written.', $written));
        }
        $this->comment('tiktok: download the category template in Seller Center (Products > Bulk action), copy these columns across, fill Category / Quantity / package size, then upload.');
    }

    /**
     * GODADDY WEBSITES + MARKETING PRODUCT IMPORT - the store at
     * pctechguyonline.com/shop (format verified 2026-10-19 against GoDaddy help
     * article 16580, "Format my online store product spreadsheet").
     *
     * A fifth format, and a strict one. Only SKU, Name and Price are required,
     * but two traps:
     *   - The SEO Title / SEO Desc columns are DEPRECATED and make the whole
     *     import FAIL if present, so they are never written.
     *   - Headers must be spelled exactly; extras are ignored, but a misspelling
     *     of a real column is not. Only the columns we can truthfully fill are
     *     written at all.
     *
     * SKU uses the same handle as Shopify and Meta, uppercased, so one system
     * keeps one identity on every channel and a re-import overwrites in place
     * (GoDaddy matches on SKU) rather than duplicating.
     *
     * Hidden is TRUE on every row, matching the Shopify file's Published=FALSE:
     * the feed stages the catalogue, the Boss unhides in the store once he is
     * happy with the listing. Nothing goes live on his storefront unseen.
     *
     * Weight/dimensions and Track Inventory are deliberately absent: these are
     * built-to-order systems and no catalogue field carries boxing measurements
     * or stock counts. GoDaddy treats all of those as optional, so leaving them
     * out is honest and loses nothing. Category uses GoDaddy's own nested form
     * ("Parent/Child", max 3 levels) and auto-creates on import.
     *
     * Image URL takes ONE image per product - extra gallery images are added in
     * the store UI afterwards. Unlike Meta and TikTok, an empty image is allowed
     * here, so all 60 rows are written.
     */
    protected function writeGoDaddyCsv(string $path, array $rows): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            $this->error('Could not open ' . $path . ' for writing.');
            return;
        }
        fputcsv($handle, ['SKU', 'Name', 'Price', 'Description', 'Category', 'Image URL', 'Hidden']);

        foreach ($rows as $row) {
            fputcsv($handle, [
                strtoupper($row['shopify_handle']),
                $row['product_name'],
                $row['complete_price_gbp'],
                $this->plainDescription($row),
                sprintf('Premium Systems/%s/%s', $row['usage_label'], $row['tier_label']),
                $row['image_url'],
                'TRUE',
            ]);
        }
        fclose($handle);
    }

    /**
     * One plain-text description for the non-Shopify feeds. Meta requires plain
     * text (no HTML) that differs from the title; TikTok recommends 500+
     * characters. The parts line is the honest content either way.
     */
    protected function plainDescription(array $row): string
    {
        return sprintf(
            '%s custom PC assembled and tested by PCTechGuy before delivery. Complete system price GBP %s including build, testing and delivery. Inside: %s%s',
            $row['usage_label'],
            $row['complete_price_gbp'],
            $this->partsDescription($row),
            filled($row['image_url'] ?? null)
                ? ' Product image is an AI-generated illustrative concept, not a photograph; actual component appearance may vary.'
                : ''
        );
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
