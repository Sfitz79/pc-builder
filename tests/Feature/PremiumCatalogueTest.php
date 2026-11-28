<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * STRUCTURE of the premium catalogue, provable without a database.
 *
 * WHY THE CLAIM-CHECKS LIVE SOMEWHERE ELSE: this project's test suite runs against
 * an in-memory SQLite database, so anything asserted here about catalogue PRICES
 * or ACTIVE flags would be asserting against a fixture, not the 2,700-row
 * production catalogue the file was generated from. A green test in that shape is
 * exactly the "local SQLite is not production Postgres" trap. So this class
 * proves the shape of the promise, and the truth of the numbers is proved by:
 *
 *     php scripts/verify-premium-catalogue.php     (read-only, guarded to Neon)
 *
 * @see \scripts\verify-premium-catalogue.php
 */
class PremiumCatalogueTest extends TestCase
{
    protected array $catalogue;

    protected function setUp(): void
    {
        parent::setUp();
        $path = base_path('app/Support/premium-systems.json');
        $this->assertFileExists($path, 'The premium catalogue has not been generated. Run: php artisan premium:catalogue');
        $this->catalogue = json_decode(file_get_contents($path), true);
        $this->assertIsArray($this->catalogue, 'The premium catalogue is not valid JSON.');
    }

    public function test_every_usage_type_has_available_systems_in_each_of_the_three_tiers(): void
    {
        $workloads = config('workloads.workloads');
        $segments = config('workloads.segments');

        $this->assertNotNull($workloads['egaming'] ?? null, 'The e-gamer usage type is missing.');
        $this->assertSame('gaming', $workloads['egaming']['segment'], 'E-gamer must be a gaming-segment workload so the three tiers apply.');
        $this->assertTrue($segments['gaming']['resolutionRelevant'], 'Gaming must be resolution-relevant or the tiers are meaningless.');
        $this->assertArrayHasKey('minRamGb', $workloads['egaming'], 'E-gamer must declare its own memory floor, or the label means nothing.');

        $this->assertSame(['1080p', '1440p', '4k'], array_column($this->catalogue['cells'], 'tier', null) ? array_values(array_unique(array_column($this->catalogue['cells'], 'tier'))) : []);
        $this->assertCount(3, array_unique(array_column($this->catalogue['cells'], 'tier')));

        foreach (['gaming', 'egaming', 'streaming', 'creation'] as $usageType) {
            foreach (['1080p', '1440p', '4k'] as $tier) {
                $cell = $this->cell($usageType, $tier);
                $this->assertGreaterThanOrEqual(1, count($cell['systems']), sprintf('%s / %s must offer at least one verified system.', $usageType, $tier));
                $this->assertLessThanOrEqual(5, count($cell['systems']), sprintf('%s / %s must not exceed five systems.', $usageType, $tier));
            }
        }
    }

    public function test_the_five_systems_in_a_cell_are_distinct_and_price_ordered(): void
    {
        foreach ($this->catalogue['cells'] as $cell) {
            $signatures = [];
            $previous = 0.0;
            foreach ($cell['systems'] as $system) {
                $signature = implode(',', $system['componentIds']);
                $this->assertNotContains(
                    $signature,
                    $signatures,
                    sprintf('%s / %s lists the same system twice.', $cell['usageType'], $cell['tierLabel'])
                );
                $signatures[] = $signature;
                $this->assertGreaterThan(
                    $previous,
                    (float) $system['completePrice'],
                    sprintf('%s / %s is not in ascending price order.', $cell['usageType'], $cell['tierLabel'])
                );
                $previous = (float) $system['completePrice'];
            }
        }
    }

    public function test_every_system_has_a_unique_reference_and_name(): void
    {
        $refs = [];
        $names = [];
        foreach ($this->catalogue['cells'] as $cell) {
            foreach ($cell['systems'] as $system) {
                $this->assertNotContains($system['ref'], $refs, 'System references must map to unique Shopify SKUs.');
                $this->assertNotContains($system['name'], $names, 'System names must be unique in the storefront.');
                $refs[] = $system['ref'];
                $names[] = $system['name'];
            }
        }
    }

    public function test_every_system_is_complete_and_carries_a_cpu_and_a_gpu(): void
    {
        foreach ($this->catalogue['cells'] as $cell) {
            foreach ($cell['systems'] as $system) {
                $this->assertNotNull($system['cpu'] ?? null, $system['ref'] . ' has no CPU.');
                $this->assertNotNull($system['gpu'] ?? null, $system['ref'] . ' has no GPU.');
                $this->assertGreaterThanOrEqual(6, count($system['parts']), $system['ref'] . ' is not a complete system.');
                $this->assertNotEmpty($system['name'], $system['ref'] . ' has no name.');
                $this->assertNotEmpty($system['componentIds'], $system['ref'] . ' cannot be re-verified without part ids.');
            }
        }
    }

