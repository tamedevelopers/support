<?php

declare(strict_types=1);

namespace Tamedevelopers\Support;

use Tamedevelopers\Support\Str;
use Tamedevelopers\Support\Time;
use Tamedevelopers\Support\Server;
use Tamedevelopers\Support\Process\Http;

final class Cookie{
    
    /** 
     * @var string Site name 
     */
    protected static $name;
    
    /** 
     * @var string Expire Cookie name
     */
    protected static $expireName;

    /** @var string Time Cookie name */
    protected static $timeName;

    /** 
     * @var string Time format
     */
    protected static $timeFormat;

    /** 
     * @var mixed Expire time format
     */
    protected static $expireFormat;

    /** 
     * @var mixed Queued cookies
     */
    protected static $queued;
    
    /** 
     * Initialize site-specific cookie names and formats.
     */
    protected static function init(): static
    {
        self::$name         = Str::lower(Str::replace([' '], '', env('APP_NAME', '')));
        self::$timeName     = "__time_" . self::$name;
        self::$expireName   = "__expire_" . self::$name;
        self::$timeFormat   = Time::timestamp('next year', 'Y-m-d');
        self::$expireFormat = Time::timestamp('last year', 'Y-m-d');

        return new self();
    }

    /**
     * Create a cookie.
     *
     * @param mixed       $name     Cookie name.
     * @param mixed       $value    Cookie value.
     * @param int|string  $minutes  Expiration in minutes or strtotime string (0 = session).
     * @param string|null $path     Path where the cookie is available (default: '/').
     * @param string|null $domain   Domain for the cookie (e.g. '.example.com').
     * @param bool|null   $secure   Send only over HTTPS.
     * @param bool|null   $httponly Accessible only through HTTP (not JS).
     * @param bool|null   $force    Force setting even if headers are already sent.
     * @param string|null $samesite Same site
     * 
     * 
     * @return void
     */
    public static function set($name, $value = null, $minutes = 0, $path = null, $domain = null, $secure = null, $httponly = null, $force = null, $samesite = null)
    {
        // minutes
        $expires = self::minutesToExpire($minutes);

        // create default values
        $data = self::getDefaultPathAndDomain($value, $path, $domain, $secure, $httponly, $force, $samesite);

        // Set the cookie if headers not sent or forced
        if (!headers_sent() || $data['force'] === true) {
            if(!is_string($name)){
                $name = self::getName($name);
            }

            if(!is_string($value)){
                $value = self::getValue($value);
            }

            self::normalizeCookie(
                $name, 
                $value, 
                $expires, 
                $data['path'], 
                $data['domain'], 
                $data['secure'], 
                $data['httponly'], 
                $data['samesite']
            );
        }
    }

    /**
     * Expire the given cookie.
     *
     * @param mixed $name
     * @param bool $withSubdomain
     * @return void
     */
    public static function forget($name, $withSubdomain = false)
    {
        // Fetch secure and samesite context safely without triggering recursion
        $default = Http::getSessionConfig([
            'expire' => time() - 3600
        ]);

        $expire     = $default['expire'];
        $secure     = $default['secure'];
        $samesite   = $default['same_site'];
        $domain     = $default['domain'];
        $path       = '/';

        // Clear host-only variant (no domain)
        self::normalizeCookie($name, '', $expire, $path, $domain, $secure, false, $samesite);

        // Clear subdomain-scoped variant if requested and present
        if ($withSubdomain) {
            $subDomain = Http::getCookieDomain(true);
            if (!empty($subDomain) && Str::startsWith($subDomain, '.')) {
                self::normalizeCookie($name, '', $expire, $path, $subDomain, $secure, false, $samesite);
            }
        }
    }

    /**
     * Expire the given cookie.
     *
     * @param  mixed  $name
     * @return void
     */
    public static function expire($name)
    {
        self::forget($name);
    }

