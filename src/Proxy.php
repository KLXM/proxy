<?php

namespace Klxm\Proxy;

use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Response;
use Throwable;

use function function_exists;
use function in_array;
use function is_string;

/**
 * Central proxy for external resources: addons register sources (#[AsProxySource]) with allowed address prefixes and
 * rules; the browser of the visitors only talks to the own server, which fetches from the upstream, checks and caches.
 *
 *     // browser: the endpoint index.php?rex-api-call=proxy&source=…&url=…
 *     $src = Proxy::url('tiles', 'https://tiles.example.org/1/2/3.pbf');
 *
 *     // server: same allow list, cache and limits, no endpoint
 *     $json = Proxy::get('https://api.example.org/search?q=Berlin')?->json();
 */
final class Proxy
{
    /** Name of the API function */
    public const string API = 'proxy';

    /** Types the endpoint compresses (images and fonts are compressed already) */
    private const array COMPRESS = ['application/json', 'application/geo+json', 'application/x-protobuf', 'application/vnd.mapbox-vector-tile',
        'text/css', 'text/plain', 'font/ttf', 'font/otf'];

    /** Address of the endpoint of a source (the caller appends "&url=…"), relative to the site */
    public static function endpoint(string $source): string
    {
        return Url::frontendController(['rex-api-call' => self::API, 'source' => $source]);
    }

    /** Address of an external URL through the endpoint of a source, relative to the site */
    public static function url(string $source, string $url): string
    {
        return Url::frontendController(['rex-api-call' => self::API, 'source' => $source, 'url' => $url]);
    }

    /**
     * Answer of an external URL for the server: from the cache if fresh, otherwise fetched (same allow list, limits
     * and cache as the endpoint); an expired copy if the upstream fails. Null if no source allows the URL or nothing
     * could be fetched. $source = null: the first source whose prefixes allow the URL.
     */
    public static function get(string $url, ?string $source = null): ?ProxyResult
    {
        $url = self::normalizeUrl($url);
        $src = null !== $source ? Sources::get($source) : Sources::forUrl($url);
        if (null === $src || !$src->allows($url)) {
            return null;
        }
        $loaded = self::load($src, $url);
        $meta = $loaded['meta'];
        if (null === $meta || 200 !== $meta['status']) {
            return null;
        }

        return new ProxyResult($url, $src->name, Store::file($src, $url), $meta['type'], 'STALE' !== $loaded['state'], 'HIT' === $loaded['state']);
    }

    /**
     * Put a URL into the cache without returning it (pre-filling, cronjob).
     *
     * @return 'cached'|'fetched'|'failed'|'forbidden'|'paused'
     */
    public static function warm(string $url, ?string $source = null): string
    {
        $url = self::normalizeUrl($url);
        $src = null !== $source ? Sources::get($source) : Sources::forUrl($url);
        if (null === $src || !$src->allows($url)) {
            return 'forbidden';
        }
        $loaded = self::load($src, $url);

        return match ($loaded['state']) {
            'HIT' => 'cached',
            'MISS' => 'fetched',
            default => 'paused' === $loaded['error'] ? 'paused' : 'failed',
        };
    }

    /** Does a source (or any source) allow the URL? */
    public static function allows(string $url, ?string $source = null): bool
    {
        $url = self::normalizeUrl($url);

        return null !== $source ? (bool) Sources::get($source)?->allows($url) : null !== Sources::forUrl($url);
    }

    /** Name of the first source that allows the URL */
    public static function sourceFor(string $url): ?string
    {
        return Sources::forUrl(self::normalizeUrl($url))?->name;
    }

    /** @return list<string> names of the registered sources */
    public static function sources(): array
    {
        return array_keys(Sources::all());
    }

    /**
     * Hosts of the allowed prefixes (e.g. for a list of third parties in the privacy policy).
     *
     * @return list<string>
     */
    public static function hosts(?string $source = null): array
    {
        $hosts = [];
        foreach (null !== $source ? array_filter([Sources::get($source)]) : Sources::all() as $src) {
            $hosts = [...$hosts, ...$src->hosts()];
        }

        return array_values(array_unique($hosts));
    }

    /**
     * Clean up one source or all: entries older than their max age, the oldest above the max size, temporary files.
     *
     * @return array{files: int, bytes: int}
     */
    public static function clean(?string $source = null): array
    {
        $total = ['files' => 0, 'bytes' => 0];
        foreach (null !== $source ? array_filter([Sources::get($source)]) : Sources::all() as $src) {
            $d = Store::clean($src);
            $total['files'] += $d['files'];
            $total['bytes'] += $d['bytes'];
        }

        return $total;
    }

