<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Resolves an unknown barcode to a product name + specifications using public
 * product databases. Prices are intentionally NOT returned — the store sets its own.
 *
 * Sources (queried in parallel, first match by priority wins):
 *   1. eg-drugs            — Egyptian medicines (Arabic name, active ingredient, company, pack)
 *                            https://github.com/mahmoudfalous/eg-drugs  (CC BY 4.0)
 *   2. Open Food Facts     — food & drinks       https://openfoodfacts.github.io/documentation/
 *   3. Open Beauty Facts   — cosmetics / personal care
 *   4. Open Products Facts — household & other goods
 *   5. Open Pet Food Facts — pet food
 *   6. UPCitemdb           — general retail (100 req/day on the free trial endpoint)
 *
 * Stage 2 (only if all of the above miss, and only for providers with a key in .env):
 *   Go-UPC, Barcode Lookup, UPCDatabase.org, EAN-Search.org
 *
 * Results are cached per barcode to respect the providers' rate limits
 * (Open Food Facts: 15 product reads/min/IP; eg-drugs: 60/min/IP).
 */
class BarcodeLookupService
{
    private const FOUND_TTL = 60 * 60 * 24 * 7;   // 7 days
    private const MISS_TTL = 60 * 60 * 6;         // 6 hours

    /** Set when any source failed (timeout, 429, 5xx) during the current lookup. */
    private bool $incomplete = false;

    private const OPEN_FACTS = [
        'openfoodfacts' => 'https://world.openfoodfacts.org',
        'openbeautyfacts' => 'https://world.openbeautyfacts.org',
        'openproductsfacts' => 'https://world.openproductsfacts.org',
        'openpetfoodfacts' => 'https://world.openpetfoodfacts.org',
    ];

    private const OPEN_FACTS_FIELDS = 'product_name,product_name_ar,product_name_en,generic_name,generic_name_ar,'
        . 'brands,quantity,categories,packaging,ingredients_text,ingredients_text_ar,image_front_url,countries';

    /**
     * @return array{source:string, source_url:?string, name:string, name_ar:?string, name_en:?string,
     *               brand:?string, category:?string, image_url:?string,
     *               specs: list<array{key:string, value:string}>}|null
     */
    public function lookup(string $barcode): ?array
    {
        $barcode = trim($barcode);
        if (! preg_match('/^[0-9]{6,14}$/', $barcode)) {
            return null;
        }

        // Key includes the set of enabled keyed providers, so adding an API key
        // re-checks barcodes that were previously cached as "not found".
        $key = 'barcode_lookup:v3:' . substr(md5(implode(',', array_keys($this->keyedProviders()))), 0, 6) . ":{$barcode}";
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $this->incomplete = false;
        $result = $this->fetch($barcode);
        if ($result) {
            Cache::put($key, $result, self::FOUND_TTL);
        } elseif (! $this->incomplete) {
            // Only remember a miss when every source actually answered — a timeout or
            // rate-limit must not hide a product for hours.
            Cache::put($key, false, self::MISS_TTL);
        }

        return $result;
    }

    private function fetch(string $barcode): ?array
    {
        $ua = config('services.barcode_lookup.user_agent', 'POSEnterprise/1.0');
        $timeout = (int) config('services.barcode_lookup.timeout', 4);

        try {
            $responses = Http::pool(function (Pool $pool) use ($barcode, $ua, $timeout) {
                $reqs = [
                    $pool->as('egdrugs')->withUserAgent($ua)->timeout($timeout)->acceptJson()
                        ->get(rtrim(config('services.barcode_lookup.eg_drugs_url'), '/') . "/v1/barcode/{$barcode}"),
                    $pool->as('upcitemdb')->withUserAgent($ua)->timeout($timeout)->acceptJson()
                        ->get('https://api.upcitemdb.com/prod/trial/lookup', ['upc' => $barcode]),
                ];
                foreach (self::OPEN_FACTS as $name => $base) {
                    $reqs[] = $pool->as($name)->withUserAgent($ua)->timeout($timeout)->acceptJson()
                        ->get("{$base}/api/v2/product/{$barcode}.json", ['fields' => self::OPEN_FACTS_FIELDS]);
                }

                return $reqs;
            });
        } catch (Throwable) {
            $this->incomplete = true;

            return null;
        }

        $this->markIncomplete($responses);
        $ok = fn (string $k) => ($responses[$k] ?? null) instanceof Response && $responses[$k]->ok();

        if ($ok('egdrugs') && ($r = $this->fromEgDrugs($responses['egdrugs']->json() ?? []))) {
            return $r;
        }
        foreach (self::OPEN_FACTS as $name => $base) {
            if ($ok($name) && ($r = $this->fromOpenFacts($responses[$name]->json() ?? [], $name, $base, $barcode))) {
                return $r;
            }
        }
        if ($ok('upcitemdb') && ($r = $this->fromUpcItemDb($responses['upcitemdb']->json('items.0') ?? []))) {
            return $r;
        }

        // Stage 2 — keyed (larger, mostly paid) databases, only when the free ones miss,
        // so their quotas are spent on barcodes nobody else knows.
        return $this->fetchKeyed($barcode, $ua, $timeout);
    }

