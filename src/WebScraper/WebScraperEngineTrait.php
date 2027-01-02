<?php

declare(strict_types=1);

namespace Tamedevelopers\Support\WebScraper;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Tamedevelopers\Support\Str;
use Tamedevelopers\Support\Tame;
use Tamedevelopers\Support\Time;
use Symfony\Component\DomCrawler\Crawler;
use GuzzleHttp\Exception\GuzzleException;

/**
 * @see \Tamedevelopers\Support\WebScraper
 */
trait WebScraperEngineTrait
{
    
    /**
     * Sets fallback data when page fetching fails completely.
     *
     * @return void
     */
    protected function setDefaultFallbackData(): void
    {
        $fallbackSvg = $this->generateCompanyPlaceholderSvg();

        $this->data = [
            'sku'         => $this->generateSku(),
            'company'     => ucfirst($this->company),
            'url'         => $this->cleanUrl,
            'name'        => null,
            'description' => null,
            'main_image'  => $fallbackSvg,
            'images'      => [$fallbackSvg],
            'colors'      => [],
            'sizes'       => [],
            'qty'         => 1,
            'currency'    => null,
            'amount'      => null,
        ];
    }

    /**
     * Appends execution trace diagnostics and scraping status to the dataset.
     *
     * @return void
     */
    protected function attachFingerprint(): void
    {
        $blockSignals = [];

        if (empty($this->data['name'])) {
            $blockSignals[] = 'data:name_missing';
        }

        if (empty($this->data['description'])) {
            $blockSignals[] = 'data:description_missing';
        }

        if (empty($this->data['currency'])) {
            $blockSignals[] = 'data:currency_missing';
        }

        if (empty($this->data['amount'])) {
            $blockSignals[] = 'data:amount_missing';
        }

        if (empty($this->data['main_image']) && empty($this->data['images'])) {
            $blockSignals[] = 'data:images_missing';
        }

        if ($this->httpStatus === 0) {
            $blockSignals[] = 'http:status=0';
        }

        if ($this->fetchError) {
            $blockSignals[] = 'fetch:error';
        }

        $isBlocked = (bool) $this->fetchError;

        $this->data['scraped_at'] = (new Time)->format('Y-m-d H:i:s');
        $this->data['raw_data']   = [
            'engine'        => $this->engine,
            'final_url'     => $this->finalUrl ?? $this->rawUrl,
            'http_status'   => $this->httpStatus,
            'blocked'       => $isBlocked,
            'block_signals' => $blockSignals,
            'block_reason'  => $this->fetchError ?? ($isBlocked ? 'Incomplete product payload extraction' : null),
            'fetch_error'   => $this->fetchError,
        ];
    }

    /**
     * Merges every data source found in the page, most reliable first.
     *
     * @param string $html Standard HTML markup string.
     * @return void
     */
    protected function parseHtml(string $html): void
    {
        $crawler = new Crawler($html);
        $og      = $this->extractOpenGraph($crawler);
        $dom     = $this->extractPriceAndCurrency($crawler);

        $sources = [
            $this->extractShopify($html),
            $this->extractJsonLd($crawler),
            $this->extractWooCommerce($crawler),
            $this->extractAmazon($html, $crawler),
            $this->extractWalmart($crawler),
            $this->extractAliExpress($html, $crawler),
        ];

        // first non-empty value wins
        $pick = function (string $key) use ($sources) {
            foreach ($sources as $source) {
                if (!empty($source[$key])) {
                    return $source[$key];
                }
            }
            return null;
        };

        $amount = $this->toAmount($pick('price'))
            ?? $this->toAmount($og['price'], $og['currency'])
            ?? $dom['amount'];

        $currency = $pick('currency') ?? $og['currency'] ?? $dom['currency'];
        if (!$currency && preg_match('/Shopify\.currency\s*=\s*\{"active":"([A-Z]{3})"/', $html, $match)) {
            $currency = $match[1];
        }

        // gallery images are only needed when structured data has few
        // AliExpress structured data lists only part of its gallery
        $images = ($this->company === 'aliexpress' ? ($sources[5]['images'] ?? []) : []) ?: ($pick('images') ?? []);
        if (count($images) < 2) {
            $images = array_merge($images, array_filter([$og['image']]), $this->getNodeImages($crawler));
        }
        $images = $this->sameSource($this->cleanImages($images)) ?: [$this->generateCompanyPlaceholderSvg()];

        $title = $pick('name')
            ?? $this->getNodeText($crawler, '#productTitle')
            ?? $og['title']
            ?? $this->getNodeText($crawler, 'h1');

        $description = $pick('description') ?? $og['description'] ?? $this->getNodeMeta($crawler, 'description');

        $this->data = [
            'sku'         => $pick('sku') ?? $this->generateSku(),
            'company'     => ucfirst($this->company),
            'url'         => $this->cleanUrl,
            'name'        => $this->cleanTitle($title),
            'description' => $this->cleanDescription($description),
            'main_image'  => $images[0],
            'images'      => $images,
            'colors'      => $this->uniqueValues($pick('colors') ?? ($this->extractSpecifics($crawler, 'colou?r') ?: $this->extractSelectOptions($crawler, ['color', 'colour']))),
            'sizes'       => $this->uniqueValues($pick('sizes') ?? ($this->extractSelectOptions($crawler, ['size', 'capacity']) ?: $this->extractSpecifics($crawler, 'size'))),
            'qty'         => 1,
            'currency'    => $currency ? strtoupper(trim((string) $currency)) : null,
            'amount'      => $amount,
        ];
    }

