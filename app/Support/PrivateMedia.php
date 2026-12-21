<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * Uploads that must not be publicly browsable (attendance proof photos, leave
 * attachments) are stored on the private local disk and only reachable through
 * short-lived signed URLs.
 */
class PrivateMedia
{
    public const DISK = 'local';

    public const URL_TTL_MINUTES = 60;

    /**
     * @param  array<string, string|int>  $parameters
     */
    public static function url(string $routeName, array $parameters): string
    {
        return URL::temporarySignedRoute(
            $routeName,
            now()->addMinutes(self::URL_TTL_MINUTES),
            $parameters
        );
    }
}