    /** Keyed providers that have an API key configured, in priority order. */
    private function keyedProviders(): array
    {
        $cfg = config('services.barcode_lookup', []);

        return array_filter([
            'goupc' => $cfg['go_upc_key'] ?? null,
            'barcodelookup' => $cfg['barcode_lookup_key'] ?? null,
            'upcdatabase' => $cfg['upcdatabase_key'] ?? null,
            'eansearch' => $cfg['ean_search_token'] ?? null,
        ]);
    }

    private function fetchKeyed(string $barcode, string $ua, int $timeout): ?array
    {
        $keys = $this->keyedProviders();
        if (! $keys) {
            return null;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($keys, $barcode, $ua, $timeout) {
                $req = fn (string $as) => $pool->as($as)->withUserAgent($ua)->timeout($timeout)->acceptJson();
                $reqs = [];
                if (isset($keys['goupc'])) {
                    $reqs[] = $req('goupc')->withToken($keys['goupc'])
                        ->get("https://go-upc.com/api/v1/code/{$barcode}");
                }
                if (isset($keys['barcodelookup'])) {
                    $reqs[] = $req('barcodelookup')
                        ->get('https://api.barcodelookup.com/v3/products', ['barcode' => $barcode, 'formatted' => 'y', 'key' => $keys['barcodelookup']]);
                }
                if (isset($keys['upcdatabase'])) {
                    $reqs[] = $req('upcdatabase')->withToken($keys['upcdatabase'])
                        ->get("https://api.upcdatabase.org/product/{$barcode}");
                }
                if (isset($keys['eansearch'])) {
                    $reqs[] = $req('eansearch')->get('https://api.ean-search.org/api', [
                        'token' => $keys['eansearch'], 'op' => 'barcode-lookup', 'format' => 'json',
                        strlen($barcode) === 12 ? 'upc' : 'ean' => $barcode,
                    ]);
                }

                return $reqs;
            });
        } catch (Throwable) {
            $this->incomplete = true;

            return null;
        }

        $this->markIncomplete($responses);
        $json = fn (string $k) => (($responses[$k] ?? null) instanceof Response && $responses[$k]->ok())
            ? ($responses[$k]->json() ?? []) : null;

        foreach (array_keys($keys) as $k) {
            $data = $json($k);
            if (! is_array($data)) {
                continue;
            }
            $r = match ($k) {
                'goupc' => $this->fromGoUpc($data['product'] ?? []),
                'barcodelookup' => $this->fromBarcodeLookup($data['products'][0] ?? []),
                'upcdatabase' => $this->fromUpcDatabase($data),
                'eansearch' => $this->fromEanSearch($data[0] ?? []),
            };
            if ($r) {
                return $r;
            }
        }