    /** Delete the cache of one source or of all */
    public static function clear(?string $source = null): bool
    {
        $ok = true;
        foreach (null !== $source ? array_filter([Sources::get($source)]) : Sources::all() as $src) {
            $ok = Store::clear($src) && $ok;
        }

        return $ok;
    }

    /**
     * Files and bytes of a source.
     *
     * @return array{files: int, bytes: int, oldest: int|null, newest: int|null}
     */
    public static function stats(string $source): array
    {
        $src = Sources::get($source);

        return null !== $src ? Store::stats($src) : ['files' => 0, 'bytes' => 0, 'oldest' => null, 'newest' => null];
    }

    /**
     * URL as the proxy fetches and caches it: spaces and characters outside of RFC 3986 percent-encoded (PHP decodes
     * query parameters, font stacks such as "/fonts/Noto Sans Regular/0-255.pbf" contain spaces), existing %XX kept.
     */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if (1 === preg_match('~[\x00-\x1f\x7f]~', $url)) {
            return '';
        }

        return (string) preg_replace_callback('~[^A-Za-z0-9\-._\~!$&\'()*+,;=:@%/?#\[\]\\\\]~', static fn (array $m): string => rawurlencode($m[0]), $url);
    }

    /**
     * Answer of the endpoint for a source and a URL. $server: the request headers ($_SERVER).
     *
     * @internal
     *
     * @param array<string, mixed> $server
     */
    public static function reply(string $sourceName, string $url, array $server): Reply
    {
        $source = Sources::get($sourceName);
        if (null === $source || !$source->public) {
            return self::error(404, 'Unknown proxy source.');
        }
        $url = self::normalizeUrl($url);
        if (!$source->allows($url)) {
            return self::error(403, 'URL not allowed by the proxy source.');
        }

        $loaded = self::load($source, $url, (string) ($server['REMOTE_ADDR'] ?? ''));
        $meta = $loaded['meta'];
        if (null === $meta) {
            return match ($loaded['error']) {
                'limit' => self::error(429, 'Too many requests.', ['Retry-After' => (string) RateLimit::WINDOW]),
                'paused' => self::error(503, 'Proxy upstream temporarily unavailable.', ['Retry-After' => (string) Fetcher::PAUSE]),
                'type' => self::error(502, 'Content type not allowed by the proxy source.'),
                'too_large' => self::error(502, 'Answer too large for the proxy source.'),
                default => self::error(502, 'Proxy upstream failed.'),
            };
        }

        $common = [
            'X-Content-Type-Options' => 'nosniff',
            // answers of other providers on the own domain: never active when opened directly
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox",
            'Access-Control-Allow-Origin' => '*',
            'X-Robots-Tag' => 'noindex',
            'X-Proxy-Cache' => $loaded['state'],
        ];
        if (200 !== $meta['status']) {
            return new Reply($meta['status'], $common + ['Cache-Control' => 'public, max-age=' . min(3600, max(60, $meta['ttl'])), 'Content-Type' => 'text/plain; charset=utf-8']);
        }

        $etag = '"' . $meta['etag'] . '"';
        $cacheControl = 'STALE' === $loaded['state'] ? 'public, max-age=300' : $source->browserCacheFor($url, $meta['type'], $meta['ttl']);
        $compress = in_array($meta['type'], self::COMPRESS, true) || str_starts_with($meta['type'], 'text/');
        $headers = $common + [
            'Content-Type' => self::contentType($meta['type']),
            'Cache-Control' => $cacheControl,
            'ETag' => $etag,
        ];
        if ($compress) {
            $headers['Vary'] = 'Accept-Encoding';
        }
        if (self::etagMatches((string) ($server['HTTP_IF_NONE_MATCH'] ?? ''), $etag)) {
            return new Reply(304, array_diff_key($headers, ['Content-Type' => 1]));
        }

        $file = Store::file($source, $url);
        $range = (string) ($server['HTTP_RANGE'] ?? '');
        if ($compress && '' === $range && $meta['size'] > 512 && self::acceptsGzip((string) ($server['HTTP_ACCEPT_ENCODING'] ?? ''))) {
            $gz = Store::gzipCopy($file);
            if (null !== $gz) {
                return new Reply(200, $headers + ['Content-Encoding' => 'gzip'], $gz);
            }
        }

        return new Reply(200, $headers, $file, ranges: '' !== $range);
    }

    /**
     * Send an answer of the endpoint and end the request.
     *
     * @internal
     */
    public static function send(Reply $reply): never
    {
        Response::cleanOutputBuffers();
        http_response_code($reply->status);
        foreach ($reply->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (null === $reply->file) {
            if ('' !== $reply->body) {
                echo $reply->body;
            }
            exit;
        }
        if (!is_file($reply->file)) {
            http_response_code(404);
            exit;
        }
        if ($reply->ranges) {
            // ranges (e.g. PMTiles) with the file sender of the core
            Response::sendCacheControl($reply->headers['Cache-Control'] ?? 'public, max-age=3600');
            Response::sendFile($reply->file, $reply->headers['Content-Type'] ?? 'application/octet-stream');
            exit;
        }
        if (isset($reply->headers['Content-Encoding'])) {
            // the web server must not compress again
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
            }
            @ini_set('zlib.output_compression', '0');
        }
        header('Content-Length: ' . (int) @filesize($reply->file));
        readfile($reply->file);
        exit;
    }

    /**
     * Does an If-None-Match header match this ETag? Weak comparison (RFC 9110, 13.1.2): lists, weak validators and
     * "*"; the quoted tags are extracted instead of splitting at commas (an ETag may contain a comma).
     */
    public static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        if ('*' === trim($ifNoneMatch)) {
            return true;
        }
        preg_match_all('~(?:W/)?("[^"]*")~', $ifNoneMatch, $matches);
        preg_match('~(?:W/)?("[^"]*")~', $etag, $own);

        return isset($own[1]) && in_array($own[1], $matches[1], true);
    }

    /** Does the client accept gzip (and not with q=0)? */
    public static function acceptsGzip(string $acceptEncoding): bool
    {
        return 1 === preg_match('/(^|,)\s*gzip\s*(;\s*q=(?!0(\.0*)?\s*(,|$))[\d.]+)?\s*(,|$)/i', $acceptEncoding);
    }

    /**
     * Cached answer or a fresh fetch.
     *
     * @return array{meta: array{url: string, status: int, type: string, fetched: int, ttl: int, etag: string, size: int}|null, state: 'HIT'|'MISS'|'STALE'|'ERROR', error: string}
     */
    private static function load(Source $source, string $url, string $ip = ''): array
    {
        $meta = Store::meta($source, $url);
        if (null !== $meta && Store::isFresh($meta)) {
            return ['meta' => $meta, 'state' => 'HIT', 'error' => ''];
        }
        if (1 === random_int(1, 500)) {
            Store::cleanRandom($source);
        }
        if ('' !== $ip && !RateLimit::hit($source, $ip)) {
            return null !== $meta ? ['meta' => $meta, 'state' => 'STALE', 'error' => 'limit'] : ['meta' => null, 'state' => 'ERROR', 'error' => 'limit'];
        }

        $result = Fetcher::fetch($source, $url);
        if (200 === $result['status'] && '' === $result['error']) {
            $body = $result['body'];
            if (null !== $source->process) {
                try {
                    $body = ($source->process)($body, $result['type'], $url);
                } catch (Throwable) {
                    // a failing post-processing must not break the answer
                }
            }

            return ['meta' => Store::put($source, $url, 200, $result['type'], $body, $source->ttlFor($url)), 'state' => 'MISS', 'error' => ''];
        }
        if (in_array($result['status'], [204, 404, 410], true) && $source->missTtl > 0) {
            return ['meta' => Store::put($source, $url, $result['status'], '', '', $source->missTtl), 'state' => 'MISS', 'error' => ''];
        }

        // an expired copy is better than an error
        return null !== $meta
            ? ['meta' => $meta, 'state' => 'STALE', 'error' => '' !== $result['error'] ? $result['error'] : 'status']
            : ['meta' => null, 'state' => 'ERROR', 'error' => '' !== $result['error'] ? $result['error'] : 'status'];
    }

    private static function contentType(string $type): string
    {
        return str_starts_with($type, 'text/') || str_contains($type, 'json') ? $type . '; charset=utf-8' : $type;
    }

    /** @param array<string, string> $headers */
    private static function error(int $status, string $message, array $headers = []): Reply
    {
        return new Reply($status, $headers + ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], body: $message);
    }

    /** @internal for ProxyResult */
    public static function read(string $file): ?string
    {
        $content = @file_get_contents($file);

        return is_string($content) ? $content : null;
    }
}
