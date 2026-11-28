<?php

namespace App\Services;

use App\Models\Component;
use RuntimeException;
use Throwable;

/**
 * Search-driven retailer evidence collector.
 *
 * The legacy exporter starts from the eight components that happen to have a
 * PCPartPicker product URL. This service starts from every active component and
 * searches each requested retailer (or PCPartPicker's category search) for an
 * exact identity match. Nothing here writes to the catalogue: it only turns
 * search-result HTML into normalised offer rows for a read-only CSV export.
 *
 * Identity is fail-closed. MerchantFeedMatcher accepts only GTIN, exact MPN or
 * a unique normalised name, and a scraped row is allowed to claim an MPN/GTIN
 * only when that exact token is present in the row's own markup. Vague name
 * similarity, search-rank position and "first result" are never identity.
 */
class RetailerPriceScrapeService
{
    /** @var array<string, array{label: string, aliases: list<string>, hosts: list<string>}> */
    public const RETAILERS = [
        'pcpp' => [
            'label' => 'PCPartPicker UK',
            'aliases' => ['pcpartpicker', 'pcpp'],
            'hosts' => ['pcpartpicker.com'],
        ],
        'scan' => [
            'label' => 'Scan',
            'aliases' => ['scan', 'scancouk', 'scanco'],
            'hosts' => ['scan.co.uk'],
        ],
        'box' => [
            'label' => 'Box',
            'aliases' => ['box', 'boxcouk'],
            'hosts' => ['box.co.uk'],
        ],
        'moreco' => [
            'label' => 'moreco',
            'aliases' => ['moreco', 'morethanpc', 'morecocouk'],
            'hosts' => ['moreco.co.uk', 'morethanpc.co.uk', 'morethanpc.com'],
        ],
        'amazon' => [
            'label' => 'Amazon.co.uk',
            'aliases' => ['amazon', 'amazonuk', 'amazoncouk'],
            'hosts' => ['amazon.co.uk'],
        ],
        'ccl' => [
            'label' => 'CCL',
            'aliases' => ['ccl', 'cclonline', 'cclonlinecom'],
            'hosts' => ['cclonline.com'],
        ],
        'awd_it' => [
            'label' => 'AWD-IT',
            'aliases' => ['awdit', 'awd-it', 'awditcouk'],
            'hosts' => ['awd-it.co.uk'],
        ],
        'overclockers' => [
            'label' => 'Overclockers UK',
            'aliases' => ['overclockers', 'overclockerscouk', 'ocuk'],
            'hosts' => ['overclockers.co.uk'],
        ],
    ];

    /** @var list<string> */
    public const DEFAULT_RETAILERS = [
        'pcpp', 'scan', 'box', 'moreco', 'amazon', 'ccl', 'awd_it', 'overclockers',
    ];

    /** @var array<string, string> */
    private const PCPP_CATEGORIES = [
        'cpu' => 'cpu',
        'gpu' => 'video-card',
        'ram' => 'memory',
        'cooler' => 'cpu-cooler',
        'storage' => 'internal-hard-drive',
        'psu' => 'power-supply',
        'case' => 'case',
        'motherboard' => 'motherboard',
    ];

    private MerchantFeedMatcher $matcher;

    /** @var array<string, true> */
    private array $ambiguousNames = [];

    public function __construct(private readonly PcppPriceService $pcpp, ?MerchantFeedMatcher $matcher = null)
    {
        $this->matcher = $matcher ?? new MerchantFeedMatcher();
    }

    /**
     * Catalogue names that occur on more than one active component. Those
     * names are never identity evidence, even when a retailer result is unique.
     *
     * @param  list<string>  $names
     */
    public function setAmbiguousNames(array $names): void
    {
        $this->ambiguousNames = [];
        foreach ($names as $name) {
            $this->ambiguousNames[$this->normaliseName($name)] = true;
        }
    }

