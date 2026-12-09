<?php

declare(strict_types=1);

namespace Tamedevelopers\Support;

use Throwable;
use Tamedevelopers\Support\Capsule\FileCache;
use Tamedevelopers\Support\Process\Http;
use Tamedevelopers\Support\Traits\GeoLocationTrait;

/*
 * GeoLocation Helper
 * (c) Tame Developers 2026.
 * - tamedevelopers@gmail.com
 *
 * @author  Multi-provider geocoder with caching
 * @url     https://nominatim.openstreetmap.org
 * @url2    https://photon.komoot.io
 */
class GeoLocation
{
    use GeoLocationTrait;

    /** 
     * Output data
     * @var mixed
     */
    static protected $output;

    /**
     * Default positive-result TTL (seconds).
     * @var int
     */
    static protected int $cacheTTL = 86400; // 24h

    /**
     * Negative cache TTL (seconds) — how long to remember a failed lookup.
     * @var int
     */
    static protected int $negativeTTL = 900; // 15 min

    /**
     * After this many consecutive failures, use a longer negative TTL.
     * @var int
     */
    static protected int $failureThreshold = 2;

    /**
     * Escalated negative TTL (seconds) once failureThreshold is hit.
     * @var int
     */
    static protected int $negativeTTLEscalated = 3600; // 1h

    /**
     * List of geocoding provider endpoints.
     * Use {address} as placeholder.
     *
     * @var array
     */
    static protected array $providers = [
        "https://nominatim.openstreetmap.org/search?q={address}&format=json&limit=1&addressdetails=1",
        "https://photon.komoot.io/api/?q={address}&limit=1",
    ];

    /**
     * Set positive cache TTL (seconds).
     */
    static public function setCacheTTL(int $ttl): void
    {
        self::$cacheTTL = $ttl;
    }

    /**
     * Set negative cache TTL (seconds).
     */
    static public function setNegativeTTL(int $ttl): void
    {
        self::$negativeTTL = $ttl;
    }

    /**
     * Add a new geocoding provider endpoint.
     */
    static public function addProvider(string $url): void
    {
        self::$providers[] = $url;
    }

    /**
     * Convert address into coordinates using multi-engine fallback.
     *
     * @param string $address
     * @param bool   $serialize
     * @return array|null
     */
    static public function geocode($address, bool $serialize = false)
    {
        $cleanAddress = Str::trim($address);
        if ($cleanAddress === '') {
            return null;
        }

        $randKeyName    = md5(mb_strtolower($cleanAddress));
        $cacheKey       = "geocode_{$randKeyName}";
        $failKey        = "geocode_fail_{$randKeyName}";

        $cached = FileCache::serializeMode($serialize)->get($cacheKey);
        $failCount = (int) FileCache::serializeMode(false)->get($failKey);
        
        if ($cached !== null) {
            return self::resolveCached($cached);
        }

        if($failCount >= self::$failureThreshold) {
            return null;
        }

        // Compute once
        $result = self::routeGetData($cleanAddress);

        if ($result !== null) {
            FileCache::serializeMode($serialize)->put($cacheKey, $result, self::$cacheTTL);
            return $result;
        }

        // ---------------------------------------------------------------
        // Negative cache with failure escalation
        // ---------------------------------------------------------------
        $failCount++;

        $ttl = $failCount >= self::$failureThreshold
            ? self::$negativeTTLEscalated
            : self::$negativeTTL;

        FileCache::serializeMode(false)->put($failKey, $failCount, $ttl);

        return null;
    }

    /**
     * Static shortcut helper (alias of geocode).
     */
    static public function locate(string $address)
    {
        return self::geocode($address);
    }

    /**
     * Get a single preference from geocode output.
     *
     * @param string|null $address
     * @param string $preference lat|lng|formatted_address|engine|address|matched_address
     * @return mixed
     */
    static public function get($address = null, ?string $preference = 'lat')
    {
        $data = self::geocode($address);
        return $data[$preference] ?? null;
    }

    /**
     * Clear cache for a single address (success or failure).
     */
    static public function forget(string $address): void
    {
        $hash = md5(mb_strtolower(trim((string) $address)));

        FileCache::serializeMode(false)->forget('geocode_' . $hash);
        FileCache::serializeMode(false)->forget('geocode_fail_' . $hash);
    }
    
    /**
     * Normalize a cached payload.
     * Handles the case where cache stores either:
     *   - the full array (success)
     *   - the string "__FAIL__" (nothing — we don't cache failures in `geocode_` key)
     */
    static private function resolveCached(mixed $cached): ?array
    {
        if (is_array($cached)) {
            return $cached;
        }

        return null;
    }

