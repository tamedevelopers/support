<?php

declare(strict_types=1);

namespace Tamedevelopers\Support\Traits;

use Tamedevelopers\Support\Server;

trait GeoLocationTrait
{
    /**
     * Build a User-Agent string from app config.
     *
     * @return string
     */
    protected static function getUserAgent(): string
    {
        try {
            $server = new Server();

            $appName  = $server->config('app.name', 'TameDeveloperApp');
            $appEmail = $server->config('mail.from.address', 'admin@domain.com');

            return "{$appName}/1.0 ({$appEmail})";
        } catch (\Throwable $e) {
            return 'TameDeveloperApp/1.0 (admin@domain.com)';
        }
    }
}