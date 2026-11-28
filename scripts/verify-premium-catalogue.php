<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

require __DIR__.'/genie-prod-guard.php';

use App\Models\CompatibilityRule;
use App\Models\Component;
use App\Services\AIRecommendationService;
use App\Services\BuildPricingService;
use App\Services\CompatibilityService;
use App\Services\PriceIntegrityService;
use App\Services\SupplierFeedService;
use App\Services\SupplierSourcingService;

$cataloguePath = base_path('app/Support/premium-systems.json');
$catalogue = is_file($cataloguePath)
    ? json_decode((string) file_get_contents($cataloguePath), true)
    : null;

if (! is_array($catalogue) || ! is_array($catalogue['cells'] ?? null)) {
    fwrite(STDERR, "Catalogue is missing or invalid JSON.\n");
    exit(1);
}

$systems = [];
$ids = [];
foreach ($catalogue['cells'] as $cell) {
    foreach ($cell['systems'] ?? [] as $system) {
        $system['_floorGpuTier'] = (int) ($cell['floorGpuTier'] ?? 0);
        $systems[] = $system;
        foreach ($system['componentIds'] ?? [] as $id) {
            $ids[(int) $id] = true;
        }
    }
}

if ($systems === [] || $ids === []) {
    fwrite(STDERR, "Catalogue contains no systems or component IDs.\n");
    exit(1);
}

$components = Component::query()
    ->with('category')
    ->whereIn('id', array_keys($ids))
    ->get()
    ->keyBy(fn (Component $component) => (int) $component->id);
$integrity = app(PriceIntegrityService::class);
$recommendations = app(AIRecommendationService::class);
$pricing = app(BuildPricingService::class);
$sourcing = app(SupplierSourcingService::class);
$compatibility = app(CompatibilityService::class);
$rules = CompatibilityRule::query()->where('active', true)->get();
$offers = $sourcing->storedOffers();
$mediaPath = base_path('app/Support/premium-system-media.json');
$media = is_file($mediaPath)
    ? json_decode((string) file_get_contents($mediaPath), true)
    : [];
$media = is_array($media) ? $media : [];

$errors = [];
$checkedSignatures = [];
$compatibleBuilds = 0;
$componentImageIds = [];
$freshComponents = [];

foreach ($components as $id => $component) {
    if (filled($component->image_url)) {
        $componentImageIds[$id] = true;
    }
}

