<?php

namespace App\Http\Controllers;

use App\Models\Component;
use App\Services\BuildPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;

/**
 * THE PREMIUM SYSTEMS CATALOGUE, ON THE SITE.
 *
 * Reads app/Support/premium-systems.json - the file `php artisan premium:catalogue`
 * writes from production - and renders it with a usage-type filter and a
 * resolution-tier filter.
 *
 * WHY IT READS A FILE FIRST AND THE DATABASE SECOND: measured 2026-10-17, Neon
 * ran out of quota and pctechguy.app's data routes went to HTTP 500 while the
 * homepage kept serving. A catalogue page that reads the published file renders
 * through that outage, and every price it shows is the price that file recorded
 * when it was generated. Each card says which of the two sources answered and, if
 * it was the file, when it was priced - so a stale price is dated rather than
 * quietly presented as live.
 *
 * When the database IS reachable, every part is re-resolved against the live
 * catalogue and the total is recomputed through the same pricing service the
 * storefront charges with. A part that has gone inactive drops the system out of
 * the page rather than being sold.
 */
class PremiumCatalogueController extends Controller
{
    protected array $catalogue = [];

    protected array $media = [];

    public function __construct()
    {
        $cataloguePath = base_path('app/Support/premium-systems.json');
        $this->catalogue = is_file($cataloguePath)
            ? (json_decode((string) file_get_contents($cataloguePath), true) ?: [])
            : [];
        $mediaPath = base_path('app/Support/premium-system-media.json');
        $media = is_file($mediaPath) ? json_decode((string) file_get_contents($mediaPath), true) : [];
        $this->media = is_array($media) ? $media : [];
    }

    /**
     * Is the catalogue database answering right now?
     *
     * A method rather than an inline query so a test can drive BOTH states. The
     * outage branch is the one that needs proving - it cannot be reached from a
     * test that always has a database - and mocking Eloquent failed, so the seam
     * is explicit instead.
     */
    protected function databaseReachable(): bool
    {
        try {
            Component::query()->where('active', true)->count();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function index(Request $request): View
    {
        $usage = (string) $request->get('usage', '');
        $tier = (string) $request->get('tier', '');

        $databaseReachable = $this->databaseReachable();

        $cells = [];
        $dropped = 0;

        foreach ($this->catalogue['cells'] ?? [] as $cell) {
            if ($usage !== '' && $cell['usageType'] !== $usage) {
                continue;
            }
            if ($tier !== '' && $cell['tier'] !== $tier) {
                continue;
            }

            $systems = [];
            foreach ($cell['systems'] as $system) {
                $ref = $system['ref'] ?? null;
                if (! $ref) {
                    continue;
                }

                $parts = [];
                $live = false;
                if ($databaseReachable) {
                    $live = true;
                    $sum = 0.0;
                    $complete = true;
                    foreach ($system['parts'] ?? [] as $part) {
                        $component = Component::query()->active()->find($part['id'] ?? null);
                        if (! $component) {
                            // A build missing a part cannot be bought, so it is not
                            // shown. This is the storefront rule, applied here.
                            $complete = false;
                            break;
                        }
                        $sum += (float) $component->price;
                        $parts[] = [
                            'id' => $component->id,
                            'name' => $component->name,
                            'category' => $part['category'] ?? '',
                            'price' => (float) $component->price,
                            'image' => $component->image_url,
                        ];
                    }
                    if (! $complete) {
                        $dropped++;
                        continue;
                    }
                    $price = app(BuildPricingService::class)->completePriceForComponents($parts);
                } else {
                    $price = (float) ($system['completePrice'] ?? 0);
                    foreach ($system['parts'] ?? [] as $part) {
                        $parts[] = [
                            'id' => $part['id'],
                            'name' => $part['name'],
                            'category' => $part['category'] ?? '',
                            'price' => (float) $part['price'],
                            'image' => null,
                        ];
                    }
                }

                $media = $this->media[$ref] ?? [];
                $systems[] = [
                    'ref' => $ref,
                    'name' => $system['name'],
                    'price' => $price,
                    'priceFromFile' => (float) ($system['completePrice'] ?? 0),
                    'parts' => $parts,
                    'gpu' => $system['gpu']['name'] ?? null,
                    'cpu' => $system['cpu']['name'] ?? null,
                    'ram' => $system['ram']['name'] ?? null,
                    'image' => $media['image_url'] ?? null,
                    'imageAlt' => $media['image_alt'] ?? $system['name'],
                    'aboveBandMax' => (bool) ($system['aboveBandMax'] ?? false),
                    'bandMax' => (float) ($cell['bandMax'] ?? 0),
                    'usableCeiling' => (float) ($system['usableCeiling'] ?? ($cell['topRungCeiling'] ?? 0)),
                    'componentIds' => $system['componentIds'] ?? [],
                ];
            }

            $cells[] = [
                'usageType' => $cell['usageType'],
                'usageLabel' => $cell['usageLabel'],
                'tier' => $cell['tier'],
                'tierLabel' => $cell['tierLabel'],
                'bandMin' => $cell['bandMin'] ?? 0,
                'bandMax' => $cell['bandMax'] ?? 0,
                'systems' => $systems,
            ];
        }

        $usages = [];
        foreach ($this->catalogue['cells'] ?? [] as $cell) {
            $usages[$cell['usageType']] = $cell['usageLabel'];
        }
        $tiers = [];
        foreach ($this->catalogue['cells'] ?? [] as $cell) {
            $tiers[$cell['tier']] = $cell['tierLabel'];
        }

        return view('premium.index', [
            'cells' => $cells,
            'usages' => $usages,
            'tiers' => $tiers,
            'usage' => $usage,
            'tier' => $tier,
            'generatedAt' => $this->catalogue['generatedAt'] ?? null,
            'databaseReachable' => $databaseReachable,
            'dropped' => $dropped,
            'empty' => $cells === [],
            'total' => array_sum(array_map(fn ($c) => count($c['systems']), $cells)),
        ]);
    }

    /**
     * Load a catalogue system into the builder as a preset. Same contract as the
     * pre-built preset endpoint: it returns the selection the configurator applies,
     * so the customer lands in an editable build rather than a fixed product.
     */
    public function preset(string $ref): JsonResponse
    {
        $entry = null;
        foreach ($this->catalogue['cells'] ?? [] as $cell) {
            foreach ($cell['systems'] as $system) {
                if (($system['ref'] ?? null) === $ref) {
                    $entry = $system;
                    break 2;
                }
            }
        }
        if (! $entry) {
            return response()->json(['success' => false, 'error' => 'Unknown system.'], 404);
        }

        $selection = [];
        foreach ($entry['parts'] ?? [] as $part) {
            $component = Component::query()->active()->find($part['id'] ?? null);
            if (! $component) {
                return response()->json([
                    'success' => false,
                    'error' => 'That system contains a part we can no longer sell, so it cannot be loaded into the builder.',
                ], 409);
            }
            $selection[(string) ($part['category'] ?? 'part')] = [
                'id' => $component->id,
                'name' => $component->name,
                'price' => (float) $component->price,
                'socket' => $component->socket,
                'chipset' => $component->chipset,
                'wattage' => $component->wattage,
                'stock' => $component->stock,
                'specs' => is_array($component->specs) ? $component->specs : [],
            ];
        }

        return response()->json([
            'success' => true,
            'name' => $entry['name'],
            'ref' => $ref,
            'selection' => $selection,
        ]);
    }
}