<?php

namespace Tamedevelopers\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use Tamedevelopers\Support\Str;
use Tamedevelopers\Support\Server;
use Tamedevelopers\Support\Collections\Collection;
use Tamedevelopers\Support\WebScraper\WebScraperApi;
use Tamedevelopers\Support\WebScraper\WebScraperEngineTrait;

/**
 * Class WebScraper
 *
 * High-performance, anti-bot resilient web scraper for e-commerce product pages.
 * Supports HTML parsing via DOMCrawler and JS/Cloudflare bypass via Headless engines and proxies.
 *
 * @package App\Services
 */
class WebScraper extends WebScraperApi
{
    use WebScraperEngineTrait;

    /**
     * Target raw URL requested by the user.
     *
     * @var string|null
     */
    protected ?string $rawUrl = null;

    /**
     * Cleaned target URL stripped of query string parameters.
     *
     * @var string|null
     */
    protected ?string $cleanUrl = null;

    /**
     * Extracted brand/company name derived from domain.
     *
     * @var string
     */
    protected string $company;

    /**
     * Scraping engine: 'auto' or 'dom' (escalates when needed), 'chromium', or 'http' (no browser).
     *
     * @var string
     */
    protected string $engine = 'auto';

    /**
     * Parsed e-commerce product payload.
     *
     * @var array
     */
    protected array $data = [];

    /**
     * Proxy connection configuration.
     *
     * @var string|null
     */
    protected ?string $proxy = null;

    /**
     * Last HTTP response status code.
     *
     * @var int
     */
    protected int $httpStatus = 0;

    /**
     * Error message captured during HTTP requests or anti-bot fetch.
     *
     * @var string|null
     */
    protected ?string $fetchError = null;

    /**
     * Third-party scraping API configuration.
     *
     * @var array|null
     */
    protected ?array $apiConfig = null;

    /** Response already downloaded by many() */
    protected ?array $prefetched = null;

    /** URL after redirects, used to resolve relative links */
    protected ?string $finalUrl = null;

    /** Folder where downloaded HTML is saved for inspection */
    protected ?string $htmlFolder = null;

    /** Allow localhost and private network targets */
    protected bool $allowPrivate = false;