foreach ($systems as $system) {
    $ref = (string) ($system['ref'] ?? 'unknown');
    $parts = $system['parts'] ?? [];
    $partIds = array_map(fn (array $part) => (int) ($part['id'] ?? 0), $parts);
    $systemIds = array_map('intval', $system['componentIds'] ?? []);

    if (count($parts) !== count(Component::REQUIRED_CATEGORIES)
        || count(array_unique(array_column($parts, 'category'))) !== count(Component::REQUIRED_CATEGORIES)
        || array_diff(Component::REQUIRED_CATEGORIES, array_column($parts, 'category')) !== []) {
        $errors[] = "{$ref}: required component categories are missing or duplicated.";
        continue;
    }
    if (count($partIds) !== count(array_unique($partIds))
        || $partIds !== $systemIds) {
        $errors[] = "{$ref}: parts and componentIds do not match exactly.";
        continue;
    }

    $selected = [];
    $componentModels = [];
    $gpu = null;
    foreach ($parts as $part) {
        $id = (int) ($part['id'] ?? 0);
        $component = $components->get($id);
        if (! $component instanceof Component || ! $component->active || (int) $component->stock < 1) {
            $errors[] = "{$ref}: component {$id} is missing, inactive, or out of stock.";
            continue 2;
        }
        $fresh = $integrity->freshness($component);
        if (! $fresh['fresh']) {
            $errors[] = "{$ref}: component {$id} has stale price evidence ({$fresh['reason']}).";
            continue 2;
        }
        $freshComponents[$id] = true;

        $category = (string) $component->category?->slug;
        if ($category !== (string) ($part['category'] ?? '')) {
            $errors[] = "{$ref}: component {$id} category no longer matches the catalogue.";
            continue 2;
        }

        $selectionData = $compatibility->componentSelectionData($component);
        $selected[$category] = $selectionData;
        $componentModels[$id] = $component;
        if ($category === 'gpu') {
            $gpu = $component;
        }
    }
    if (! $gpu instanceof Component
        || $recommendations->gpuPerformanceTierPublic($gpu) < (int) ($system['_floorGpuTier'] ?? 0)) {
        $errors[] = "{$ref}: GPU does not meet the recorded resolution floor.";
        continue;
    }

    $feedQuote = $sourcing->quote(
        array_map(
            fn (Component $component) => [
                'id' => (int) $component->id,
                'price' => (float) $component->price,
            ],
            $componentModels
        ),
        $offers
    );
    foreach ($componentModels as $id => $component) {
        $offer = $feedQuote['selected'][$id] ?? null;
        if (! is_array($offer)
            || ! in_array($offer['supplier'] ?? null, SupplierFeedService::SUPPLIERS, true)
            || ! in_array($offer['match'] ?? null, ['gtin', 'mpn'], true)) {
            $errors[] = "{$ref}: component {$id} has no current exact GTIN/MPN supplier offer.";
            continue 2;
        }
    }

    $priced = $pricing->sourcedParts($componentModels);
    foreach ($parts as $part) {
        $id = (int) $part['id'];
        $expected = $priced['snapshots'][$id] ?? null;
        if ($expected === null || abs((float) $part['price'] - (float) $expected) > 0.02) {
            $errors[] = "{$ref}: component {$id} price does not match the current selected supplier offer.";
            continue 2;
        }
    }
    if (abs((float) $system['partsCost'] - (float) $priced['total']) > 0.02
        || abs((float) $system['completePrice'] - $pricing->completePrice($priced['total'])) > 0.02) {
        $errors[] = "{$ref}: parts total or complete system price does not match live pricing.";
        continue;
    }

    $signature = implode(',', $systemIds);
    if (! isset($checkedSignatures[$signature])) {
        if ($rules->isEmpty()) {
            $errors[] = 'No active compatibility rules exist; compatibility cannot be verified.';
            continue;
        }
        foreach ($rules as $rule) {
            if (! $rule->evaluate($selected)) {
                $evidence = match ($rule->rule_type) {
                    'clearance_check' => [
                        'gpu_id' => $selected['gpu']['id'] ?? null,
                        'gpu_length' => $selected['gpu']['specs']['length'] ?? $selected['gpu']['length'] ?? null,
                        'case_id' => $selected['case']['id'] ?? null,
                        'case_max_gpu_length' => $selected['case']['specs']['max_gpu_length'] ?? $selected['case']['max_gpu_length'] ?? null,
                    ],
                    'form_factor_match' => [
                        'motherboard_id' => $selected['motherboard']['id'] ?? null,
                        'board_form_factor' => $selected['motherboard']['specs']['form_factor'] ?? $selected['motherboard']['form_factor'] ?? null,
                        'case_id' => $selected['case']['id'] ?? null,
                        'case_supported_form_factors' => $selected['case']['specs']['supported_form_factors'] ?? null,
                    ],
                    default => [],
                };
                $errors[] = "{$ref}: active compatibility rule '{$rule->name}' failed; evidence="
                    .json_encode($evidence, JSON_UNESCAPED_SLASHES);
            }
        }
        $case = $components->get((int) ($selected['case']['id'] ?? 0));
        if (! $case instanceof Component || ! $recommendations->caseMeetsQualityPolicy($case)) {
            $errors[] = "{$ref}: case does not meet the minimum price and verified PSU-shroud policy.";
        }
        $checkedSignatures[$signature] = true;
        $compatibleBuilds++;
    }
}

$systemImages = 0;
foreach ($systems as $system) {
    $image = $media[$system['ref']]['image_url'] ?? '';
    if (is_string($image) && trim($image) !== '') {
        $systemImages++;
    }
}

printf("production database: %s\n", Illuminate\Support\Facades\DB::connection()->getDriverName());
printf("systems checked: %d across %d cells\n", count($systems), count($catalogue['cells']));
printf(
    "selected components: %d; active and in stock: %d\n",
    count($ids),
    $components->filter(fn (Component $component) => $component->active && (int) $component->stock > 0)->count()
);
printf("fresh price evidence: %d/%d selected components\n", count($freshComponents), count($ids));
printf("distinct compatible builds checked: %d; active rules: %d\n", $compatibleBuilds, $rules->count());
printf("selected components with image URLs: %d/%d\n", count($componentImageIds), count($ids));
printf("system hero images for Shopify: %d/%d\n", $systemImages, count($systems));

if ($errors !== []) {
    fwrite(STDERR, "Verification failed with ".count($errors)." issue(s):\n");
    foreach (array_slice($errors, 0, 100) as $error) {
        fwrite(STDERR, " - {$error}\n");
    }
    exit(1);
}

echo "All systems passed production component, feed, compatibility, case-policy, and price checks.\n";
echo "Read-only verification; no database writes performed.\n";