    public function test_every_component_has_a_customer_usable_name(): void
    {
        foreach ($this->catalogue['cells'] as $cell) {
            foreach ($cell['systems'] as $system) {
                foreach ($system['parts'] as $part) {
                    $this->assertGreaterThanOrEqual(
                        3,
                        mb_strlen(trim((string) ($part['name'] ?? ''))),
                        sprintf('%s has an unusable %s name.', $system['ref'], $part['category'] ?? 'component')
                    );
                }
            }
        }
    }

    public function test_recorded_part_prices_sum_to_the_sourced_parts_cost(): void
    {
        foreach ($this->catalogue['cells'] as $cell) {
            foreach ($cell['systems'] as $system) {
                $partsCost = array_sum(array_column($system['parts'], 'price'));
                $this->assertEqualsWithDelta(
                    (float) $system['partsCost'],
                    $partsCost,
                    0.02,
                    $system['ref'] . ' has part prices that do not match its sourced parts cost.'
                );
            }
        }
    }

    public function test_the_published_pricing_model_matches_the_live_config(): void
    {
        // If the pricing config ever changes and the catalogue is not regenerated,
        // every published price becomes a claim the engine no longer supports.
        $pricing = $this->catalogue['pricingModel'];
        $this->assertEqualsWithDelta((float) config('pricing.service_charge', 0), (float) $pricing['serviceCharge'], 0.001);
        $this->assertEqualsWithDelta((float) config('pricing.margin_rate', 0), (float) $pricing['marginRate'], 0.0001);
        $this->assertEqualsWithDelta((float) config('pricing.merchant_rate', 0), (float) $pricing['merchantRate'], 0.0001);
    }

    public function test_no_system_claims_to_be_in_a_band_it_is_not(): void
    {
        $labels = ['1080p' => '1080p', '1440p' => '1440p', '4k' => '4K'];
        // Measured band maxima, in order. The catalogue records topRungCeiling, but
        // the ceiling is DERIVED here from the bands themselves so a catalogue file
        // generated before that field existed is still checked rather than skipped.
        $bandMax = ['1080p' => 1200.0, '1440p' => 1630.0, '4k' => 3500.0];
        $bandOrder = ['1080p', '1440p', '4k'];

        foreach ($this->catalogue['cells'] as $cell) {
            $this->assertArrayHasKey($cell['tier'], $labels);
            $this->assertSame($labels[$cell['tier']], $cell['tierLabel']);
            $this->assertGreaterThan(0, (int) $cell['floorGpuTier']);
            $this->assertGreaterThan($cell['bandMin'], $cell['bandMax'], 'A band where min >= max cannot be published.');

            $position = array_search($cell['tier'], $bandOrder, true);
            $next = $bandOrder[$position + 1] ?? null;
            $derivedCeiling = $next ? $bandMax[$next] : $bandMax[$cell['tier']];
            $ceiling = (float) ($cell['topRungCeiling'] ?? $derivedCeiling);

            $systems = $cell['systems'];
            $lastIndex = count($systems) - 1;
            foreach ($systems as $index => $system) {
                $price = (float) $system['completePrice'];
                $this->assertGreaterThanOrEqual($cell['bandMin'], $price, $system['ref'] . ' is priced below its own band.');
                // Every system must sit inside the ceiling it is allowed to use -
                // the top rung may cross into the next band's range, nothing may
                // cross the ceiling itself.
                $this->assertLessThanOrEqual($ceiling, $price, $system['ref'] . ' is priced above even its usable ceiling.');

                // And the file must TELL the truth about sitting above its own
                // band's guide maximum, rather than the number being quietly bent
                // to fit. Measured 2026-10-17: eight systems legitimately land
                // between GBP 1,200 and GBP 1,630 in the 1080p/1440p cells.
                $shouldFlag = $price > ((float) $cell['bandMax']) + 0.01;
                $this->assertSame(
                    $shouldFlag,
                    (bool) ($system['aboveBandMax'] ?? false),
                    $system['ref'] . ' does not declare whether it is above its own band maximum (price ' . $price . ', band max ' . $cell['bandMax'] . ').'
                );
            }
        }
    }

    protected function cell(string $usageType, string $tier): array
    {
        foreach ($this->catalogue['cells'] as $cell) {
            if ($cell['usageType'] === $usageType && $cell['tier'] === $tier) {
                return $cell;
            }
        }
        $this->fail(sprintf('No catalogue cell for %s / %s.', $usageType, $tier));
    }
}
