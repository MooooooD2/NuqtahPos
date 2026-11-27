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
 * Results are cached per barcode to respect the providers' rate limits
 * (Open Food Facts: 15 product reads/min/IP; eg-drugs: 60/min/IP).
 */
class BarcodeLookupService
{
    private const FOUND_TTL = 60 * 60 * 24 * 7;   // 7 days
    private const MISS_TTL = 60 * 60 * 6;         // 6 hours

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

        $key = "barcode_lookup:v2:{$barcode}";
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $result = $this->fetch($barcode);
        Cache::put($key, $result ?? false, $result ? self::FOUND_TTL : self::MISS_TTL);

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
            return null;
        }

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

        return null;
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
            'brand' => $this->clean($p['brands'] ?? null),
            'category' => $this->firstCategory($p['categories'] ?? null),
            'image_url' => $this->clean($p['image_front_url'] ?? null),
            'specs' => $this->specs([
                'name_en' => $nameEn && $nameEn !== $name ? $nameEn : null,
                'brand' => $p['brands'] ?? null,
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
        $parts = array_values(array_filter(array_map('trim', explode(',', (string) $categories))));

        return $parts ? mb_substr(end($parts), 0, 100) : null;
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