    /** 
     * Set Cookie Time
     */
    public static function setTime(): void
    {
        self::init()->set(self::$timeName, self::$timeFormat);
    }

    /** 
     * Set Cookie Expiration Time
     */
    public static function setExpire(): void
    {
        self::init()->set(self::$expireName, self::$expireFormat);
    }

    /** 
     * Get Time Data
     */
    public static function getTime(): mixed
    {
        return self::init()->get(self::$timeName);
    }

    /** 
     * Get Expire Time Data
     */
    public static function getExpire(): mixed
    {
        return self::init()->get(self::$expireName);
    }

    /** 
     * Cookie has name that exists
     * 
     * @param mixed $name
     * @return bool
     */
    public static function has($name = null)
    {
        return isset($_COOKIE[self::getName($name)]);
    }

    /** 
     * Get cookie 
     * 
     * @param mixed $name
     * @param mixed $default
     * @return mixed
     */
    public static function get($name = null, $default = null)
    {
        return $_COOKIE[self::getName($name)] ?? $default;
    }

    /** 
     * Get all cookie 
     * 
     * @param mixed $name
     * @return mixed
     */
    public static function all($name = null)
    {
        return self::get($name, $_COOKIE);
    }

    /**
     * Get the cookie value and immediately delete it.
     * 
     * @param mixed $name
     * @param mixed $default
     * @return mixed
     */
    public static function pull($name, $default = null)
    {
        $value = self::get($name, $default);

        self::forget($name);

        return $value;
    }

    /**
     * Set a short-lived cookie for the next request only.
     * Typically used for flash messages.
     *
     * @param mixed $name
     * @param mixed $value
     */
    public static function flash($name, $value): void
    {
        self::set($name, $value, '+1 minute');
    }

    /**
     * Queue a cookie to be set later.
     * Useful in response middleware before headers are sent.
     *
     * @param string $name
     * @param string|null $value
     * @param int|string $minutes
     * @param string|null $path
     * @param string|null $domain
     * @param bool|null $secure
     * @param bool|null $httponly
     * @param bool|null   $force    Force setting even if headers are already sent.
     * @param string|null $samesite Same site
     * @return void
     */
    public static function queue(string $name, $value = null, $minutes = 0, $path = null, $domain = null, $secure = null, $httponly = null, $force = null, $samesite = null)
    {
        self::$queued[] = compact(
            'name', 
            'value', 
            'minutes', 
            'path', 
            'domain', 
            'secure', 
            'httponly', 
            'force',
            'samesite'
        );
    }

    /**
     * Apply all queued cookies by sending them to the client,
     * then clear the queue.
     */
    public static function setQueue(): void
    {
        foreach (self::$queued as $cookie) {
            $name = $cookie['name'];
            if(!is_string($name)){
                $name = self::getName($cookie['name']);
            }

            $value = $cookie['value'];
            if(!is_string($value)){
                $value = self::getValue($cookie['value']);
            }

            self::set(
                $name,
                $value,
                $cookie['minutes'],
                $cookie['path'],
                $cookie['domain'],
                $cookie['secure'],
                $cookie['httponly'],
                $cookie['force'],
                $cookie['samesite'],
            );
        }
        
        self::$queued = [];
    }

    /**
     * Flush (clear) all cookies.
     * Removes everything in $_COOKIE by expiring them.
     */
    public static function flush(): void
    {
        foreach ($_COOKIE as $name => $value) {
            self::forget($name);
        }
    }

    /** 
     * Normalize a value into a string. 
     * 
     * @param mixed $name
     * @return string 
     */
    private static function getName($name = null)
    {
        if (is_array($name)) {
            return (string) (Str::head($name) ?? '');
        }

        if (is_object($name)) { 
            $array = Server::toArray($name); 
            return (string) (Str::last($array) ?? ''); 
        }

        return (string) $name;
    }
    
    /**
     *  Normalize a value into a string.
     *
     * @param  mixed $value
     * @return string
     */
    private static function getValue($value = null)
    {
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
        }

