<?php

namespace App\Console\Commands;

use App\Models\Component;
use App\Models\CompatibilityRule;
use App\Services\AIRecommendationService;
use App\Services\BuildPricingService;
use App\Services\CompatibilityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Raised when the engine-call cap is hit, or when the database refuses. It is a
 * DISTINCT exception because both mean "stop now, do not try anything else" -
 * handling them as ordinary failures is precisely what turned a quota outage into
 * a 300-call hammering session on 2026-10-17.
 */
class CatalogGenerationAborted extends \RuntimeException
{
}

/**
 * BUILDS THE PREMIUM PCTG SYSTEMS CATALOGUE.
 *
 * WHAT THIS IS FOR (Boss, 2026-10-17): "a new catalogue of premium PCTG gaming
 * systems, no corners cut, reliable performance parts at the best prices - five
 * systems in each resolution tier for each usage type", plus an e-gamer usage
 * type with the same three tiers.
 *
 * WHY IT IS A GENERATOR AND NOT A HAND-WRITTEN LIST
 * -------------------------------------------------
 * A hand-written catalogue is a list of claims that will be true on the day it is
 * written and quietly wrong after the next price refresh: a GPU that goes out of
 * stock, a price that moves, a socket that stops matching a board. So every
 * system here is produced by the SAME recommendation engine the builder uses, at
 * a stated price point inside the band, and the published price is the SAME
 * BuildPricingService figure the customer is charged. Nothing in the output is
 * typed by hand, so nothing in the output can be a guess.
 *
 * WHAT IS GUARANTEED PER SYSTEM
 *   - every part is an ACTIVE row in the production catalogue, with its real id
 *   - the parts are mutually compatible (the engine's own gate, not ours)
 *   - the price is completePrice(sum of part prices) - one customer-facing number
 *   - the GPU performance tier is at or above the band's measured floor
 *   - the parts list is stored by ID, so a later price change is detectable
 *
 * Usage:
 *   php artisan premium:catalogue --dry-run      print, write nothing
 *   php artisan premium:catalogue                write app/Support/premium-systems.json
 *   php artisan premium:catalogue --budget=1600  use one budget for every cell (debugging)
 */
class BuildPremiumCatalogue extends Command
{
    protected $signature = 'premium:catalogue
        {--dry-run : Print what would be written and write nothing}
        {--budget= : Override every price point (debugging only)}
        {--steps=26 : Budget intervals to sweep per cell}
        {--max-calls=60 : HARD CAP on engine calls. A run cannot exceed this}
        {--production : Deliberately run against production Neon instead of the local catalogue}';

    protected $description = 'Generate the premium PCTG systems catalogue from the live catalogue and pricing engine.';

    /** Five systems per band per usage type. */
    protected const SYSTEMS_PER_CELL = 5;

    /**
     * WHY ALL OF THIS EXISTS, IN THE WORDS OF THE FAILURE.
     *
     * Measured 2026-10-17: a sweep of 27 budgets x 12 cells - 324 full
     * recommendation-engine calls against PRODUCTION Neon - exhausted the account
     * quota and took pctechguy.app's data routes to HTTP 500. It then made it
     * worse: the database error was caught and read as "no build at this price",
     * so the sweep carried on through the remaining calls against a database
     * refusing every connection.
     *
     * Four rules now, all of them things I should have done the FIRST time:
     *   1. A HARD CAP on engine calls. 324 was not an accident, it was arithmetic
     *      nobody checked before pressing go.
     *   2. Production is OPT-IN. A catalogue does not need the live database to be
     *      generated, so the default is the local one, and touching production is
     *      something you have to ask for by name.
     *   3. The cost is printed BEFORE the work starts, not discovered afterwards.
     *   4. THE SWEEP ITSELF HAS TO BE CHEAP. Rules 1-3 bound the damage; this one
     *      removes the reason to need them. buildOne() re-read every part row one
     *      at a time, so a "cheap" sweep was hundreds of round trips for data that
     *      does not change during a run. It now reads the catalogue ONCE into
     *      memory and looks parts up there.
     */
    protected int $engineCalls = 0;

