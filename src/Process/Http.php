<?php

declare(strict_types=1);

namespace Tamedevelopers\Support\Process;

use Closure;
use Illuminate\Http\Client\Factory;


/**
 * @method $this baseUrl(string $url) Set the base URL for the pending request
 * @method $this withBody($content, string $contentType = 'application/json') Attach a raw body to the request
 * @method $this asJson() Indicate the request body contains JSON
 * @method $this asForm() Indicate the request body contains form parameters
 * @method $this attach(string|array $name, string|resource $contents = '', ?string $filename = null, array $headers = []) Attach a file to the request
 * @method $this asMultipart() Indicate the request is a multi-part form request
 * @method $this bodyFormat(string $format) Specify the body format of the request
 * @method $this withQueryParameters(array $parameters) Set the given query parameters in the request URI
 * @method $this contentType(string $contentType) Specify the request's content type
 * @method $this acceptJson() Indicate that JSON should be returned by the server
 * @method $this accept(string $contentType) Indicate the type of content that should be returned by the server
 * @method $this withHeaders(array $headers) Add the given headers to the request
 * @method $this withHeader(string $name, mixed $value) Add the given header to the request
 * @method $this replaceHeaders(array $headers) Replace the given headers on the request
 * @method $this withBasicAuth(string $username, string $password) Specify the basic authentication username and password for the request
 * @method $this withDigestAuth(string $username, string $password) Specify the digest authentication username and password for the request
 * @method $this withToken(string $token, string $type = 'Bearer') Specify an authorization token for the request
 * @method $this withUserAgent(string|bool $userAgent) Specify the user agent for the request
 * @method $this withUrlParameters(array $parameters = []) Specify the URL parameters that can be substituted into the request URL
 * @method $this withCookies(array $cookies, string $domain) Specify the cookies that should be included with the request
 * @method $this maxRedirects(int $max) Specify the maximum number of redirects to allow
 * @method $this withoutRedirecting() Indicate that redirects should not be followed
 * @method $this withoutVerifying() Indicate that TLS certificates should not be verified
 * @method $this sink(string|resource $to) Specify the path where the body of the response should be stored
 * @method $this timeout(int $seconds) Specify the timeout (in seconds) for the request
 * @method $this connectTimeout(int $seconds) Specify the connect timeout (in seconds) for the request
 * @method $this withOptions(array $options) Replace the specified options on the request
 * 
 * @method $this retry(array|int $times, Closure|int $sleepMilliseconds = 0, ?callable $when = null, bool $throw = true) Specify the number of times the request should be attempted
 * @method $this withMiddleware(callable $middleware) Add new middleware to the client handler stack
 * @method $this withRequestMiddleware(callable $middleware) Add new request middleware to the client handler stack
 * @method $this withResponseMiddleware(callable $middleware) Add new response middleware to the client handler stack
 * @method $this beforeSending(callable $callback) Add a new "before sending" callback to the request
 *
 * @method \Illuminate\Http\Client\Response get(string $url, array|string|null $query = null) Issue a GET request to the given URL
 * @method \Illuminate\Http\Client\Response head(string $url, array|string|null $query = null) Issue a HEAD request to the given URL
 * @method \Illuminate\Http\Client\Response post(string $url, array $data = []) Issue a POST request to the given URL
 * @method \Illuminate\Http\Client\Response patch(string $url, array $data = []) Issue a PATCH request to the given URL
 * @method \Illuminate\Http\Client\Response put(string $url, array $data = []) Issue a PUT request to the given URL
 * @method \Illuminate\Http\Client\Response delete(string $url, array $data = []) Issue a DELETE request to the given URL
 * @method \Illuminate\Http\Client\Response send(string $method, string $url, array $options = []) Send the request to the given URL
 * 
 * 
 * 
 * @method static string method() Get the current HTTP request method (uppercased)
 * @method static string url() Get the full URL of the current request
 * @method static string uri() Get the request URI (path + query string)
 * @method static string path(bool $withExtension = true) Get the request path, optionally without .php extension
 * @method static string http() Get the current scheme with protocol separator ('https://' | 'http://')
 * @method static string host() Get the request host
 * @method static string full() Get the full root URL
 * @method static string request() Get the request URI relative to the base path
 * @method static string server() Get the server path
 * 
 * @method static mixed query(?string $key = null, mixed $default = null) Get a query string parameter, or all query params
 * @method static mixed post(?string $key = null, mixed $default = null) Get a POST parameter, or all POST data
 * @method static mixed input(?string $key = null, mixed $default = null) Get merged GET+POST input, or a single input value
 * @method static mixed header(string $key, mixed $default = null) Get a specific request header
 * @method static array headers() Get all request headers
 * @method static mixed cookie(string $key, mixed $default = null) Get a specific cookie value
 * @method static array cookies() Get all cookies
 * 
 * @method static ?string ip() Get the client IP address with proxy-aware resolution
 * @method static bool isAjax() Determine if the request is an AJAX request
 * @method static ?string referral() Get the referring URL
 * 
 * @method static bool pathStartsWith(string $needle, ?string $path = null) Determine if the path starts with the given needle
 * @method static bool pathEndsWith(string $needle, ?string $path = null) Determine if the path ends with the given needle
 * 
 * @method static string getHost(?string $url = null) Get the host from a URL (falls back to current full URL)
 * @method static string getHostName() Get the host name without port (handles IPv6 literals)
 * @method static string getDomain(bool $withProtocol = true) Get the domain URL, optionally with protocol
 * @method static ?string getCookieDomain(bool $withSubdomain = false) Get the cookie domain (null for localhost/IPs)
 * @method static string getRootPath(?string $path = null) Get the full root path with optional appended path
 * @method static string getBasePath(?string $path = null) Get the base path with optional appended path
 * @method static string getHostPath(?string $path = null, bool $allowFullPath = true) Get the host path with optional path
 * @method static string getScheme() Get the current scheme (https | http)
 * 
 * @method static array getSessionConfig(array $overrides = []) Build and cache the session config array for the current request
 * @method static array applySessionConfig(array $overrides = []) Apply the session config directly to Laravel's config repository
 * @method static void clearSessionConfigCache() Clear the cached session configuration
 * 
 * @method static bool urlExist(string $url) Check if a given URL is reachable
 * @method static bool isSecure() Check if the request uses a secure connection
 * @method static bool isInternet() Check if the internet connection is available
 * @method static bool isConsole() Alias for runningInConsole()
 * @method static bool isLocalIp() Check if the server is using a local/private IP
 * @method static bool isIpAccessedViaPrivateLanPort() Check if IP is accessed via private LAN port in browser
 * @method static bool isIpAccessedVia127Port() Check if IP is accessed via 127.0.0.1 port in browser
 * @method static bool isIpAccessedViaLocalHost() Check if IP is accessed via localhost in browser
 * @method static bool runningInConsole() Determine if the script is running in CLI mode
 * 
 * @method static void resetBrowserState(mixed $name = null, mixed $lifetime = 120, bool $force = false) Clear browser data (cookies) for the given name
 * 
 * */
class Http extends Factory
{
    /**
     * Create a new instance of your custom PendingRequest.
     *
     * @return \Tamedevelopers\Support\Process\PendingRequest
     */
    public function newPendingRequest(): PendingRequest
    {
        return new PendingRequest($this);
    }

    /**
     * Dynamically proxy static calls to a new custom PendingRequest instance.
     *
     * @param  string  $method
     * @param  array  $parameters
     * @return mixed
     */
    public static function __callStatic($method, $parameters)
    {
        $instance = new static();

        return $instance->newPendingRequest()->$method(...$parameters);
    }
}