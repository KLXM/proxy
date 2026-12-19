<?php

namespace Klxm\Proxy;

use Redaxo\Core\Filesystem\Path;

use function is_string;
use function strlen;

/**
 * Upstream requests per visitor (hashed IP address) and source in windows of 10 minutes – the proxy must not become a
 * free tile or API server for others. Answers from the cache do not count.
 *
 * @internal
 */
final class RateLimit
{
    public const int WINDOW = 600;

    /** Count one upstream request; false if the visitor is above the limit of the source */
    public static function hit(Source $source, string $ip, ?int $now = null): bool
    {
        if (0 === $source->rateLimit || '' === $ip) {
            return true;
        }
        $now ??= time();
        $window = intdiv($now, self::WINDOW);
        $key = hash('sha256', $source->name . '|' . $ip . '|' . self::salt());
        $file = Path::addonCache('proxy', '_rate/' . substr($key, 0, 2) . '/' . substr($key, 2, 30));
        $raw = @file_get_contents($file);
        [$w, $count] = is_string($raw) && str_contains($raw, ':') ? array_map('intval', explode(':', $raw, 2)) : [0, 0];
        $count = $w === $window ? $count + 1 : 1;
        if ($count > $source->rateLimit) {
            return false;
        }
        // no lock: under high parallelism a few requests more than the limit may pass, which is fine
        Store::write($file, $window . ':' . $count);

        return true;
    }

    private static function salt(): string
    {
        $file = Path::addonData('proxy', 'salt');
        $salt = @file_get_contents($file);
        if (!is_string($salt) || strlen($salt) < 32) {
            $salt = bin2hex(random_bytes(32));
            Store::write($file, $salt);
        }

        return $salt;
    }
}