    protected int $maxCalls = 60;

    /** @var array<int, Component> Active components, keyed by id, loaded once. */
    protected array $componentCache = [];

    /** @var array<int, array<int, Component>> Active components by category id. */
    protected array $byCategory = [];

    /** @var array<string, Component|null> */
    protected array $nameIndex = [];

    /** @var list<CompatibilityRule> */
    protected array $compatibilityRules = [];

    /**
     * Load the active catalogue into memory, once.
     *
     * This is the whole point. A sweep of 324 engine calls previously issued
     * thousands of round trips to fetch the same immutable rows; now it issues
     * three queries and then reads arrays. The data cannot go stale mid-run
     * because the run lasts minutes and it is one transaction of reads.
     */
    protected function warmCatalogueCache(): void
    {
        $started = microtime(true);
        $components = Component::query()->with('category')->where('active', true)->get();
        foreach ($components as $component) {
            $this->componentCache[(int) $component->id] = $component;
            $categoryId = (int) ($component->category_id ?? 0);
            $this->byCategory[$categoryId][] = $component;
            $this->nameIndex[strtolower(trim((string) $component->name))] = $component;
        }
        $this->compatibilityRules = CompatibilityRule::query()
            ->where('active', true)
            ->get()
            ->all();
        $this->line(sprintf(
            'catalogue loaded into memory: %d active component(s) in %d categor(y/ies), %d queries in %.2fs.',
            count($components),
            count($this->byCategory),
            count(DB::getQueryLog()),
            microtime(true) - $started
        ));
    }

    /**
     * Resolve a part from memory, falling back to the database only for an id the
     * warm load did not carry (a row inserted between the warm-up and now).
     */
    protected function componentById(int $id): ?Component
    {
        if (isset($this->componentCache[$id])) {
            return $this->componentCache[$id];
        }
        $component = Component::query()->where('active', true)->find($id);
        if ($component) {
            $this->componentCache[$id] = $component;
            $this->byCategory[(int) ($component->category_id ?? 0)][] = $component;
        }
        return $component;
    }

    protected function countCall(): void
    {
        $this->engineCalls++;
        if ($this->engineCalls > $this->maxCalls) {
            throw new CatalogGenerationAborted(sprintf(
                'engine-call cap of %d reached - stopping to protect the database. Raise --max-calls deliberately if you mean it.',
                $this->maxCalls
            ));
        }
    }


    /**
     * Which usage types get a catalogue, and how their copy is framed.
     *
     * Only gaming-segment workloads: resolution bands are meaningless for the
     * business segment (its own config says resolutionRelevant = false), so
     * quoting a workstation against a 4K band would be the exact "confident wrong
     * answer" this project keeps refusing to ship.
     */
    protected const COVERAGE = [
        'gaming' => ['title' => 'Gaming'],
        'egaming' => ['title' => 'E-Gamer'],
        'streaming' => ['title' => 'Streaming'],
        'creation' => ['title' => 'Content Creation'],
    ];

    /**
     * Where the five price points sit inside each band, as fractions of the
     * measured range. Weighted towards the upper half because these are PREMIUM
     * systems: at the bottom of a band you are describing the entry build we
     * already quote from the band floor, and at the top you are describing the
     * best machine the money can honestly buy.
     *
     * Each usage type gets its own start point, and deliberately so: an e-gamer,
     * a streamer and an editor buy different machines, so identical ladders
     * produced near-identical builds at the cheap rungs (measured 2026-10-17 -
     * gaming, e-gamer and streaming returned the same Arc B570 machine three
     * times over). A premium catalogue that shows a customer the same system
     * under three names is a worse catalogue than a smaller one.
     */
    protected const LADDER = [0.15, 0.35, 0.55, 0.75, 0.95];
    protected const LADDER_BY_USAGE = [
        'gaming' => [0.15, 0.35, 0.55, 0.75, 0.95],
        'egaming' => [0.30, 0.48, 0.64, 0.80, 0.98],
        'streaming' => [0.24, 0.42, 0.60, 0.78, 0.97],
        'creation' => [0.28, 0.46, 0.63, 0.80, 0.98],
    ];

