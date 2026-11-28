<?php

namespace App\Services;

use DateTimeImmutable;
use RuntimeException;
use ZipArchive;

/** Read the actual trade fields, preserving identifiers and fractional pennies. */
class SupplierFeedService
{
    public const SUPPLIERS = ['fivetech', 'caseking', 'westcoast'];
    public array $stats = [];

    public function read(string $supplier, string $file, ?callable $accept = null): array
    {
        if (! in_array($supplier, self::SUPPLIERS, true) || ! is_readable($file)) {
            throw new RuntimeException('Unknown supplier or unreadable feed.');
        }
        $maps = [
            'caseking' => ['name' => 'Description', 'sku' => 'SKU', 'mpn' => 'MPN', 'gtin' => 'EAN', 'net' => 'Reseller Price', 'stock' => 'Stock'],
            'westcoast' => ['name' => 'DESCRIPTION', 'sku' => 'PART NO', 'mpn' => 'PART NO', 'gtin' => 'EAN', 'net' => 'SELL_PRICE', 'stock' => 'QTY'],
            'fivetech' => ['name' => 'Description', 'sku' => 'P/N', 'mpn' => 'P/N', 'net' => 'Trade Price 1-49 Units', 'stock' => 'Qty'],
        ];
        $asOf = filemtime($file);
        if ($supplier === 'fivetech' && preg_match('/(\d{2}-[A-Za-z]{3}-\d{4})/', basename($file), $m)) {
            $date = DateTimeImmutable::createFromFormat('!d-M-Y', $m[1]);
            if ($date === false) {
                throw new RuntimeException('Invalid FiveTech price-list date.');
            }
            $asOf = $date->getTimestamp();
        }
        $rows = $supplier === 'fivetech' ? $this->xlsx($file) : $this->csv($file);
        $out = [];
        $this->stats = ['priced' => 0, 'in_stock' => 0];
        $map = $maps[$supplier];
        foreach ($rows as $row) {
            foreach (['name', 'sku', 'net', 'stock'] as $key) {
                if (! array_key_exists($map[$key], $row)) {
                    throw new RuntimeException("{$supplier}: missing column {$map[$key]}");
                }
            }
            $name = trim($row[$map['name']]);
            $sku = trim($row[$map['sku']]);
            $net = $this->number($row[$map['net']]);
            $stock = $this->number($row[$map['stock']]);
            if ($name === '' || $sku === '' || $net === null || $net <= 0) {
                continue;
            }
            // Condition variants must not be substituted into a new-parts build.
            $condition = $name.' '.($row['Comments'] ?? '');
            $new = ! preg_match('/\b(refurb(?:ished)?|renewed|used|open[ -]box|b[ -]grade|grade\s*[abc])\b/i', $condition);
            $offer = [
                'supplier' => $supplier, 'sku' => $sku, 'name' => $name,
                'mpn' => trim($row[$map['mpn']] ?? ''), 'gtin' => trim($row[$map['gtin'] ?? ''] ?? ''),
                'brand' => trim($row['Brand'] ?? $row['Brands'] ?? $row['MANUFACTURER'] ?? ''),
                'product_type' => trim($row['Type'] ?? $row['GROUP'] ?? ''),
                'supplier_product_id' => trim($row['Caseking_ID'] ?? ''),
                'net' => $net, 'price' => round($net * 1.2, 2), 'currency' => 'GBP',
                'stock' => $stock === null ? 0 : max(0, (int) $stock),
                'in_stock' => $new && $stock !== null && $stock >= 1,
                'as_of' => gmdate('c', $asOf), 'source_file' => basename($file),
            ];
            $this->stats['priced']++;
            $this->stats['in_stock'] += $offer['in_stock'] ? 1 : 0;
            if ($accept === null || $accept($offer)) {
                $out[] = $offer;
            }
        }
        if ($this->stats['priced'] === 0) {
            throw new RuntimeException("{$supplier}: no priced product rows found.");
        }

        return $out;
    }

    private function number(string $value): ?float
    {
        $value = str_replace([',', '£', 'GBP', ' '], '', trim($value));
        return preg_match('/^\d+(?:\.\d+)?\+?$/D', $value) ? (float) rtrim($value, '+') : null;
    }

    private function csv(string $file): \Generator
    {
        $handle = fopen($file, 'rb');
        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            if (! is_array($header)) {
                throw new RuntimeException('Empty CSV feed.');
            }
            $header = array_map(fn ($v) => trim(ltrim($v, "\xEF\xBB\xBF")), $header);
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== count($header)) {
                    throw new RuntimeException('Malformed CSV row: column count differs from header.');
                }
                yield array_combine($header, array_map(fn ($v) => mb_check_encoding($v, 'UTF-8') ? $v : mb_convert_encoding($v, 'UTF-8', 'Windows-1252'), $row));
            }
        } finally {
            fclose($handle);
        }
    }

    private function xml(ZipArchive $zip, string $path): \SimpleXMLElement
    {
        $body = $zip->getFromName($path);
        if ($body === false || stripos($body, '<!DOCTYPE') !== false) {
            throw new RuntimeException('Invalid XLSX XML part: '.$path);
        }
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false) {
            throw new RuntimeException('Malformed XLSX XML part: '.$path);
        }
        return $xml;
    }

    private function xlsx(string $file): \Generator
    {
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Cannot open FiveTech workbook.');
        }
        try {
            $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $shared = $this->xml($zip, 'xl/sharedStrings.xml');
                foreach ($shared->children($ns)->si as $item) {
                    $strings[] = implode('', array_map('strval', $item->xpath('.//*[local-name()="t"]')));
                }
            }
            $relations = [];
            foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->children() as $rel) {
                if ((string) $rel['TargetMode'] !== 'External') {
                    $relations[(string) $rel['Id']] = (string) $rel['Target'];
                }
            }
            foreach ($this->xml($zip, 'xl/workbook.xml')->children($ns)->sheets->sheet as $sheet) {
                $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $target = $relations[$rid] ?? '';
                $path = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                $xml = $this->xml($zip, $path);
                $header = null;
                foreach ($xml->children($ns)->sheetData->row as $row) {
                    $cells = [];
                    foreach ($row->c as $cell) {
                        $attributes = $cell->attributes();
                        $column = preg_replace('/\d+/', '', (string) $attributes['r']);
                        $value = (string) $cell->v;
                        if ((string) $attributes['t'] === 's') {
                            $value = $strings[(int) $value] ?? '';
                        } elseif ((string) $attributes['t'] === 'inlineStr') {
                            $value = implode('', array_map('strval', $cell->xpath('.//*[local-name()="t"]')));
                        }
                        $cells[$column] = trim($value);
                    }
                    if ($header === null) {
                        if (in_array('P/N', $cells, true) && in_array('Trade Price 1-49 Units', $cells, true)) {
                            $header = $cells;
                        }
                        continue;
                    }
                    $record = [];
                    foreach ($header as $column => $label) {
                        if ($label !== '') {
                            $record[$label] = $cells[$column] ?? '';
                        }
                    }
                    yield $record;
                }
            }
        } finally {
            $zip->close();
        }
    }
}