        if (is_object($value)) {
            if (method_exists($value, '__toString')) {
                return (string) $value;
            }
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
        }

        return (string) $value;
    }

    /** 
     * Set minutes
     * 
     * @param int|string $minutes
     * @return int
     */
    private static function minutesToExpire($minutes = 0)
    {
        if (empty($minutes)) {
            return 0;
        }
        if (is_numeric($minutes)) {
            return time() + (((int) $minutes) * 60);
        }
        
        $ts = strtotime((string) $minutes);
        if ($ts === false || $ts === -1) {
            // Invalid timestamp format, default to 0 (end of session)
            return 0;
        }
        
        return (int) $ts;
    }
    
    /**
     * Normalize Cookie
     *
     * @param   string $name
     * @param   string $value
     * @param   int $expires
     * @param   string $path
     * @param   string $domain
     * @param   bool $secure
     * @param   bool $httponly
     * @param   string $samesite
     * @return  void
     */
    private static function normalizeCookie($name, $value, $expires, $path, $domain, $secure, $httponly, $samesite)
    {
        $name       = (string) $name;
        $value      = (string) $value;
        $expires    = (int) $expires;
        $path       = (string) $path;
        $domain     = (string) $domain;
        $secure     = (bool) $secure;
        $httponly   = (bool) $httponly;
        $samesite   = (string) $samesite;

        if(empty($name)){
            return;
        } 

        try {
            // PHP 7.3+ supports array options
            if (PHP_VERSION_ID >= 70300) {
                @setcookie($name, $value, [
                    'expires'  => $expires,
                    'path'     => $path,
                    'domain'   => $domain,
                    'secure'   => $secure,
                    'httponly' => $httponly, 
                    'samesite' => $samesite,
                ]);
            } else {
                // fails (older PHP), fallback to legacy signature
                @setcookie($name, $value, $expires, $path, $domain, $secure, $httponly);
            }
        } catch (\Throwable $th) {
            // 
        }
    }

    /**
     * Get default path/domain and flags.
     *
     * @param  string|null  $value
     * @param  string|null  $path
     * @param  string|null  $domain
     * @param  bool|null  $secure
     * @param  bool|null  $httponly
     * @param  bool|null  $force
     * @param  string|null $samesite
     * 
     * @return array{
     *      value: string, 
     *      path: string, 
     *      domain: string, 
     *      secure: bool, 
     *      httponly: bool,
     *      force: bool,
     *      samesite: string,
     * }
     */
    private static function getDefaultPathAndDomain($value = null, $path = null, $domain = null, $secure = null, $httponly = null, $force = null, $samesite = null)
    {
        $default = Http::getSessionConfig();

        $data = [
            'value'     => $value,
            'path'      => $path,
            'domain'    => $domain,
            'secure'    => $secure,
            'httponly'  => $httponly,
            'force'     => $force,
            'samesite'  => $samesite,
        ];

        if(empty($data['path'])){
            $data['path'] = $default['path'];
        }

        if(empty($data['domain'])){
            $data['domain'] = $default['domain'];
        }

        if(is_null($data['secure'])){
            $data['secure'] = $default['secure'];
        }

        if(is_null($data['samesite'])){
            $data['samesite'] = $default['same_site'];
        }

        return [
            'value'     => !empty($data['value']) ? $data['value'] : '', 
            'path'      => !empty($data['path']) ? $data['path'] : '/', 
            'domain'    => !empty($data['domain']) ? $data['domain'] : '', 
            'secure'    => is_bool($data['secure']) ? $data['secure'] : false, 
            'httponly'  => is_bool($data['httponly']) ? $data['httponly'] : false,
            'force'     => is_bool($data['force']) ? $data['force'] : false,
            'samesite'  => !empty($data['samesite']) ? $data['samesite'] : 'lax',
        ];
    }
    
}