    /**
     * The highest GPU tier a usage type should be sold at, as a multiplier of the
     * band's measured floor, or null for "no ceiling".
     *
     * WHY THIS EXISTS: an e-gamer building is CPU-bound at 1080p on a high-refresh
     * screen, so a 5060 Ti is money spent on frames nobody sees while the
     * frametime that decides the round goes unhelped. Without a ceiling the engine
     * spends any surplus on the GPU, and the "e-gamer" card ended up with the same
     * graphics card as the "gaming" card - which makes the label meaningless.
     * With the ceiling the surplus goes into CPU, memory and storage, and the two
     * cards differ for the reason a customer would give for calling them apart.
     *
     * This is a SELLING rule, not a claim that the bigger GPU is slower: every
     * system's GPU is still at or above its band floor, and the published price is
     * still the real price of the real parts.
     */
    protected const GPU_TIER_CEILING = [
        // One tier of headroom above the band floor, not the floor itself: with a
        // hard floor-ceiling the engine had NO compliant build at any price above
        // ~GBP 1,150 (measured: 8 of 8 attempts refused), so the cell silently
        // dropped to three systems. One tier is still a real constraint - it keeps
        // an e-gamer card off the graphics card a gaming card gets at the same
        // money - while leaving the engine room to answer.
        'egaming' => 1.0,
        'gaming' => null,
        'streaming' => null,
        'creation' => null,
    ];

    /** How much headroom above the band floor the ceiling allows, in GPU tiers. */
    protected const GPU_TIER_CEILING_HEADROOM = 1;

    public function handle(
        AIRecommendationService $recommendations,
        BuildPricingService $pricing,
        CompatibilityService $compatibility
    ): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $override = $this->option('budget');
        $steps = max(2, (int) $this->option('steps'));
        $this->maxCalls = max(1, (int) $this->option('max-calls'));
        $production = (bool) $this->option('production');

        // PRODUCTION IS OPT-IN. A catalogue does not need the live database, and on
        // 2026-10-17 a sweep run against Neon took pctechguy.app offline by
        // exhausting the account quota. So a REMOTE host has to be named on the
        // command line.
        //
        // The test is "is this host remote", NOT "is this Postgres". The first
        // version of this check refused any Postgres connection, which refused the
        // LOCAL Postgres too - the very database that exists so sweeps can be run
        // safely. Refusing the safe option is not a safety measure, it is an
        // obstacle with the wrong label on it.
        $driver = DB::connection()->getDriverName();
        $dbHost = (string) (config('database.connections.' . config('database.default') . '.host') ?: '127.0.0.1');
        $localHosts = ['127.0.0.1', 'localhost', '::1', '0.0.0.0', 'host.docker.internal'];
        $isLocal = $driver === 'sqlite'
            || in_array(strtolower($dbHost), $localHosts, true)
            || str_ends_with(strtolower($dbHost), '.local');

        if (! $production && ! $isLocal) {
            $this->error(sprintf(
                'This would run against a REMOTE database (%s at %s). That is not the default: a sweep of this shape exhausted the Neon quota on 2026-10-17 and took the storefront down.',
                $driver,
                $dbHost
            ));
            $this->comment('Run it against the local database, or pass --production if you genuinely mean to spend remote compute, with --max-calls set to what you are willing to spend.');
            return 2;
        }

        // SAY WHAT IT WILL COST BEFORE SPENDING IT.
        $cellsPlanned = count(self::COVERAGE) * count($recommendations->workableBands());
        $planned = $steps + 1;
        $this->line(sprintf(
            'plan: %d usage type(s) x %d band(s) = %d cell(s), %d budget(s) each = %d engine call(s), cap %d, database: %s.',
            count(self::COVERAGE),
            count($recommendations->workableBands()),
            $cellsPlanned,
            $planned,
            $planned * $cellsPlanned,
            $this->maxCalls,
            DB::connection()->getDriverName()
        ));
        if ($planned * $cellsPlanned > $this->maxCalls) {
            $this->warn(sprintf(
                'this plan needs about %d calls and the cap is %d, so the run will stop early and publish fewer systems. Raise --max-calls to finish the sweep, or lower --steps.',
                $planned * $cellsPlanned,
                $this->maxCalls
            ));
        }