    /**
     * Extracts Schema.org Product / ProductGroup data from JSON-LD.
     *
     * @param Crawler $crawler DomCrawler Instance.
     * @return array
     */
    protected function extractJsonLd(Crawler $crawler): array
    {
        $products = [];

        $walk = function ($node) use (&$walk, &$products) {
            if (!is_array($node)) {
                return;
            }
            if (array_intersect((array) ($node['@type'] ?? []), ['Product', 'ProductGroup'])) {
                $products[] = $node;
                return;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };

        $crawler->filter('script[type="application/ld+json"]')->each(function (Crawler $node) use ($walk) {
            $walk(json_decode(trim($node->text(null, false)), true));
        });

        if (!$products) {
            return [];
        }

        $product  = $products[0]; // later ones are usually related items
        $variants = array_merge([$product], $this->asList($product['hasVariant'] ?? []));
        $data     = ['colors' => [], 'sizes' => [], 'images' => []];

        foreach ($variants as $variant) {
            foreach (['color' => 'colors', 'size' => 'sizes'] as $from => $to) {
                foreach ($this->asList($variant[$from] ?? []) as $value) {
                    $data[$to][] = is_array($value) ? ($value['name'] ?? '') : $value;
                }
            }

            foreach ($this->asList($variant['image'] ?? []) as $image) {
                $data['images'][] = is_array($image) ? ($image['contentUrl'] ?? $image['url'] ?? null) : $image;
            }

            foreach ($this->asList($variant['offers'] ?? []) as $offer) {
                $spec  = $this->asList($offer['priceSpecification'] ?? [])[0] ?? [];
                $price = $offer['price'] ?? $offer['lowPrice'] ?? $spec['price'] ?? null;

                if ($price && empty($data['price'])) {
                    $data['currency'] = $offer['priceCurrency'] ?? $spec['priceCurrency'] ?? null;
                    $data['price']    = $this->toAmount($price, $data['currency']);
                }
            }
        }

        foreach (['name', 'description', 'sku', 'productID'] as $key) {
            if (isset($product[$key]) && is_scalar($product[$key])) {
                $data[$key === 'productID' && empty($data['sku']) ? 'sku' : $key] = (string) $product[$key];
            }
        }

        return $data;
    }

    /**
     * Shopify stores publish exact product data at /products/{handle}.js
     */
    protected function extractShopify(string $html): array
    {
        $url = $this->finalUrl ?? $this->rawUrl;

        if (!str_contains($html, 'cdn.shopify.com') || !preg_match('~^(https?://[^/]+(?:/[^?#]*)?/products/[^/?#.]+)~i', $url, $match)) {
            return [];
        }

        try {
            $response = (new Client())->get($match[1] . '.js', $this->requestOptions());
            $product  = json_decode((string) $response->getBody(), true);
        } catch (\Throwable $e) {
            return [];
        }

        if (empty($product['variants'])) {
            return [];
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $price = $product['price'] ?? null;
        foreach ($product['variants'] as $variant) {
            if (($query['variant'] ?? null) == $variant['id']) {
                $price = $variant['price'];
            }
        }

        $data = [
            'name'        => $product['title'] ?? null,
            'description' => $product['description'] ?? null,
            'images'      => $product['images'] ?? [],
            'price'       => $price === null ? null : $price / 100, // Shopify sends cents
            'colors'      => [],
            'sizes'       => [],
        ];

        foreach ($product['options'] ?? [] as $option) {
            $name = strtolower($option['name'] ?? '');
            if (str_contains($name, 'colo')) {
                $data['colors'] = $option['values'];
            } elseif (str_contains($name, 'size')) {
                $data['sizes'] = $option['values'];
            }
        }

        return $data;
    }

    /**
     * WooCommerce variable products.
     */
    protected function extractWooCommerce(Crawler $crawler): array
    {
        $data = ['colors' => [], 'sizes' => []];

        $crawler->filter('form.variations_form select')->each(function (Crawler $select) use (&$data) {
            $name = strtolower((string) ($select->attr('name') ?? $select->attr('id')));
            $key  = str_contains($name, 'colo') ? 'colors' : (str_contains($name, 'size') ? 'sizes' : null);

            if ($key) {
                $select->filter('option')->each(function (Crawler $option) use (&$data, $key) {
                    if ($option->attr('value') !== '') {
                        $data[$key][] = $option->text();
                    }
                });
            }
        });

        return $data;
    }

    /**
     * Amazon keeps its variation values in an inline script.
     */
    protected function extractAmazon(string $html, Crawler $crawler): array
    {
        $data = ['colors' => [], 'sizes' => [], 'images' => []];

        if (!str_contains($this->company, 'amazon')) {
            return $data;
        }

        if (preg_match('/"variationValues"\s*:\s*(\{[^{}]*\})/', $html, $match)) {
            foreach ((array) json_decode($match[1], true) as $name => $values) {
                if (str_contains($name, 'color')) {
                    $data['colors'] = $values;
                } elseif (str_contains($name, 'size')) {
                    $data['sizes'] = $values;
                }
            }
        }

        if (preg_match_all('/"hiRes"\s*:\s*"(https:[^"]+)"/', $html, $matches)) {
            $data['images'] = $matches[1];
        }

        // the meta description is a category blurb, the bullet points are the real one
        $bullets = $crawler->filter('#feature-bullets li')->each(fn(Crawler $li) => $li->text());
        $data['description'] = implode(' ', $bullets) ?: $this->getNodeText($crawler, '#productDescription');

        return $data;
    }

    /** Walmart ships product data in __NEXT_DATA__ */
    protected function extractWalmart(Crawler $crawler): array
    {
        $script = $crawler->filter('script#__NEXT_DATA__');

        if ($this->company !== 'walmart' || !$script->count()) {
            return [];
        }

        $json    = json_decode($script->first()->text(null, false), true);
        $product = $json['props']['pageProps']['initialData']['data']['product'] ?? [];
        $data    = [
            'name'     => $product['name'] ?? null,
            'price'    => $product['priceInfo']['currentPrice']['price'] ?? null,
            'currency' => $product['priceInfo']['currentPrice']['currencyUnit'] ?? null,
            'images'   => array_column($product['imageInfo']['allImages'] ?? [], 'url'),
            'colors'   => [],
            'sizes'    => [],
        ];

        foreach ($product['variantCriteria'] ?? [] as $criteria) {
            $name = strtolower($criteria['name'] ?? '');
            $key  = str_contains($name, 'colo') ? 'colors' : (str_contains($name, 'size') ? 'sizes' : null);
            if ($key) {
                $data[$key] = array_column($criteria['variantList'] ?? [], 'name');
            }
        }

        return $data;
    }

    /** AliExpress image list and rendered option buttons */
    protected function extractAliExpress(string $html, Crawler $crawler): array
    {
        if ($this->company !== 'aliexpress') {
            return [];
        }

        $data = [
            'name'   => $this->getNodeText($crawler, '[data-pl="product-title"]'),
            'images' => [],
            'colors' => [],
            'sizes'  => [],
        ];

        if (preg_match('/"imagePathList"\s*:\s*(\[[^\]]*\])/', $html, $match)) {
            $data['images'] = json_decode($match[1], true) ?: [];
        }

        $crawler->filter('[class*="sku-item--property"]')->each(function (Crawler $group) use (&$data) {
            // "Metal color: Water Drop" -> "metal color"
            $title = strtolower(explode(':', (string) $this->getNodeText($group, '[class*="sku-item--title"]'))[0]);
            $key   = str_contains($title, 'colo') ? 'colors' : (str_contains($title, 'size') ? 'sizes' : null);

            if ($key) {
                $group->filter('[data-sku-col]')->each(function (Crawler $item) use (&$data, $key) {
                    $data[$key][] = $item->attr('title')
                        ?: $this->getNodeAttribute($item, 'img', 'alt')
                        ?: $item->text();
                });
            }
        });

        return $data;
    }

    /** "Label: value" rows, used for single-variant listings (eBay, Jiji) */
    protected function extractSpecifics(Crawler $crawler, string $label): array
    {
        $values = [];
        $rows   = '.ux-labels-values, .b-advert-attribute, [itemprop="additionalProperty"]';

        $crawler->filter($rows)->each(function (Crawler $row) use (&$values, $label) {
            $key = $this->getNodeText($row, '.ux-labels-values__labels, .b-advert-attribute__key, [itemprop="name"]');

            if ($key && preg_match('/^\s*(main |exterior )?' . $label . '\s*:?\s*$/i', $key)) {
                $values[] = $this->getNodeText($row, '.ux-labels-values__values, .b-advert-attribute__value, [itemprop="value"]');
            }
        });

        return $this->uniqueValues($values);
    }

    /** Remove the store name that sites append to titles */
    private function cleanTitle($title): string
    {
        $title = $this->cleanText($title);
        $store = preg_quote($this->company, '/');
        $clean = preg_replace('/\s+[|\-–]\s+(?:buy\s+)?' . $store . '\b[^|]{0,30}$/iu', '', $title);

        return trim((string) ($clean ?: $title));
    }

    /** A short store slogan is not a product description */
    private function cleanDescription($description): string
    {
        $text = $this->cleanText($description);

        if (preg_match('/^(Online Shopping for|Amazon\.com\s*:)/i', $text)) {
            return '';
        }

        return mb_strlen($text) < 90 && stripos($text, $this->company) !== false ? '' : $text;
    }

    /** Wrap a single value or object into a list */
    private function asList($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return is_array($value) && isset($value[0]) ? $value : (is_array($value) && !$value ? [] : [$value]);
    }

    /** Plain single-spaced text */
    private function cleanText($text): string
    {
        $text = strip_tags(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Trimmed, unique, non-empty option values */
    private function uniqueValues(array $values): array
    {
        $unique = [];

        foreach ($values as $value) {
            $value = is_scalar($value) ? $this->cleanText($value) : '';
            if ($value !== '' && mb_strlen($value) < 40 && !preg_match('/^(select|choose|pick|click)\b/i', $value)) {
                $unique[mb_strtolower($value)] = $value;
            }
        }

        return array_values($unique);
    }

    /**
     * "1,299.99", "1.299,99", "12.500" and "₦ 45,000" to float
     */
    protected function toAmount($raw, ?string $currency = null): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return $raw > 0 ? (float) $raw : null;
        }

        if (!is_string($raw) || !preg_match('/\d(?:[\d.,\'\x{00A0}\x{202F} ]*\d)?/u', $raw, $match)) {
            return null;
        }

        $number = preg_replace('/[^\d.,]/', '', $match[0]);
        $last   = max((int) strrpos($number, '.'), (int) strrpos($number, ','));

        if ($last > 0) {
            $decimals = strlen($number) - $last - 1;
            $mixed    = str_contains($number, '.') && str_contains($number, ',');
            $single   = substr_count($number, $number[$last]) === 1;
            $isDecimal = $mixed || ($single && ($decimals !== 3 || in_array($currency, ['KWD', 'BHD', 'OMR', 'JOD', 'TND'])));

            $whole  = str_replace(['.', ','], '', substr($number, 0, $isDecimal ? $last : strlen($number)));
            $number = $isDecimal ? $whole . '.' . substr($number, $last + 1) : $whole;
        }

        return (float) $number > 0 ? (float) $number : null;
    }

    /**
     * Extracts meta property tags from HTML header (OpenGraph protocol).
     *
     * @param Crawler $crawler DomCrawler Instance.
     * @return array
     */
    protected function extractOpenGraph(Crawler $crawler): array
    {
        return [
            'title'       => $this->getNodeMeta($crawler, 'og:title', 'property'),
            'description' => $this->getNodeMeta($crawler, 'og:description', 'property'),
            'image'       => $this->getNodeMeta($crawler, 'og:image', 'property'),
            'price'       => $this->getNodeMeta($crawler, 'product:price:amount', 'property'),
            'currency'    => $this->getNodeMeta($crawler, 'product:price:currency', 'property'),
        ];
    }

    /** Headers and limits shared by every direct request */
    protected function requestOptions(): array
    {
        $options = [
            'timeout'         => 15,
            'connect_timeout' => 5,
            'http_errors'     => false,
            'decode_content'  => true,
            'allow_redirects' => [
                'max'             => 5,
                'track_redirects' => true,
                'protocols'       => ['http', 'https'],
                'on_redirect'     => function ($request, $response, $uri) {
                    if (!$this->isSafeUrl((string) $uri)) {
                        throw new \RuntimeException('Redirect to a non public address.');
                    }
                },
            ],
            'headers' => [
                'User-Agent'      => $this->userAgents[array_rand($this->userAgents)],
                'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'en-US,en;q=0.9',
            ],
        ];

        if ($this->proxy) {
            $options['proxy'] = $this->proxy;
        }

        return $options;
    }

    /** Only public http(s) addresses, so a URL cannot reach your own server */
    protected function isSafeUrl(?string $url): bool
    {
        $parts = parse_url((string) $url);

        if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https']) || empty($parts['host'])) {
            return false;
        }

        if ($this->allowPrivate) {
            return true;
        }

        $host = trim($parts['host'], '[]');
        $ips  = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return !empty($ips);
    }

    /** Captcha, challenge and error pages must not be read as products */
    protected function isBlockedPage(string $html): bool
    {
        if (trim($html) === '' || $this->httpStatus >= 400) {
            return true;
        }

        if (preg_match('/<title[^>]*>\s*(Error Page \| eBay|Robot or human|Pardon Our Interruption|Security Measure|Just a moment|Attention Required|Access Denied|Robot Check|Are you a human)/i', $html)) {
            return true;
        }

        // real product pages can mention these, so only trust them on small pages
        return strlen($html) < 50000
            && preg_match('/_cf_chl_opt|cf-browser-verification|\/errors\/validateCaptcha|\/_____tmd_____\/punish/i', $html) === 1;
    }

    /** Sold out or removed products often redirect to a category page */
    protected function isUnavailableProduct(string $html): bool
    {
        // Jumia marks the category page it sends out of stock products to
        if ($this->company === 'jumia' && preg_match('/property="og:url"\s+content="[^"]*[?&]oos=1/i', $html)) {
            return true;
        }

        // the product number should still be in the address after redirects
        return preg_match('/\d{6,}/', (string) parse_url((string) $this->rawUrl, PHP_URL_PATH), $match) === 1
            && $this->finalUrl !== null
            && !str_contains($this->finalUrl, $match[0]);
    }

    /**
     * Executes HTTP request with Guzzle client using custom Headers & Proxy support.
     *
     * @param string $url Target URL.
     * @return string Raw HTML payload.
     * @throws GuzzleException
     */
    protected function fetchViaGuzzle(string $url): string
    {
        if ($this->prefetched) {
            $result = $this->prefetched;
            $this->prefetched = null;

            if ($result['state'] !== 'fulfilled') {
                throw $result['reason'];
            }
            $response = $result['value'];
        } else {
            $response = (new Client())->get($url, $this->requestOptions());
        }

        $this->httpStatus = $response->getStatusCode();

        $history = $response->getHeader('X-Guzzle-Redirect-History');
        $this->finalUrl = $history ? end($history) : $url;

        return (string) $response->getBody();
    }

    /**
     * Unified HTTP Handler for anti-bot scraping APIs.
     *
     * @param string $url Target product URL.
     * @return string Raw HTML payload.
     */
    protected function fetchViaApiDriver(string $url): string
    {
        $queryParams = $this->apiConfig['params'] ?? [];

        // Attach requested target URL
        $queryParams['url'] = $url;

        // rendering through these services can take a while
        $client = new Client([
            'timeout'         => 70,
            'connect_timeout' => 10,
            'http_errors'     => false,
        ]);

        $response = $client->get($this->apiConfig['endpoint'], ['query' => $queryParams]);

        $this->httpStatus = $response->getStatusCode();
        $this->finalUrl   = $url;

        return (string) $response->getBody();
    }

    /**
     * Renders the page with a locally installed Chrome, Chromium or Edge.
     *
     * @param string $url Target URL.
     * @return string Rendered HTML.
     */
    protected function fetchViaHeadlessBrowser(string $url)
    {
        $chrome = $this->findChrome();

        if (!$chrome) {
            throw new \RuntimeException('Chrome was not found. Set the CHROME_PATH environment value.');
        }

        $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'scrape_' . bin2hex(random_bytes(8));
        mkdir($work, 0700, true);

        try {
            $output  = $work . DIRECTORY_SEPARATOR . 'page.html';
            $command = [
                $chrome, '--headless', '--disable-gpu', '--no-first-run',
                '--disable-extensions', '--disable-background-networking',
                '--blink-settings=imagesEnabled=false',
                '--user-data-dir=' . $work . DIRECTORY_SEPARATOR . 'profile',
                '--virtual-time-budget=8000',
                '--dump-dom',
            ];

            if ($this->proxy) {
                $command[] = '--proxy-server=' . $this->proxy;
            }

            // Chrome refuses to start as root with its sandbox
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $command[] = '--no-sandbox';
            }

            $command[] = $url;

            $process = proc_open($command, [
                1 => ['file', $output, 'w'],
                2 => ['file', $work . DIRECTORY_SEPARATOR . 'error.log', 'w'],
            ], $pipes);

            if (!is_resource($process)) {
                throw new \RuntimeException('Unable to start Chrome.');
            }

            $deadline = microtime(true) + 30;
            while (proc_get_status($process)['running']) {
                if (microtime(true) > $deadline) {
                    proc_terminate($process);
                    break;
                }
                usleep(50000);
            }
            proc_close($process);

            // --dump-dom does not report a status code
            $this->httpStatus = filesize($output) > 0 ? 200 : 0;
            $this->finalUrl   = $url;

            return (string) file_get_contents($output);
        } finally {
            $this->removeDirectory($work);
        }
    }