    /**
     * @param  list<string>  $requested
     * @return list<string>
     */
    public function retailerKeys(array $requested): array
    {
        if ($requested === []) {
            return self::DEFAULT_RETAILERS;
        }

        $keys = [];
        foreach ($requested as $raw) {
            $key = strtolower(trim($raw));
            if (! isset(self::RETAILERS[$key]) || in_array($key, $keys, true)) {
                throw new RuntimeException('Unknown retailer: '.$raw);
            }
            $keys[] = $key;
        }

        return $keys;
    }

    public function label(string $retailer): string
    {
        return self::RETAILERS[$retailer]['label'] ?? $retailer;
    }

    /**
     * @return list<string>
     */
    public function hosts(string $retailer): array
    {
        return self::RETAILERS[$retailer]['hosts'] ?? [];
    }

    /**
     * The exact identity token to search for. MPNs are preferred because every
     * active production component has one; short part numbers are too ambiguous
     * and fall back to the catalogue name.
     */
    public function searchTerm(Component $component): string
    {
        $mpn = trim((string) ($component->mpn ?? ''));
        if ($mpn !== '' && mb_strlen(preg_replace('/[^A-Za-z0-9]/', '', $mpn) ?? '') >= 5) {
            return $mpn;
        }

        $sku = trim((string) ($component->sku ?? ''));
        if ($sku !== '' && $this->isGtin($sku)) {
            return $sku;
        }

        return trim((string) $component->name);
    }

    public function buildSearchUrl(string $retailer, Component $component): ?string
    {
        $term = rawurlencode($this->searchTerm($component));
        if ($term === '') {
            return null;
        }

        return match ($retailer) {
            'pcpp' => $this->pcppSearchUrl($component, $term),
            'scan' => 'https://www.scan.co.uk/search?q='.$term,
            'amazon' => 'https://www.amazon.co.uk/s?k='.$term,
            'ccl' => 'https://www.cclonline.com/search?query='.$term,
            'awd_it' => 'https://www.awd-it.co.uk/catalogsearch/result/?q='.$term,
            'overclockers' => 'https://www.overclockers.co.uk/search?q='.$term.'&lang=en_GB',
            // Box and moreco do not expose a usable HTML search endpoint through
            // the Byparr lane. Their prices arrive via PCPartPicker's offer table.
            default => null,
        };
    }