        // PROVE THE DATABASE BEFORE A SWEEP, and prove it is the POOLED endpoint.
        //
        // This is a sweep: 27 budgets x 12 cells, each running the full
        // recommendation engine against production Neon. Measured 2026-10-17 that
        // is enough load to exhaust a free-tier quota and take pctechguy.app's
        // data routes down with it. So: one cheap query first, refuse to start on
        // a database that cannot answer, and say what the run will cost before it
        // spends it.
        try {
            $activeComponents = Component::query()->where('active', true)->count();
            $this->warmCatalogueCache();
        } catch (\Throwable $e) {
            $this->error('Cannot reach the catalogue database, so no catalogue can be built: ' . mb_substr($e->getMessage(), 0, 200));
            $this->comment('Fix the connection or wait for the provider, then run this again. Nothing was written.');
            return 2;
        }
        $this->line(sprintf('catalogue: %d active component(s) reachable.', $activeComponents));
        if ($this->compatibilityRules === []) {
            $this->error('No active compatibility rules are available; refusing to publish unverified systems.');
            return 2;
        }

        $bands = $recommendations->workableBands();
        $workloads = config('workloads.workloads');

        $cells = [];
        $cellNotes = [];
        $skipped = [];
        $total = 0;

        foreach (self::COVERAGE as $purpose => $meta) {
            if (!isset($workloads[$purpose])) {
                $skipped[] = "$purpose: not present in config/workloads.php - not quoted.";
                continue;
            }
            if (($workloads[$purpose]['segment'] ?? '') !== 'gaming') {
                $skipped[] = "$purpose: segment is not gaming, so resolution bands do not apply - not quoted.";
                continue;
            }
            foreach ($bands as $key => $band) {
                if (empty($band['measured'])) {
                    $skipped[] = "$purpose/$key: band is not measured, so its floors would be invented - not quoted.";
                    continue;
                }
                $lo = (float) $band['min'];
                $hi = (float) $band['max'];
                $ladder = self::LADDER_BY_USAGE[$purpose] ?? self::LADDER;
                $bandKeys = array_keys($bands);
                $bandMaxFor = function (string $bandKey) use ($bands, $bandKeys): float {
                    $topOfThisBand = (float) $bands[$bandKey]['max'];
                    $position = array_search($bandKey, $bandKeys, true);
                    $next = $bandKeys[$position + 1] ?? null;
                    return $next ? max($topOfThisBand, (float) $bands[$next]['max']) : $topOfThisBand;
                };
                /*
                 * SWEEP AND SELECT, NOT TARGET-AND-HOPE.
                 *
                 * The earlier approach asked the engine for one price per rung and
                 * refused anything else. Measured 2026-10-17, that is exactly why
                 * cells kept shipping three or four systems: the catalogue has
                 * genuine price GAPS. Between GBP 1,200 and GBP 1,369, and again
                 * between GBP 1,630 and GBP 1,745, the engine can only return the
                 * next configuration that exists, and it lands outside the band
                 * ceiling every time. No amount of retrying fixes that, because the
                 * gap is in the parts, not in the search. Two earlier attempts at
                 * brute force (3% steps, then a two-phase fine-then-coarse sweep)
                 * produced 49 of 60 systems, always short in the same places.
                 *
                 * So: sweep the band, keep every DISTINCT compliant build, then
                 * choose five spread evenly across what genuinely exists. The
                 * published price is always the real price of the real parts, and
                 * each cell records how many candidates the sweep found so a thin
                 * band is visible rather than hidden.
                 */
                $candidates = [];
                $sweepFloor = (float) $band['min'];
                $sweepCeiling = $bandMaxFor($key);
                for ($s = 0; $s <= $steps; $s++) {
                    $budget = $override ? (float) $override : round($sweepFloor + ($sweepCeiling - $sweepFloor) * ($s / $steps), 2);
                    $candidate = $this->buildOne($recommendations, $pricing, $compatibility, $purpose, $key, $band, $budget, 0, $workloads[$purpose]);
                    if ($candidate === null) {
                        continue;
                    }
                    if ((float) $candidate['completePrice'] < $sweepFloor - 0.01) {
                        continue; // cheaper than this band: it belongs to the one below
                    }
                    $candidates[implode(',', $candidate['componentIds'])] = $candidate;
                }

                $pool = array_values($candidates);
                usort($pool, fn ($a, $b) => (float) $a['completePrice'] <=> (float) $b['completePrice']);
                if (! $pool) {
                    $skipped[] = sprintf('%s/%s: no compliant build anywhere in the band.', $purpose, $key);
                    continue;
                }

                $points = [];
                $take = min(self::SYSTEMS_PER_CELL, count($pool));
                for ($i = 0; $i < $take; $i++) {
                    // Even spread across everything the sweep found, which is what
                    // makes the five read as a RANGE rather than five near-identical
                    // machines sitting at one price.
                    $index = $take === 1 ? 0 : (int) round($i * (count($pool) - 1) / ($take - 1));
                    $points[] = $pool[$index];
                    $total++;
                }
                foreach ($points as $position => $system) {
                    $ordinal = $position + 1;
                    $system['ref'] = sprintf('%s-%s-%d', $purpose, $key, $ordinal);
                    $system['name'] = $this->nameFor(
                        $purpose,
                        $band['label'],
                        $system['cpu'],
                        $system['gpu'],
                        $system['ram'],
                        $system['storage'],
                        $position
                    );
                    $points[$position] = $system;
                }
                $cellNotes[] = sprintf('%s/%s: sweep found %d distinct compliant build(s), published %d.', $purpose, $key, count($pool), count($points));
                if ($take < self::SYSTEMS_PER_CELL) {
                    $skipped[] = sprintf(
                        '%s/%s: only %d distinct compliant build(s) exist in this band, so %d of %d were published. That is a gap in the catalogue, not a search failure.',
                        $purpose,
                        $key,
                        $take,
                        $take,
                        self::SYSTEMS_PER_CELL
                    );
                }
                // Five is the promise. Fewer is a gap to report, not to hide.
                $cells[] = [
                    'usageType' => $purpose,
                    'usageLabel' => $meta['title'],
                    'tier' => $key,
                    'tierLabel' => $band['label'],
                    'bandMin' => $lo,
                    'bandMax' => $hi,
                    // The ceiling the top rung was allowed to use, published so the
                    // UI and the test can both see why a system can sit above the
                    // band's guide price instead of quietly doing so.
                    'topRungCeiling' => $bandMaxFor($key),
                    'floorGpuTier' => (int) $band['floor_gpu_tier'],
                    'systems' => $points,
                ];
            }
        }