        return null;
    }

    /** A source "answered" if it returned 2xx or 404 (definitive not-found). Anything else = retry later. */
    private function markIncomplete(array $responses): void
    {
        foreach ($responses as $r) {
            if (! $r instanceof Response || ! ($r->successful() || $r->status() === 404)) {
                $this->incomplete = true;
            }
        }
    }

    private function fromGoUpc(array $p): ?array
    {
        if (! ($name = $this->clean($p['name'] ?? null))) {
            return null;
        }
        $specs = $this->specs(['brand' => $p['brand'] ?? null, 'category' => $p['category'] ?? null]);
        // Go-UPC specs are free-form [label, value] pairs (e.g. ["Height", "4.88 In"])
        foreach (($p['specs'] ?? []) as $spec) {
            if (is_array($spec) && count($spec) >= 2 && ($v = $this->clean($spec[1])) && ($label = $this->clean($spec[0]))) {
                $specs[] = ['key' => 'attr_' . strtolower(preg_replace('/\W+/', '_', $label)), 'label' => $label, 'value' => $v];
            }
        }
        $specs = array_merge($specs, $this->specs([
            'ingredients' => $p['ingredients']['text'] ?? null,
            'description' => isset($p['description']) ? mb_substr((string) $p['description'], 0, 500) : null,
        ]));

        return $this->result('goupc', $name, $p['brand'] ?? null, $p['category'] ?? null, $p['imageUrl'] ?? null, $specs);
    }

    private function fromBarcodeLookup(array $p): ?array
    {
        if (! ($name = $this->clean($p['title'] ?? null))) {
            return null;
        }

        return $this->result('barcodelookup', $name, $p['brand'] ?? null,
            $this->firstCategory(str_replace(' > ', ',', (string) ($p['category'] ?? ''))), $p['images'][0] ?? null,
            $this->specs([
                'brand' => $p['brand'] ?? null,
                'manufacturer' => $p['manufacturer'] ?? null,
                'model' => $p['model'] ?? null,
                'size' => $p['size'] ?? null,
                'weight' => $p['weight'] ?? null,
                'color' => $p['color'] ?? null,
                'material' => $p['material'] ?? null,
                'multipack' => $p['multipack'] ?? null,
                'category' => $p['category'] ?? null,
                'ingredients' => $p['ingredients'] ?? null,
                'description' => isset($p['description']) ? mb_substr((string) $p['description'], 0, 500) : null,
            ]));
    }

    private function fromUpcDatabase(array $d): ?array
    {
        if (! filter_var($d['success'] ?? false, FILTER_VALIDATE_BOOLEAN) || ! ($name = $this->clean($d['title'] ?? null))) {
            return null;
        }
        $m = is_array($d['metadata'] ?? null) ? $d['metadata'] : [];

        return $this->result('upcdatabase', $name, $d['brand'] ?? null, $d['category'] ?? null, $d['images'][0] ?? null,
            $this->specs([
                'brand' => $d['brand'] ?? null,
                'manufacturer' => $d['manufacturer'] ?? null,
                'size' => $m['size'] ?? null,
                'weight' => $m['weight'] ?? null,
                'pack_units' => $m['quantity'] ?? null,
                'color' => $m['color'] ?? null,
                'category' => $d['category'] ?? null,
                'description' => isset($d['description']) ? mb_substr((string) $d['description'], 0, 500) : null,
            ]));
    }

    private function fromEanSearch(array $d): ?array
    {
        $name = $this->clean($d['name'] ?? null);
        if (! $name || isset($d['error']) || stripos($name, 'not found') !== false) {
            return null;
        }

        return $this->result('eansearch', $name, null, $d['categoryName'] ?? null, null, $this->specs([
            'category' => $d['categoryName'] ?? null,
            'origin' => $d['issuingCountry'] ?? null,
        ]));
    }

    private function result(string $source, string $name, mixed $brand, mixed $category, mixed $image, array $specs): array
    {
        return [
            'source' => $source,
            'source_url' => null,
            'name' => $name,
            'name_ar' => preg_match('/\p{Arabic}/u', $name) ? $name : null,
            'name_en' => preg_match('/\p{Arabic}/u', $name) ? null : $name,
            'brand' => $this->clean($brand),
            'category' => $category ? mb_substr((string) $this->clean($category), 0, 100) : null,
            'image_url' => $this->clean($image),
            'specs' => $specs,
        ];
    }

    private function fromEgDrugs(array $d): ?array
    {
        $nameEn = $this->clean($d['name'] ?? null);
        $nameAr = $this->clean($d['arabic'] ?? null);
        if (! $nameEn && ! $nameAr) {
            return null;
        }

        return [
            'source' => 'eg-drugs',
            'source_url' => 'https://github.com/mahmoudfalous/eg-drugs',
            'name' => $nameAr ?: $nameEn,
            'name_ar' => $nameAr,
            'name_en' => $nameEn,
            'brand' => $this->clean($d['company'] ?? null),
            'category' => 'Pharmacy',
            'image_url' => null,
            'specs' => $this->specs([
                'name_en' => $nameEn,
                'active_ingredient' => isset($d['active']) ? str_replace('+', ' + ', (string) $d['active']) : null,
                'manufacturer' => $d['company'] ?? null,
                'pack_units' => isset($d['units']) && (string) $d['units'] !== '0' ? $d['units'] : null,
                'category' => $d['description'] ?? null,
                'uses' => $d['uses'] ?? null,
            ]),
        ];
    }

    private function fromOpenFacts(array $json, string $source, string $base, string $barcode): ?array
    {
        if ((int) ($json['status'] ?? 0) !== 1 || empty($json['product'])) {
            return null;
        }
        $p = $json['product'];
        $nameAr = $this->clean($p['product_name_ar'] ?? null);
        $nameEn = $this->clean($p['product_name_en'] ?? null);
        $name = $nameAr ?: $this->clean($p['product_name'] ?? null) ?: $nameEn;
        if (! $name) {
            return null;
        }

        return [
            'source' => $source,
            'source_url' => "{$base}/product/{$barcode}",
            'name' => $name,
            'name_ar' => $nameAr,
            'name_en' => $nameEn,
            'brand' => $this->stripLang($p['brands'] ?? null),
            'category' => $this->firstCategory($p['categories'] ?? null),
            'image_url' => $this->clean($p['image_front_url'] ?? null),
            'specs' => $this->specs([
                'name_en' => $nameEn && $nameEn !== $name ? $nameEn : null,
                'brand' => $this->stripLang($p['brands'] ?? null),
                'size' => $p['quantity'] ?? null,
                'type' => $p['generic_name_ar'] ?? $p['generic_name'] ?? null,
                'category' => $p['categories'] ?? null,
                'ingredients' => $p['ingredients_text_ar'] ?? $p['ingredients_text'] ?? null,
                'packaging' => $p['packaging'] ?? null,
                'origin' => $p['countries'] ?? null,
            ]),
        ];
    }

    private function fromUpcItemDb(array $i): ?array
    {
        $name = $this->clean($i['title'] ?? null);
        if (! $name) {
            return null;
        }

        return [
            'source' => 'upcitemdb',
            'source_url' => null,
            'name' => $name,
            'name_ar' => null,
            'name_en' => $name,
            'brand' => $this->clean($i['brand'] ?? null),
            'category' => $this->firstCategory(str_replace(' > ', ',', (string) ($i['category'] ?? ''))),
            'image_url' => $this->clean($i['images'][0] ?? null),
            'specs' => $this->specs([
                'brand' => $i['brand'] ?? null,
                'model' => $i['model'] ?? null,
                'size' => $i['size'] ?? null,
                'color' => $i['color'] ?? null,
                'weight' => $i['weight'] ?? null,
                'dimension' => $i['dimension'] ?? null,
                'category' => $i['category'] ?? null,
                'description' => isset($i['description']) ? mb_substr((string) $i['description'], 0, 500) : null,
            ]),
        ];
    }

    /** @return list<array{key:string, value:string}> */
    private function specs(array $pairs): array
    {
        $out = [];
        foreach ($pairs as $key => $value) {
            if (($v = $this->clean($value)) !== null) {
                $out[] = ['key' => $key, 'value' => $v];
            }
        }

        return $out;
    }

    private function firstCategory(?string $categories): ?string
    {
        $parts = array_values(array_filter(array_map(fn ($c) => $this->stripLang($c), explode(',', (string) $categories))));
        // Prefer the most specific category that is not a raw language-tagged entry
        $plain = array_values(array_filter($parts, fn ($c) => ! preg_match('/^[a-z]{2}:/', $c)));

        $pick = $plain ?: $parts;

        return $pick ? mb_substr($pick[count($pick) - 1], 0, 100) : null;
    }

    /** Open*Facts tags unrecognised values as "xx:Brand" / "fr:Snc" — drop the language prefix. */
    private function stripLang(mixed $v): ?string
    {
        $v = $this->clean($v);

        return $v === null ? null : (preg_replace('/(^|,\s*)xx:/u', '$1', $v) ?: null);
    }

    private function clean(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }
        $v = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $v)));

        return $v === '' ? null : $v;
    }
}
