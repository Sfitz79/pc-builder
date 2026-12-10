<?php

namespace App\Services;

final class MemoryFormFactor
{
    public static function module(array $ram): ?string
    {
        foreach ([$ram['specs']['form_factor'] ?? null, $ram['form_factor'] ?? null, $ram['name'] ?? null] as $value) {
            if (($format = self::normalise($value)) !== null) {
                return $format;
            }
        }

        return null;
    }

    public static function slot(array $board): ?string
    {
        $specs = $board['specs'] ?? [];
        // A motherboard's own chassis size (e.g. Mini-ITX) is not its
        // memory slot type. Explicit slot data takes priority over any fallback.
        foreach ([$specs['memory_slot_type'] ?? null, $specs['memory_form_factor'] ?? null,
            $specs['ram_form_factor'] ?? null, $board['memory_slot_type'] ?? null, $board['name'] ?? null] as $value) {
            if (($format = self::normalise($value)) !== null) {
                return $format;
            }
        }

        $name = (string) ($board['name'] ?? '');
        if (preg_match('/\bTUF\s+Gaming\s+B550-PLUS\b/i', $name)) {
            return 'DIMM';
        }

        return null;
    }

    public static function fits(?array $ram, ?array $board): bool
    {
        if ($ram === null || $board === null) {
            return true;
        }

        $module = self::module($ram);
        $slot = self::slot($board);

        // Short modules require explicit evidence of a short slot. Most
        // desktop catalogue boards do not publish slot geometry in the feed.
        // Leave otherwise unknown legacy entries to the existing DDR checks.
        return ($module === 'SO-DIMM') === ($slot === 'SO-DIMM');
    }

    private static function normalise(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        if (preg_match('/\b(?:SO[\s\p{Pd}]*DIMM|CSODIMM)\b|\b26[02][\s\p{Pd}]*pin\b/iu', $value)) {
            return 'SO-DIMM';
        }

        if (preg_match('/\b(?:DIMM|UDIMM|CUDIMM|RDIMM|LRDIMM)\b|\b(?:240|288)[\s\p{Pd}]*pin\b/iu', $value)) {
            return 'DIMM';
        }

        return null;
    }
}