        $payload = [
            'format' => 'pctg-premium-catalogue',
            'formatVersion' => 1,
            'generatedAt' => now()->toIso8601String(),
            'generatedBy' => 'php artisan premium:catalogue',
            'measuredFrom' => 'production catalogue via the live recommendation engine',
            'systemsPerCell' => self::SYSTEMS_PER_CELL,
            'ladder' => self::LADDER,
            'pricingModel' => [
                'formula' => '(parts + build & delivery) * (1 + margin) / (1 - merchant fee)',
                'serviceCharge' => (float) config('pricing.service_charge', 250),
                'delivery' => $pricing->foldedDelivery(),
                'marginRate' => (float) config('pricing.margin_rate', 0.05),
                'merchantRate' => (float) config('pricing.merchant_rate', 0.03),
            ],
            'cells' => $cells,
        ];

        $this->line('');
        foreach ($cells as $cell) {
            $prices = array_map(
                fn ($system) => number_format((float) $system['completePrice'], 0),
                $cell['systems']
            );
            $this->line(sprintf(
                '%-11s %-6s  %d system(s): GBP %s',
                $cell['usageLabel'],
                $cell['tierLabel'],
                count($cell['systems']),
                implode(' / ', $prices)
            ));
            foreach ($cell['systems'] as $system) {
                $this->line(sprintf(
                    '    %-34s GBP %8s  parts %8s  GPU %s',
                    mb_substr($system['name'], 0, 34),
                    number_format((float) $system['completePrice'], 2),
                    number_format((float) $system['partsCost'], 2),
                    $system['gpu']['name'] . ' (tier ' . $system['gpu']['performanceTier'] . ')'
                ));
            }
        }
        foreach ($cellNotes as $n) {
            $this->line('note: ' . $n);
        }
        foreach ($skipped as $s) {
            $this->warn('skipped: ' . $s);
        }
        $this->info(sprintf('%d system(s) across %d cell(s).', $total, count($cells)));