    private function pcppSearchUrl(Component $component, string $term): ?string
    {
        $category = $component->relationLoaded('category') ? $component->getRelation('category') : $component->category;
        $slug = $category !== null ? strtolower((string) $category->slug) : '';
        $path = self::PCPP_CATEGORIES[$slug] ?? null;
        if ($path === null) {
            return null;
        }

        return 'https://uk.pcpartpicker.com/products/'.$path.'/?search='.$term;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseSearchResults(string $retailer, string $html): array
    {
        return match ($retailer) {
            'pcpp' => $this->parsePcppSearch($html),
            'scan' => $this->parseScan($html),
            'ccl' => $this->parseCcl($html),
            'awd_it' => $this->parseAwdIt($html),
            'amazon' => $this->parseAmazon($html),
            'overclockers' => $this->parseOverclockers($html),
            default => [],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parsePcppProductOffers(string $html): array
    {
        return $this->pcpp->extractRows($html);
    }

    /**
     * Map a PCPartPicker offer to one of the requested feed keys.
     *
     * @param  array<string, mixed>  $offer
     * @param  list<string>  $requested
     */
    public function retailerForOffer(array $offer, array $requested): ?string
    {
        $merchant = (string) ($offer['merchant'] ?? '');
        $key = PcppPriceService::normaliseMerchant($merchant);
        if ($key === '' || str_contains($key, 'marketplace')) {
            return null;
        }

        foreach (self::RETAILERS as $retailer => $definition) {
            if (! in_array($retailer, $requested, true) || $retailer === 'pcpp') {
                continue;
            }
            if (in_array($key, $definition['aliases'], true)) {
                return $retailer;
            }
        }

        return null;
    }

    /**
     * Fail-closed identity decision for one catalogue component.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{index: int, row: array<string, mixed>, key: string, confidence: string}|null
     */
    public function matchRows(Component $component, array $rows): ?array
    {
        $rows = array_values(array_filter($rows, fn (array $row) => ! $this->isRejectedRow($row)));
        if ($rows === []) {
            return null;
        }

        $prepared = [];
        foreach ($rows as $row) {
            $prepared[] = $this->addIdentityEvidence($component, $row);
        }

        // Retailers almost always append descriptors ("... AM5, 8 Core,
        // Retail") to the catalogue name. Treat the catalogue name as an exact
        // token-prefix of a result only when exactly one row qualifies; that
        // keeps the unique-name tier strict while allowing real product titles.
        $name = $this->normaliseName((string) $component->name);
        $nameIsAmbiguous = $name !== '' && isset($this->ambiguousNames[$name]);
        if ($name !== '' && ! $nameIsAmbiguous) {
            $nameCandidates = [];
            foreach ($prepared as $index => $row) {
                $rowName = $this->normaliseName((string) ($row['name'] ?? ''));
                if ($rowName === $name || str_starts_with($rowName, $name.' ')) {
                    $nameCandidates[] = $index;
                }
            }
            if (count($nameCandidates) === 1) {
                $prepared[$nameCandidates[0]]['name'] = (string) $component->name;
            }
        }

        $specs = $component->specs;
        $specs = is_array($specs) ? $specs : [];
        if ((string) ($component->mpn ?? '') !== '') {
            $specs['mpn'] = (string) $component->mpn;
        }

        $result = $this->matcher->match($prepared, [[
            'id' => (int) $component->id,
            'name' => $nameIsAmbiguous ? '' : (string) $component->name,
            'sku' => $component->sku !== null ? (string) $component->sku : null,
            'specs' => $specs,
        ]]);

        $match = $result['matches'][(int) $component->id] ?? null;
        if ($match === null) {
            return null;
        }

        // Keep the original row (and every parser field) but preserve the
        // confidence and key chosen by the matcher.
        $match['row'] = $rows[$match['index']] ?? $match['row'];

        return $match;
    }

    /**
     * Add an MPN/GTIN to a scraped row only when the exact token is visible in
     * that row's own markup. This is what keeps a search query from becoming
     * self-fulfilling identity evidence.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function addIdentityEvidence(Component $component, array $row): array
    {
        $raw = (string) ($row['raw'] ?? '');
        $mpn = trim((string) ($component->mpn ?? ''));
        if ($mpn !== '' && $this->containsToken($raw, $mpn)) {
            $row['mpn'] = $mpn;
        }

        foreach ($this->componentGtins($component) as $gtin) {
            if (str_contains($raw, $gtin)) {
                $row['gtin'] = $gtin;
            }
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isRejectedRow(array $row): bool
    {
        $text = strtolower((string) ($row['name'] ?? '').' '.(string) ($row['raw'] ?? ''));
        foreach ([
            'b grade', 'b-grade', 'refurbished', 'open box', 'renewed',
            'bundle', 'combo pack', 'spare part', 'replacement part',
            'cable only', 'fan only',
        ] as $phrase) {
            if (str_contains($text, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>
     */
    public function feedRow(
        Component $component,
        string $retailer,
        array $offer,
        string $stockStatus,
        string $asOf,
        ?string $pcppProductUrl = null
    ): array {
        $price = $offer['price'] ?? $offer['price_gbp'] ?? null;
        $url = $offer['url'] ?? $offer['merchant_url'] ?? $offer['product_url'] ?? '';

        return [
            'source' => $retailer,
            'component_id' => (int) $component->id,
            'sku' => (string) ($component->sku ?? ''),
            'mpn' => (string) ($component->mpn ?? ''),
            'product_name' => (string) $component->name,
            'price_gbp' => number_format((float) $price, 2, '.', ''),
            'currency' => 'GBP',
            'vat_inclusive' => 'true',
            'delivery_included' => 'true',
            'in_stock' => $stockStatus === 'confirmed_in_stock' ? 'true' : 'false',
            'stock_status' => $stockStatus,
            'merchant' => $this->label($retailer),
            'product_url' => (string) $url,
            'pcpp_product_url' => (string) ($pcppProductUrl ?? ''),
            'as_of' => $asOf,
        ];
    }

    public function isBlocked(string $html): bool
    {
        $title = $this->firstMatch($html, '/<title[^>]*>(.*?)<\/title>/is', 1);
        $head = $this->plainText(substr($html, 0, 20000));
        $text = strtolower($title.' '.$head);

        foreach ([
            'cf-challenge', 'just a moment', 'captcha', 'access denied',
            'robot check', 'unusual traffic', 'are you a human',
            'verify you are human', 'request unsuccessful', 'incapsula',
            'enable javascript and cookies',
        ] as $phrase) {
            if (str_contains($text, $phrase)) {
                return true;
            }
        }

        return false;
    }

    public function isNotFound(string $html): bool
    {
        $title = strtolower($this->firstMatch($html, '/<title[^>]*>(.*?)<\/title>/is', 1));

        return str_contains($title, '404') || trim($title) === 'not found' || str_ends_with($title, '- not found');
    }

    public function classifyFetchFailure(Throwable $e): string
    {
        $message = strtolower($e->getMessage());
        if ($this->containsAny($message, [
            'status 403', 'status 503', 'status 429', 'captcha', 'challenge',
            'access denied', 'robot check', 'unusual traffic', 'anti-bot',
        ])) {
            return 'blocked_or_challenge';
        }
        if (str_contains($message, 'status 404') || str_contains($message, '404 not found')) {
            return 'not_found';
        }

        return 'fetch_error';
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    public function hostMatches(?string $url, string $retailer): bool
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach ($this->hosts($retailer) as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    public function confirmStock(string $url, string $retailer): bool
    {
        $check = $this->pcpp->confirmAtMerchant($url, $this->label($retailer));

        return ! empty($check['confirmed']);
    }

    //
    // Retailer parsers. Each returns the same normalised shape:
    // name, url, price, sku, in_stock, raw.
    //

    /**
     * @return list<array<string, mixed>>
     */
    private function parsePcppSearch(string $html): array
    {
        $rows = [];
        foreach ($this->chunks($html, '/<tr[^>]*class="[^"]*tr__product[^"]*"[^>]*>/i') as $chunk) {
            $href = $this->firstMatch($chunk, '/<a[^>]+href="(\/product\/[^"]+)"/i', 1);
            $name = $this->firstMatch($chunk, '/<img[^>]+alt="([^"]+)"/i', 1);
            if ($href === '' || $name === '') {
                continue;
            }
            $priceText = $this->firstMatch($chunk, '/<td[^>]+class="[^"]*td__price[^"]*"[^>]*>(.*?)<\/td>/is', 1);
            $rows[] = [
                'name' => html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'url' => $this->absolute($href, 'https://uk.pcpartpicker.com'),
                'price' => $this->price($priceText),
                'sku' => $this->firstMatch($chunk, '/product-id-(\d+)/i', 1),
                'in_stock' => true,
                'raw' => $this->plainText($chunk).' '.$href,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseScan(string $html): array
    {
        $rows = [];
        $pattern = '/<li[^>]*class="[^"]*product[^"]*"[^>]*data-wpid="\d+"[^>]*>/i';
        foreach ($this->chunks($html, $pattern) as $chunk) {
            $href = $this->firstMatch($chunk, '/<a[^>]+href="(\/products\/[^"]+)"/i', 1);
            $name = $this->attr($chunk, 'data-description');
            if ($href === '' || $name === '') {
                continue;
            }
            $rows[] = [
                'name' => $name,
                'url' => $this->absolute($href, 'https://www.scan.co.uk'),
                'price' => (float) $this->attr($chunk, 'data-price'),
                'sku' => $this->firstMatch($chunk, '/class="linkNo">\s*([^<]+)/i', 1),
                'in_stock' => $this->attr($chunk, 'data-instock') !== '0',
                'raw' => $this->plainText($chunk).' '.$href,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseCcl(string $html): array
    {
        $rows = [];
        foreach ($this->chunks($html, '/<div[^>]*class="[^"]*product-preview-card[^"]*"[^>]*>/i') as $chunk) {
            if (preg_match('/<a[^>]+class="[^"]*text-white h5[^"]*"[^>]+href="([^"]+)"[^>]*>(.*?)<\/a>/is', $chunk, $m) !== 1) {
                continue;
            }
            $href = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $name = $this->plainText($m[2]);
            if ($href === '' || $name === '') {
                continue;
            }
            $price = $this->price($chunk);
            if (preg_match('/£\s*([0-9][0-9,]*)\.\s*<span[^>]*>(\d{2})<\/span>/', $chunk, $pm) === 1) {
                $price = (float) str_replace(',', '', $pm[1].'.'.$pm[2]);
            }
            $rows[] = [
                'name' => $name,
                'url' => $this->absolute($href, 'https://www.cclonline.com'),
                'price' => $price,
                'sku' => $this->attr($chunk, 'data-sku'),
                'in_stock' => str_contains($chunk, 'addItemToBasket'),
                'raw' => $this->plainText($chunk).' '.$href,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseAwdIt(string $html): array
    {
        $rows = [];
        foreach ($this->chunks($html, '/<li[^>]*class="[^"]*product-item[^"]*"[^>]*>/i') as $chunk) {
            if (preg_match('/<a[^>]+class="[^"]*product-item-link[^"]*"[^>]+href="([^"]+)"[^>]*>(.*?)<\/a>/is', $chunk, $m) !== 1) {
                continue;
            }
            $href = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $name = $this->plainText($m[2]);
            if ($href === '' || $name === '') {
                continue;
            }
            $script = $this->firstMatch($chunk, '/window\[\'YIREO_GOOGLETAGMANAGER2_PRODUCT_DATA_ID_\d+\'\]\s*=\s*(\{.*?\});/is', 1);
            $sku = '';
            if ($script !== '') {
                $decoded = json_decode(html_entity_decode($script, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
                $sku = is_array($decoded) ? (string) ($decoded['item_sku'] ?? $decoded['magento_sku'] ?? '') : '';
            }
            $rows[] = [
                'name' => $name,
                'url' => $this->absolute($href, 'https://www.awd-it.co.uk'),
                'price' => (float) $this->attr($chunk, 'data-price-amount'),
                'sku' => $sku,
                'in_stock' => str_contains($chunk, 'stock-status available') || str_contains($chunk, 'title="In stock"'),
                'raw' => $this->plainText($chunk).' '.$href.' '.html_entity_decode($script, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseAmazon(string $html): array
    {
        $rows = [];
        foreach ($this->chunks($html, '/<div[^>]*data-component-type="s-search-result"[^>]*>/i') as $chunk) {
            $asin = $this->attr($chunk, 'data-asin');
            $name = $this->plainText($this->firstMatch($chunk, '/<h2[^>]*>(.*?)<\/h2>/is', 1));
            if ($name === '') {
                $name = $this->attr($chunk, 'aria-label');
            }
            $href = $this->firstMatch($chunk, '/href="(\/[^"]+\/dp\/[^"?]+)/i', 1);
            if ($name === '' || $href === '') {
                continue;
            }
            $priceText = $this->firstMatch($chunk, '/class="a-offscreen">\s*(£[^<]+)/i', 1);
            $rows[] = [
                'name' => $name,
                'url' => $this->absolute(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'https://www.amazon.co.uk'),
                'price' => $this->price($priceText),
                'sku' => $asin,
                'in_stock' => str_contains($chunk, 'data-cy="add-to-cart"') || str_contains($chunk, 'Add to Basket'),
                'raw' => $this->plainText($chunk).' '.$href.' '.$asin,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseOverclockers(string $html): array
    {
        $rows = [];
        foreach ($this->chunks($html, '/<div[^>]*class="[^"]*\bproduct-tile(?=["\s])[^"]*"[^>]*>/i') as $chunk) {
            $json = html_entity_decode($this->attr($chunk, 'data-tracking-product-tile'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $data = json_decode($json, true);
            if (! is_array($data)) {
                continue;
            }
            $linkTag = $this->firstMatch($chunk, '/<a[^>]+data-qa="product-tile-name-link"[^>]*>/i');
            $href = $linkTag !== '' ? $this->attr($linkTag, 'href') : '';
            if ($href === '') {
                $href = $this->firstMatch($chunk, '/<a[^>]+href="(\/[^"]+\.html)"/i', 1);
            }
            $name = (string) ($data['item_name'] ?? $this->attr($chunk, 'aria-label'));
            if ($name === '' || $href === '') {
                continue;
            }
            $rows[] = [
                'name' => $name,
                'url' => $this->absolute($href, 'https://www.overclockers.co.uk'),
                'price' => (float) ($data['price'] ?? 0),
                'sku' => (string) ($data['item_id'] ?? ''),
                'in_stock' => ($data['stock_status'] ?? '') === 'in_stock',
                'raw' => $this->plainText($chunk).' '.$href.' '.$json,
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function chunks(string $html, string $pattern): array
    {
        if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $starts = array_map(static fn (array $match): int => $match[1], $matches[0]);
        $chunks = [];
        foreach ($starts as $i => $start) {
            $end = $starts[$i + 1] ?? strlen($html);
            $chunks[] = substr($html, $start, max(0, $end - $start));
        }

        return $chunks;
    }

    private function attr(string $html, string $name): string
    {
        $value = $this->firstMatch($html, '/\b'.preg_quote($name, '/').'="([^"]*)"/i', 1);

        return trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function firstMatch(string $html, string $pattern, int $group = 1): string
    {
        if (preg_match($pattern, $html, $matches) !== 1 || ! isset($matches[$group])) {
            return '';
        }

        return trim($matches[$group]);
    }

    private function plainText(string $html): string
    {
        $html = preg_replace('/<(script|style)\b.*?<\/\1>/is', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return (string) preg_replace('/\s+/', ' ', $text) ?? $text;
    }

    private function price(string $text): float
    {
        if (preg_match('/£\s*([0-9][0-9,]*(?:\.\d{1,2})?)/', $text, $matches) !== 1) {
            return 0.0;
        }

        return (float) str_replace(',', '', $matches[1]);
    }

    private function absolute(string $href, string $base): string
    {
        $href = trim($href);
        if ($href === '') {
            return '';
        }
        if (str_starts_with($href, '//')) {
            return 'https:'.$href;
        }
        if (str_starts_with($href, 'http://') || str_starts_with($href, 'https://')) {
            return $href;
        }

        return rtrim($base, '/').'/'.ltrim($href, '/');
    }

    private function containsToken(string $raw, string $token): bool
    {
        $normalise = static fn (string $value): string => strtoupper((string) preg_replace('/[^A-Z0-9]/', '', $value));

        $token = $normalise($token);
        if ($token === '' || mb_strlen($token) < 5) {
            return false;
        }

        return str_contains($normalise($raw), $token);
    }

    public function normaliseName(string $value): string
    {
        $name = strtolower(trim($value));
        $name = (string) preg_replace('/[^a-z0-9]+/', ' ', $name);

        return trim((string) preg_replace('/\s+/', ' ', $name));
    }

    /**
     * @return list<string>
     */
    private function componentGtins(Component $component): array
    {
        $out = [];
        $specs = $component->specs;
        $specs = is_array($specs) ? $specs : [];
        foreach (['gtin', 'product_gtin', 'ean', 'upc', 'isbn'] as $key) {
            $value = isset($specs[$key]) && is_scalar($specs[$key]) ? (string) $specs[$key] : '';
            $digits = (string) preg_replace('/\D/', '', $value);
            if ($this->isGtin($digits) && ! in_array($digits, $out, true)) {
                $out[] = $digits;
            }
        }

        $skuDigits = (string) preg_replace('/\D/', '', (string) ($component->sku ?? ''));
        if ($this->isGtin($skuDigits) && ! in_array($skuDigits, $out, true)) {
            $out[] = $skuDigits;
        }

        return $out;
    }

    private function isGtin(string $value): bool
    {
        return in_array(strlen($value), [8, 12, 13, 14], true);
    }
}