    /** Find a Chrome, Chromium or Edge executable */
    protected function findChrome(): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }

        $paths = [$_ENV['CHROME_PATH'] ?? null, getenv('CHROME_PATH')];

        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['PROGRAMFILES', 'PROGRAMFILES(X86)', 'LOCALAPPDATA'] as $variable) {
                if ($root = getenv($variable)) {
                    $paths[] = $root . '\\Google\\Chrome\\Application\\chrome.exe';
                    $paths[] = $root . '\\Microsoft\\Edge\\Application\\msedge.exe';
                }
            }
        } else {
            array_push($paths,
                '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
                '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'
            );
        }

        foreach ($paths as $path) {
            if ($path && @is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Delete Chrome's temporary folder */
    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
            $path = $directory . DIRECTORY_SEPARATOR . $item;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
    }

    /**
     * Brand name from the host: de.aliexpress.com and jumia.com.ng both work.
     *
     * @param string $url Target URL.
     * @return string Parsed brand name.
     */
    protected function extractCompanyDomain(string $url)
    {
        $parts = explode('.', strtolower((string) parse_url($url, PHP_URL_HOST)));
        array_pop($parts); // tld

        if (count($parts) > 1 && in_array(end($parts), ['com', 'co', 'org', 'net'])) {
            array_pop($parts);
        }

        return end($parts) ?: 'unknown';
    }

    /**
     * Fallback for colors and sizes: <select> options and swatch items.
     *
     * @param Crawler $crawler DomCrawler instance.
     * @param array<int, string> $keywords Matching field attributes.
     * @return array
     */
    protected function extractSelectOptions(Crawler $crawler, array $keywords): array
    {
        $options = [];

        foreach ($keywords as $keyword) {
            foreach ([$keyword, ucfirst($keyword)] as $word) {
                $selector = implode(', ', [
                    "select[name*='{$word}'] option",
                    "select[id*='{$word}'] option",
                    "[id*='variation_{$word}'] li",
                    "[class*='{$word}'] [data-value]",
                    "[class*='swatch'][class*='{$word}'] [title]",
                    "[data-option-name*='{$word}'] [data-value]",
                    "input[type='radio'][name*='{$word}']",
                ]);

                $crawler->filter($selector)->each(function (Crawler $node) use (&$options) {
                    // empty option values are the "choose one" placeholder
                    if ($node->nodeName() === 'option' && $node->attr('value') === '') {
                        return;
                    }

                    $options[] = $node->attr('data-value') ?: $node->attr('title')
                        ?: ($node->nodeName() === 'input' ? $node->attr('value') : $node->text());
                });
            }
        }

        return $this->uniqueValues($options);
    }

    /**
     * Extracts currency and price from the DOM.
     *
     * @param Crawler $crawler
     * @return array{currency: ?string, amount: ?float}
     */
    protected function extractPriceAndCurrency(Crawler $crawler): array
    {
        $amount   = null;
        $currency = $this->getNodeMeta($crawler, 'product:price:currency', 'property')
            ?? $this->getNodeMeta($crawler, 'og:price:currency', 'property')
            ?? $this->getNodeAttribute($crawler, '[itemprop="priceCurrency"]', 'content');

        // specific first, generic last. "ins" is the sale price
        $selectors = [
            '[itemprop="price"]', '.x-price-primary', '[class*="price-default--current--"]', '[class*="price--currentPriceText"]', '.priceToPay .a-offscreen', '#corePrice_feature_div .a-offscreen',
            '.a-price .a-offscreen', '#priceblock_dealprice', '#priceblock_ourprice', '#price_inside_buybox',
            '.-b.-ltr.-nn.-pxs', '.-b.-primary.-fs24', '.qa-advert-price', '[itemprop="offers"] .price',
            '.product-price-current', '[data-pl="product-price"]', '[data-asin-price]',
            '.summary .price ins', '.summary .price', '.product-price', '.price ins', '.price',
        ];

        foreach ($selectors as $selector) {
            $node = $crawler->filter($selector);
            if (!$node->count()) {
                continue;
            }

            $node = $node->first();
            $raw  = $node->attr('content') ?: $node->attr('data-asin-price') ?: $node->text();
            $code = $currency ?: $this->inferCurrencyFromPriceText($node->text() ?: $raw);

            if ($amount = $this->toAmount($raw, $code)) {
                $currency = $code;
                break;
            }
        }

        return ['currency' => $currency, 'amount' => $amount];
    }

    /**
     * Infer currency code from raw price text.
     *
     * @param string $raw
     * @return ?string Returns currency code or null if undetected
     */
    private function inferCurrencyFromPriceText(string $raw): ?string
    {
        if (preg_match('/(?<![A-Z])(USD|EUR|GBP|NGN|GHS|KES|ZAR|INR|CNY|JPY|CAD|AUD|BRL|AED|SAR|EGP|KWD)(?![A-Z])/', $raw, $match)) {
            return $match[1];
        }

        // longer symbols must come before "$"
        $symbols = [
            'CA$' => 'CAD', 'C$' => 'CAD', 'AU$' => 'AUD', 'A$' => 'AUD', 'R$' => 'BRL', 'US$' => 'USD',
            'GH₵' => 'GHS', 'KSh' => 'KES', '₦' => 'NGN', '₹' => 'INR', '€' => 'EUR', '£' => 'GBP',
        ];

        foreach ($symbols as $symbol => $code) {
            if (str_contains($raw, $symbol)) {
                return $code;
            }
        }

        // "$" and "¥" are shared, so the domain decides
        $host = (string) parse_url((string) $this->rawUrl, PHP_URL_HOST);

        if (str_contains($raw, '¥')) {
            return str_ends_with($host, '.cn') ? 'CNY' : 'JPY';
        }

        if (str_contains($raw, '$')) {
            $domains = ['.ca' => 'CAD', '.au' => 'AUD', '.nz' => 'NZD', '.sg' => 'SGD', '.hk' => 'HKD', '.mx' => 'MXN'];
            foreach ($domains as $suffix => $code) {
                if (str_ends_with($host, $suffix)) {
                    return $code;
                }
            }
            return 'USD';
        }

        return null;
    }

    /**
     * Safely reads plain text from a CSS selector.
     *
     * @param Crawler $crawler DomCrawler instance.
     * @param string $selector CSS Selector string.
     * @return string|null
     */
    protected function getNodeText(Crawler $crawler, string $selector): ?string
    {
        try {
            return $crawler->filter($selector)->first()->text();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Safely reads content attribute from a `<meta>` tag.
     *
     * @param Crawler $crawler DomCrawler instance.
     * @param string $value Meta tag key value.
     * @param string $attr Attribute name ('name' or 'property').
     * @return string|null
     */
    protected function getNodeMeta(Crawler $crawler, string $value, string $attr = 'name'): ?string
    {
        try {
            return $crawler->filter("meta[{$attr}='{$value}']")->first()->attr('content');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Safely reads an attribute from an HTML node.
     *
     * @param Crawler $crawler DomCrawler instance.
     * @param string $selector CSS Selector string.
     * @param string $attr Attribute name (e.g., 'src', 'href').
     * @return string|null
     */
    protected function getNodeAttribute(Crawler $crawler, string $selector, string $attr): ?string
    {
        try {
            return $crawler->filter($selector)->first()->attr($attr);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Extracts product image URLs from gallery elements.
     *
     * @param Crawler $crawler DomCrawler instance.
     * @return array<int, string>
     */
    protected function getNodeImages(Crawler $crawler): array
    {
        $images = [];

        // gallery selectors first, "main img" only if nothing else matched
        $groups = [
            '#slide-container img, #imgTagWrapperId img, .-gallery img, .image-gallery img, '
            . '[data-testid="product-images"] img, [data-testid="media-thumbnail"] img, .qa-image-block img, '
            . '.b-slider img, .images-view-item img, .product__media img, .product-single__photos img, '
            . '.woocommerce-product-gallery img, .product-gallery img, #product-gallery img',
            'main img',
        ];

        $attributes = [
            'data-old-hires', 'data-large_image', 'data-large-image', 'data-zoom-image', 'data-full-src',
            'data-srcset', 'srcset', 'data-original', 'data-lazy-src', 'data-src', 'src',
        ];

        foreach ($groups as $selector) {
            $crawler->filter($selector)->each(function (Crawler $node) use (&$images, $attributes) {
                foreach ($attributes as $attribute) {
                    $src = trim((string) $node->attr($attribute));

                    if (str_ends_with($attribute, 'srcset')) {
                        $src = $this->largestFromSrcset($src);
                    }

                    if ($src !== '' && !str_starts_with($src, 'data:')) {
                        $images[] = $src;
                        break;
                    }
                }
            });

            if ($images) {
                break;
            }
        }

        return array_slice($images, 0, 20);
    }

    /** Biggest candidate of a srcset. URLs may contain commas */
    private function largestFromSrcset(string $srcset): string
    {
        $best = '';
        $size = -1.0;

        foreach (preg_split('/,\s+|(?<=\d[wx]),/', $srcset) as $candidate) {
            [$url, $descriptor] = array_pad(preg_split('/\s+/', trim($candidate), 2), 2, '1x');
            if ((float) $descriptor > $size) {
                [$best, $size] = [$url, (float) $descriptor];
            }
        }

        return $best;
    }

    /** Drop pictures hosted elsewhere, e.g. imgur banners in a seller's description */
    private function sameSource(array $images): array
    {
        if (!$images) {
            return [];
        }

        $main = $this->extractCompanyDomain($images[0]);

        return array_values(array_filter($images, fn($url) => $this->extractCompanyDomain($url) === $main));
    }

    /** Absolute, filtered and de-duplicated image list */
    protected function cleanImages(array $images): array
    {
        $clean = [];

        foreach ($images as $image) {
            $url = is_string($image) ? $this->resolveUrl(trim($image)) : null;

            if (!$url || !$this->isValidImageUrl($url)) {
                continue;
            }

            // same picture in different sizes counts once
            $key = preg_replace(
                ['~([?&])(w|h|width|height|q|quality|v)=[^&]*~i', '~/fit-in/\d+x\d+/|/\d+x\d+/~', '~_(\d+x\d*|x\d+)(?=\.\w+)~', '~\._[^/]*_(?=\.)~', '~[?&]+$~'],
                ['$1', '/', '', '', ''],
                $url
            );

            $clean[$key] ??= $url;
        }

        return array_values($clean);
    }

    /**
     * Rejects icons, badges and non http sources. Query strings are kept
     * because many CDNs need them.
     *
     * @param string|null $url
     * @return bool
     */
    protected function isValidImageUrl(?string $url): bool
    {
        if (!$url || !preg_match('~^(https?:)?//|^/~i', $url)) {
            return false;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        // whole words only, so "silicone" is not treated as "icon"
        return !preg_match('~(?<![a-z])(logo|icons?|badge|avatar|banner|sprite|loader|spinner|placeholder|star-rating|pixel|blank)(?![a-z])|\.(svg|gif)$~i', $path);
    }

    /**
     * Generate a standalone SVG placeholder string using the company or brand name.
     *
     * @param string|null $text
     * @return string
     */
    protected function generateCompanyPlaceholderSvg(?string $text = null): string
    {
        return Tame::svgPlaceholder($text ?? $this->company ?? 'Store');
    }

    /**
     * Converts relative URLs into absolute ones.
     *
     * @param string|null $url Rel or Abs URL.
     * @return string|null Absolute URL string.
     */
    protected function resolveUrl(?string $url): ?string
    {
        if (!$url) {
            return null;
        }

        if (preg_match('~^https?://~i', $url)) {
            return $url;
        }

        $base = $this->finalUrl ?? $this->rawUrl;

        return (string) UriResolver::resolve(new Uri($base), new Uri($url));
    }

    /**
     * Generates a fallback SKU code based on company name and a random integer.
     *
     * @return string
     */
    protected function generateSku(): string
    {
        return strtoupper(substr($this->company, 0, 3)) . '-' . rand(100000, 999999);
    }
    
}