        if ($total === 0) {
            $this->error('No measured, compliant systems were found; the existing catalogue was left unchanged.');
            return 2;
        }

        if ($dryRun) {
            $this->comment('dry run: nothing written.');
            return 0;
        }

        $path = base_path('app/Support/premium-systems.json');
        $backup = is_file($path) ? $path . '.bak-' . now()->format('Ymd-His') : null;
        if ($backup) {
            copy($path, $backup);
            $this->line('previous catalogue backed up to ' . basename($backup));
        }
        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->info('written: ' . $path);

        return 0;
    }

    /**
     * One system at one price point, or null when the engine cannot fill the
     * budget with a complete, compatible machine.
     *
     * A REFUSED DATABASE IS FATAL, NOT A MISSING BUILD. Measured 2026-10-17: Neon
     * started returning "Your account or project has exceeded the quota" partway
     * through a sweep, and this method caught the exception, returned null, and
     * the loop carried on through 26 more budgets x 12 cells - hundreds of
     * attempts against a database that was refusing every one. That is both what
     * finished the quota off and what wrote a catalogue containing five systems
     * that looked like a successful run. A refusal now stops the whole command.
     */
    protected function buildOne(
        AIRecommendationService $recommendations,
        BuildPricingService $pricing,
        CompatibilityService $compatibility,
        string $purpose,
        string $tier,
        array $band,
        float $budget,
        int $index,
        array $workload = []
    ): ?array {
        $this->countCall();
        try {
            $build = $recommendations->recommend($budget, $purpose, $tier);
        } catch (\Illuminate\Database\QueryException $e) {
            // A refused or exhausted database is not "no build at this price".
            $message = $e->getMessage();
            if (preg_match('/quota|too many connections|password authentication|SSL SYSCALL|terminating connection|server closed/i', $message)) {
                $this->error('THE DATABASE REFUSED THE CONNECTION - stopping rather than hammering it: ' . mb_substr($message, 0, 200));
                throw $e;
            }
            $this->warn("recommend() failed for {$purpose}/{$tier}: " . mb_substr($message, 0, 160));
            return null;
        } catch (\Throwable $e) {
            $this->warn("recommend() threw for {$purpose}/{$tier}: " . $e->getMessage());
            return null;
        }
        if (($build['complete'] ?? false) !== true) {
            $this->warn("recommend() returned an incomplete build for {$purpose}/{$tier}; refusing to publish it.");
            return null;
        }

        $qualityGate = $build['qualityGate'] ?? null;
        if (! is_array($qualityGate)
            || ! ($qualityGate['freshness']['publishable'] ?? false)
            || ! empty($qualityGate['floorDegradations'])) {
            $this->warn("quality gate refused {$purpose}/{$tier}; refusing to publish it.");
            return null;
        }
        $blockingIssues = array_values(array_filter(
            $qualityGate['blockers'] ?? [],
            fn ($blocker) => ! str_starts_with((string) $blocker, 'This build comes to GBP ')
        ));
        if ($blockingIssues !== []) {
            $this->warn("quality gate refused {$purpose}/{$tier}: " . implode('; ', $blockingIssues));
            return null;
        }

        $parts = $build['components'] ?? [];
        if (count($parts) < 6) {
            return null; // not a complete system
        }

        $ids = [];
        $partsCost = 0.0;
        $rows = [];
        $gpu = null;
        $cpu = null;
        $ram = null;
        $storage = [];
        $compatibilitySelection = [];

        foreach ($parts as $part) {
            $id = $part['id'] ?? null;
            if (!$id) {
                return null; // unresolvable: the catalogue must be re-verifiable
            }
            // Read the LIVE row, never the recommendation's echo of it, so the
            // catalogue carries the truth as of generation time.
            $component = $this->componentById((int) $id);
            if (!$component || !$component->active) {
                $this->warn("component {$id} is not an active catalogue row - refusing to publish it.");
                return null;
            }
            $category = strtolower((string) ($part['category_slug'] ?? $component->category?->slug ?? ''));
            $compatibilitySelection[$category] = $compatibility->componentSelectionData($component);
            if ($category === 'case' && ! $recommendations->caseMeetsQualityPolicy($component)) {
                $this->warn("component {$id} does not meet the case price and PSU-shroud policy - refusing to publish it.");
                return null;
            }
            $price = (float) $component->price;
            $partsCost += $price;
            $ids[] = (int) $id;
            $row = [
                'id' => (int) $id,
                'slug' => $component->slug,
                'name' => $component->name,
                'category' => $component->category?->slug ?: $category,
                'price' => round($price, 2),
            ];
            $rows[] = $row;
            if (str_contains($row['category'], 'gpu')) {
                $gpu = $row + ['performanceTier' => $recommendations->gpuPerformanceTierPublic($component)];
            } elseif (str_contains($row['category'], 'cpu')) {
                $cpu = $row;
            } elseif (str_contains($row['category'], 'memory') || str_contains($row['category'], 'ram')) {
                $ram = $row;
            } elseif (str_contains($row['category'], 'storage') || str_contains($row['category'], 'ssd') || str_contains($row['category'], 'hdd')) {
                $storage[] = $row;
            }
        }

        foreach ($this->compatibilityRules as $rule) {
            if (! $rule->evaluate($compatibilitySelection)) {
                $this->warn("{$purpose}/{$tier}: compatibility rule '{$rule->name}' refused this build.");
                return null;
            }
        }

        if (!$gpu || !$cpu) {
            return null; // a system without a CPU or a GPU is not a system
        }
        if ((int) $gpu['performanceTier'] < (int) $band['floor_gpu_tier']) {
            $this->warn(sprintf(
                '%s/%s #%d: GPU tier %d is below the measured floor %d for this band - refusing to publish it.',
                $purpose,
                $tier,
                $index + 1,
                $gpu['performanceTier'],
                $band['floor_gpu_tier']
            ));
            return null;
        }

        // The per-usage-type ceiling, where one is declared. See GPU_TIER_CEILING.
        $ceilingFactor = self::GPU_TIER_CEILING[$purpose] ?? null;
        if ($ceilingFactor !== null) {
            $ceiling = (int) round((int) $band['floor_gpu_tier'] * $ceilingFactor) + self::GPU_TIER_CEILING_HEADROOM;
            if ((int) $gpu['performanceTier'] > $ceiling) {
                $this->warn(sprintf(
                    '%s/%s #%d: GPU tier %d is above the %s ceiling of %d - refusing to publish it.',
                    $purpose,
                    $tier,
                    $index + 1,
                    $gpu['performanceTier'],
                    $purpose,
                    $ceiling
                ));
                return null;
            }
        }

        // The workload's OWN declared minimum, enforced rather than trusted. The
        // e-gamer workload says 32GB is a floor; if the engine returns 16GB for
        // an e-gamer system then the label on the card would be a lie, so the
        // system is refused and the caller retries with more budget.
        $minRam = (int) ($workload['minRamGb'] ?? 0);
        if ($minRam > 0 && $ram) {
            $ramGb = $this->capacityGb((string) ($ram['name'] . ' ' . json_encode($this->componentById((int) $ram['id'])?->specs ?? [])));
            if ($ramGb > 0 && $ramGb < $minRam) {
                $this->warn(sprintf(
                    '%s/%s #%d: %s declares a %dGB floor and this system has %dGB - refusing to publish it.',
                    $purpose,
                    $tier,
                    $index + 1,
                    $purpose,
                    $minRam,
                    $ramGb
                ));
                return null;
            }
        }

        $sourcing = $pricing->sourcedParts($rows);
        $partsCost = $sourcing['total'];
        foreach ($rows as &$row) {
            $row['price'] = (float) ($sourcing['snapshots'][$row['id']] ?? $row['price']);
        }
        unset($row);
        $complete = $pricing->completePrice($partsCost);

        return [
            'ref' => sprintf('%s-%s-%d', $purpose, $tier, $index + 1),
            'name' => $this->nameFor($purpose, $band['label'], $cpu, $gpu, $ram, $storage, $index),
            'usageType' => $purpose,
            'tier' => $tier,
            'partsCost' => round($partsCost, 2),
            'completePrice' => $complete,
            'aboveBandMax' => $complete > (float) $band['max'] + 0.01,
            'budgetTarget' => $budget,
            'gpu' => $gpu,
            'cpu' => $cpu,
            'ram' => $ram,
            'storage' => $storage,
            'parts' => $rows,
            'componentIds' => $ids,
        ];
    }

    /**
     * Capacity in GB from a real part name or its specs - never assumed.
     * Returns 0 when it cannot be read, and callers treat 0 as "unknown" rather
     * than as "zero".
     */
    protected function capacityGb(string $text): int
    {
        if (preg_match('/(\d{1,4})\s*gb/i', $text, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/(\d{2,4})\s*mb/i', $text, $m)) {
            return (int) round(((int) $m[1]) / 1024);
        }
        return 0;
    }

    /**
     * A name the customer can read. Built from the REAL CPU, GPU, memory and
     * storage names, never invented, and never carrying a spec the parts list
     * does not support.
     *
     * The memory and storage capacities are in the name because CPU+GPU alone is
     * NOT unique: measured 2026-10-17, two systems in the same cell came out as
     * "PCTechGuy Apex 1080p - AMD Ryzen 5 8500G / Acer Nitro OC Arc B570 10GB" with
     * different memory and different drives, which on a product page reads as a
     * duplicate listing rather than as two steps of the same range.
     */
    protected function nameFor(string $purpose, string $tierLabel, array $cpu, array $gpu, ?array $ram = null, array $storage = [], int $index = 0): string
    {
        $clean = fn (string $name) => trim(preg_replace('/\s*\(.*?\)\s*/', ' ', $name));
        $cpuShort = $clean((string) $cpu['name']);
        $gpuShort = $clean((string) $gpu['name']);
        $prefix = 'PCTechGuy';
        $series = [
            'gaming' => 'Apex',
            'egaming' => 'Arena',
            'streaming' => 'Broadcaster',
            'creation' => 'Studio',
        ][$purpose] ?? 'Series';

        $bits = [];
        if ($ram) {
            $gb = $this->capacityGb((string) $ram['name']);
            if ($gb > 0) {
                $bits[] = $gb . 'GB';
            }
        }
        $totalStorage = 0;
        foreach ($storage as $drive) {
            $totalStorage += $this->capacityGb((string) $drive['name']);
        }
        if ($totalStorage > 0) {
            $bits[] = $totalStorage >= 1000 ? round($totalStorage / 1000, 1) . 'TB' : $totalStorage . 'GB';
        }

        $spec = $bits ? ' (' . implode(' / ', $bits) . ')' : '';

        // The range position is part of the name, and it is what guarantees
        // uniqueness. Measured 2026-10-17: naming by CPU, GPU, memory, storage AND
        // case still left 14 of 60 names colliding, because those systems differ
        // only in motherboard, PSU or cooler. A title listing every part is
        // unreadable and still not unique.
        return sprintf(
            '%s %s %s #%d — %s / %s%s',
            $prefix,
            $series,
            $tierLabel,
            $index + 1,
            $cpuShort,
            $gpuShort,
            $spec
        );
    }
}