    /**
     * List of realistic user-agent strings for browser impersonation.
     *
     * @var array<int, string>
     */
    protected array $userAgents = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:125.0) Gecko/20100101 Firefox/125.0',
    ];

    /**
     * WebScraper Constructor.
     *
     * @param string|null $url The target page URL to scrape.
     */
    public function __construct($url = null)
    {
        if (!$this->rawUrl && !empty($url)) {
            $this->rawUrl   = Str::trim($url);
            $this->cleanUrl = strtok($this->rawUrl, '?') ?: $this->rawUrl;
            $this->company  = $this->extractCompanyDomain($this->rawUrl);
            $this->proxy    = Server::config('services.scraper.proxy_url');
        }
    }

    /**
     * Instantiates the WebScraper instance fluently.
     *
     * @param string $url Target product URL.
     * @return static
     */
    public static function url(string $url)
    {
        return new static($url);
    }

    /**
     * Set the scraping execution engine.
     *
     * @param 'auto'|'dom'|'chromium'|'http' $engine
     * @return $this
     */
    public function setEngine(string $engine)
    {
        $this->engine = strtolower($engine);
        return $this;
    }

    /**
     * Explicitly pass a proxy URL for anti-bot bypass.
     *
     * @param string $proxy Example: "http://user:pass@123.45.67.89:8080"
     * @return $this
     */
    public function setProxy(string $proxy)
    {
        $this->proxy = $proxy;
        return $this;
    }

    /**
     * Save the HTML of every attempt into a folder, to see what each site returned.
     *
     * @return $this
     */
    public function saveHtml(string $folder)
    {
        $this->htmlFolder = rtrim($folder, '/\\');
        return $this;
    }

    /**
     * Allow private network URLs. Never enable this for user supplied URLs.
     *
     * @return $this
     */
    public function allowPrivateHosts(bool $allow = true)
    {
        $this->allowPrivate = $allow;
        return $this;
    }

    /**
     * Scrape many URLs, downloading them concurrently.
     *
     * @param array<int|string, string> $urls
     * @param callable|null $configure  fn(WebScraper $scraper) for api keys, proxy etc.
     * @param int $concurrency
     * @return array<int|string, static>  Same keys as $urls
     */
    public static function many(array $urls, ?callable $configure = null, int $concurrency = 10): array
    {
        $client  = new Client();
        $results = [];

        foreach (array_chunk($urls, max(1, $concurrency), true) as $chunk) {
            $promises = [];

            foreach ($chunk as $key => $url) {
                $scraper = new static($url);
                if ($configure) {
                    $configure($scraper);
                }
                $results[$key] = $scraper;

                if ($scraper->engine !== 'chromium' && $scraper->isSafeUrl($scraper->rawUrl)) {
                    $promises[$key] = $client->getAsync($scraper->rawUrl, $scraper->requestOptions());
                }
            }

            foreach (Utils::settle($promises)->wait() as $key => $result) {
                $results[$key]->prefetched = $result;
            }

            foreach (array_keys($chunk) as $key) {
                $results[$key]->fetch();
            }
        }

        return $results;
    }

    /**
     * Tries the fastest method first and only escalates when the result is
     * blocked or has no name/price: direct request, local Chrome, scraping API.
     *
     * @return $this
     */
    public function fetch()
    {
        $this->data       = [];
        $this->fetchError = null;
        $this->httpStatus = 0;

        $steps = [];
        if (!in_array($this->engine, ['headless', 'chrome', 'chromium'])) {
            $steps['direct'] = fn() => $this->fetchViaGuzzle($this->rawUrl);
        }
        $chromeFound = (bool) $this->findChrome();
        if ($this->engine !== 'http' && $chromeFound) {
            $steps['chromium'] = fn() => $this->fetchViaHeadlessBrowser($this->rawUrl);
        }
        // AliExpress loads the price late, so one more render often gets it
        if ($this->company === 'aliexpress' && isset($steps['chromium'])) {
            $steps['chromium-retry'] = $steps['chromium'];
        }
        if (!empty($this->apiConfig)) {
            $steps['api'] = fn() => $this->fetchViaApiDriver($this->rawUrl);
        }

        $best = [];
        $bestScore = -1;
        $used = $this->engine;
        $attempts = [];
        if ($this->engine !== 'http' && !$chromeFound) {
            $attempts['chromium'] = 'skipped: Chrome not found or proc_open disabled. Set CHROME_PATH.';
        }

        if (!$this->isSafeUrl($this->rawUrl)) {
            $this->fetchError = 'URL is not a public http(s) address.';
            $steps = [];
        } elseif (empty($steps)) {
            $this->fetchError = 'Chrome was not found. Set CHROME_PATH or configure a scraping API.';
        }

        foreach ($steps as $name => $step) {
            try {
                $html = (string) $step();

                if ($this->htmlFolder) {
                    is_dir($this->htmlFolder) || mkdir($this->htmlFolder, 0755, true);
                    file_put_contents("{$this->htmlFolder}/{$this->company}-" . substr(md5($this->rawUrl), 0, 6) . "-{$name}.html", $html);
                }
                $attempts[$name] = "HTTP {$this->httpStatus}, " . strlen($html) . ' bytes';

                // a missing page will not appear with another method
                if ($name === 'direct' && in_array($this->httpStatus, [404, 410])) {
                    $this->fetchError = "Page not found (HTTP {$this->httpStatus}).";
                    break;
                }

                if ($this->isUnavailableProduct($html)) {
                    $this->fetchError = 'Product unavailable: the site redirected to a different page.';
                    $attempts[$name] .= ', redirected away from the product';
                    $best = [];
                    break;
                }

                if ($this->isBlockedPage($html)) {
                    $this->fetchError = "Blocked by the website (HTTP {$this->httpStatus}).";
                    $attempts[$name] .= ', blocked';
                    continue;
                }

                $this->parseHtml($html);
                if (empty($this->data['name']) && empty($this->data['amount'])) {
                    $this->fetchError = 'No product data found in the page.';
                    $attempts[$name] .= ', no product data';
                    continue;
                }
                $attempts[$name] .= empty($this->data['amount']) ? ', no price found' : ', price found';
                $score = (!empty($this->data['name']) ? 1 : 0) + (!empty($this->data['amount']) ? 2 : 0);

                if ($score > $bestScore) {
                    [$best, $bestScore, $used] = [$this->data, $score, $name];
                }

                if ($score === 3) {
                    break;
                }
            } catch (\Throwable $e) {
                $this->fetchError = $e->getMessage();
                $attempts[$name] = 'error: ' . $e->getMessage();
            }
        }

        if ($best) {
            $this->data = $best;
            $this->fetchError = null;
        } else {
            $this->setDefaultFallbackData();
        }

        // Attach audit fingerprint metadata payload
        $this->attachFingerprint();
        $this->data['raw_data']['engine'] = $used;
        $this->data['raw_data']['attempts'] = $attempts;

        return $this;
    }

    /**
     * Retrieves extracted product dataset array.
     * 
     * @return \Tamedevelopers\Support\Collections\Collection
     */
    public function getData()
    {
        return new Collection($this->data);
    }
    
    /**
     * Get specific field from scraped data
     * 
     * @param string $field Field name (name, price, description, colors, sizes)
     * @param mixed $default
     * @return mixed Field value or null if not found
     */
    public function getField(string $field, $default = null)
    {
        $data = $this->data[$field] ?? null;

        return $data ?: $default;
    }
    
    /**
     * Get product company
     */
    public function getCompany(): string|null
    {
        return $this->getField('company');
    }
    
    /**
     * Get product name
     */
    public function getName(): string|null
    {
        return $this->getField('name');
    }
    
    /**
     * Get product amount (price) as string, or empty string if not found.
     */
    public function getAmount(): string|null
    {
        return $this->getField('amount');
    }
    
    /**
     * ISO 4217 code when detected (e.g. USD, EUR), or empty string.
     */
    public function getCurrency(): string|null
    {
        return $this->getField('currency');
    }
    
    /**
     * Get product description
     */
    public function getDescription(): string|null
    {
        return $this->getField('description');
    }
    
    /**
     * Get product colors
     */
    public function getColors(): array
    {
        return $this->getField('colors', []);
    }
    
    /**
     * Get product sizes
     */
    public function getSizes(): array
    {
        return $this->getField('sizes', []);
    }

    /**
     * Get product images
     * 
     * @return array List of image URLs
     */
    public function getImages(): array
    {
        return $this->getField('images', []);
    }
    
    /**
     * Get main product image
     */
    public function getMainImage(): string|null
    {
        return $this->getField('main_image');
    }
    
    /**
     * Get scraped data as JSON string
     * 
     * @param bool $prettyPrint Pretty print JSON
     * @return string JSON encoded data
     */
    public function toJson(bool $prettyPrint = true)
    {
        $flags = $prettyPrint ? JSON_PRETTY_PRINT : 0;

        return json_encode($this->data, $flags);
    }

}