    /**
     * Normalize all providers into one unified format.
     */
    static private function normalizeProviderData(mixed $raw, string $address, string $providerUrl = ''): array
    {
        // Nominatim: flat item with lat/lon/display_name
        if (isset($raw->lat) && isset($raw->lon)) {
            return [
                "lat"               => (float) $raw->lat,
                "lng"               => (float) $raw->lon,
                "formatted_address" => $raw->display_name ?? $address,
                "engine"            => "nominatim",
            ];
        }

        // Geoapify: features[0].properties { lat, lon, formatted }
        if (str_contains($providerUrl, 'geoapify.com')
            && isset($raw->features) && !empty($raw->features)) {
            $props = (array) ($raw->features[0]->properties ?? []);

            return [
                "lat"               => (float) ($props['lat'] ?? 0),
                "lng"               => (float) ($props['lon'] ?? 0),
                "formatted_address" => $props['formatted'] ?? $address,
                "engine"            => "geoapify",
            ];
        }

        // Photon: features[0].geometry.coordinates [lng, lat]
        if (isset($raw->features) && !empty($raw->features)) {
            $feature = (array) $raw->features[0];
            $coords  = $feature['geometry']['coordinates'] ?? [null, null];
            $props   = (array) ($feature['properties'] ?? []);

            $formatted = implode(', ', array_filter([
                $props['name']    ?? null,
                $props['street']  ?? null,
                $props['city']    ?? $props['town'] ?? null,
                $props['country'] ?? null,
            ]));

            return [
                "lat"               => (float) ($coords[1] ?? 0),
                "lng"               => (float) ($coords[0] ?? 0),
                "formatted_address" => $formatted !== '' ? $formatted : $address,
                "engine"            => "photon",
            ];
        }

        return [];
    }

    /**
     * Generate sanitized query variants (strict -> fuzzy).
     */
    static private function candidateQueries(string $address): array
    {
        return array_values(array_unique(array_filter([
            self::sanitizeAddress($address),
            $address,
        ])));
    }

    /**
     * Aggressive sanitization for Chinese/English floor levels, unit numbers, suffixes.
     */
    static public function sanitizeAddress(string $address): string
    {
        $sanitized = preg_replace('/[0-9A-Za-z\-]+[樓楼].*/u', '', $address);
        $sanitized = preg_replace('/[0-9A-Za-z\-]+[室|房|座|單元|单元].*/u', '', (string) $sanitized);
        $sanitized = preg_replace('/([0-9]+)\s*號/u', '$1', (string) $sanitized);
        $sanitized = preg_replace(
            '/(?i)(suite|apt|apartment|unit|room|rm|ste|fl|floor|#)\s*[a-z0-9\-]+/u',
            '',
            (string) $sanitized
        );

        return trim((string) $sanitized, " \t\n\r\0\x0B,");
    }

    /**
     * Build human-readable address string from parts.
     */
    static private function createAddress($data = null): string
    {
        $parts = [];

        if (!empty($data['formatted_address'])) {
            $parts[] = $data['formatted_address'];
        }

        return implode(', ', $parts);
    }

    /**
     * Process and map all data.
     */
    static private function routeGetData($address = null): ?array
    {
        $address = trim((string) $address);
        if ($address === '') {
            return null;
        }

        $raw          = null;
        $matchedQuery = $address;
        $matchedUrl   = '';

        foreach (self::candidateQueries($address) as $query) {
            foreach (self::$providers as $provider) {
                $url = str_replace('{address}', rawurlencode($query), $provider);

                try {
                    $request = Http::timeout(4)
                        ->withHeaders([
                            'User-Agent' => self::getUserAgent(),
                            'Accept'     => 'application/json',
                        ])
                        ->get($url);

                    if ($request->successful()) {
                        $json = $request->json();

                        if (is_object($json) || is_array($json)) {
                            $raw          = (object) $json;
                            $matchedQuery = $query;
                            $matchedUrl   = $provider;
                            break 2;
                        }
                    }
                } catch (Throwable $e) {
                    // try next
                }
            }
        }

        if ($raw === null) {
            return null;
        }

        $mapped = self::normalizeProviderData($raw, $matchedQuery, $matchedUrl);

        if (empty($mapped) || !isset($mapped['lat'], $mapped['lng'])) {
            return null;
        }

        self::$output = [
            "date"              => date('Y-m-d H:i:s'),
            "address"           => $address,
            "matched_address"   => $matchedQuery,
            "formatted_address" => $mapped['formatted_address'],
            "lat"               => $mapped['lat'],
            "lng"               => $mapped['lng'],
            "engine"            => $mapped['engine'],
        ];

        self::$output["coordinates"] = self::createAddress(self::$output);

        return self::$output;
    }
}