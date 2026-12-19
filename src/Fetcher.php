<?php

namespace Klxm\Proxy;

use Redaxo\Core\Core;
use Redaxo\Core\Filesystem\Path;
use RuntimeException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

use function dirname;
use function in_array;
use function strlen;

use const LOCK_EX;
use const LOCK_UN;
use const PATHINFO_EXTENSION;
use const PHP_URL_HOST;
use const PHP_URL_PATH;

/**
 * Upstream requests of the proxy with the HTTP client of the core: no redirects except to allowed addresses of the same
 * source (at most 3), size limit while downloading, content type check, short timeouts, a failing host is paused.
 *
 * @internal
 */
final class Fetcher
{
    /** After a timeout or server error no request goes to that host for so many seconds */
    public const int PAUSE = 30;

    private static ?HttpClientInterface $client = null;

    /** @internal tests: another client (e.g. MockHttpClient), null = the client of the core */
    public static function setClient(?HttpClientInterface $client): void
    {
        self::$client = $client;
    }

    /**
     * @return array{status: int, type: string, body: string, error: string}
     *         status 0 = no answer (timeout, connection, too large, type not allowed: see error)
     */
    public static function fetch(Source $source, string $url): array
    {
        $request = $source->requestFor($url);
        $host = strtolower((string) parse_url($request->url, PHP_URL_HOST));
        if (!$source->allows($request->url)) {
            return self::failure('forbidden');
        }
        if (self::paused($host)) {
            return self::failure('paused');
        }

        if ($request->minInterval > 0) {
            self::throttle($host, $request->minInterval);
        }
        $client = self::$client ?? Core::getHttpClient();
        $headers = ['Accept' => '*/*', ...$source->headers, ...$request->headers];
        $max = $source->maxBytes;
        $target = $request->url;
        $method = $request->method;
        $body = $request->body;
        try {
            for ($hop = 0;; ++$hop) {
                $options = [
                    'headers' => $headers,
                    'max_redirects' => 0,
                    'timeout' => min(5, $request->timeout),
                    'max_duration' => $request->timeout,
                    'on_progress' => static function (int $downloaded) use ($max): void {
                        if ($downloaded > $max) {
                            throw new RuntimeException('too large');
                        }
                    },
                ];
                if (null !== $body) {
                    $options['body'] = $body;
                }
                $response = $client->request($method, $target, $options);
                $status = $response->getStatusCode();
                if ($status < 300 || $status >= 400 || $hop >= 3) {
                    break;
                }
                // redirects only within the allowed addresses of the source (no detour to other hosts)
                $location = self::resolve($target, (string) ($response->getHeaders(false)['location'][0] ?? ''));
                if (null === $location || !$source->allows($location)) {
                    return self::failure('redirect', $status);
                }
                $response->cancel();
                $target = $location;
                $method = 'GET';
                $body = null;
            }
            $content = $response->getContent(false);
            $type = self::type((string) ($response->getHeaders(false)['content-type'][0] ?? ''), $target);
        } catch (Throwable $e) {
            if ($request->pauseOnFailure && !str_contains($e->getMessage(), 'too large')) {
                self::pause($host);
            }

            return self::failure(str_contains($e->getMessage(), 'too large') ? 'too_large' : 'network');
        }

        if (strlen($content) > $max) {
            return self::failure('too_large', $status);
        }
        if ($request->pauseOnFailure && (429 === $status || $status >= 500)) {
            self::pause($host);
        }
        if (200 === $status && !$source->allowsType($type)) {
            return self::failure('type', $status, $type);
        }

        return ['status' => $status, 'type' => $type, 'body' => $content, 'error' => ''];
    }

    /**
     * Content type without parameters; scripts are taken as JSON (JSONP-free APIs that send text/javascript), a missing
     * or generic type is guessed from the file extension.
     */
    public static function type(string $header, string $url): string
    {
        $type = strtolower(trim(explode(';', $header)[0]));
        if (in_array($type, ['text/javascript', 'application/javascript', 'application/x-javascript'], true)) {
            $type = 'application/json';
        }
        if ('' === $type || 'application/octet-stream' === $type || 'binary/octet-stream' === $type) {
            $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            $type = match ($ext) {
                'pbf', 'mvt' => 'application/x-protobuf',
                'json', 'geojson' => 'application/json',
                'png' => 'image/png',
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
                'woff2' => 'font/woff2',
                'woff' => 'font/woff',
                'ttf' => 'font/ttf',
                'pmtiles' => 'application/vnd.pmtiles',
                default => '' === $type ? '' : 'application/octet-stream',
            };
        }

        return $type;
    }

    public static function paused(string $host): bool
    {
        $file = self::pauseFile($host);

        return is_file($file) && time() - (int) @filemtime($file) < self::PAUSE;
    }

    public static function pause(string $host): void
    {
        $file = self::pauseFile($host);
        Store::write($file, (string) time());
        if (!is_file($file . '.host')) {
            Store::write($file . '.host', $host);
        }
    }

    /** @return list<string> hosts paused right now */
    public static function pausedHosts(): array
    {
        $hosts = [];
        foreach (glob(Path::addonCache('proxy', '_paused/*')) ?: [] as $file) {
            if (!str_ends_with($file, '.host') && time() - (int) @filemtime($file) < self::PAUSE) {
                $hosts[] = (string) @file_get_contents($file . '.host');
            }
        }

        return array_values(array_filter($hosts));
    }

    /** Wait until the last request to the host is $seconds ago (lock file shared by all PHP processes, at most 2 s) */
    private static function throttle(string $host, float $seconds): void
    {
        $file = Path::addonCache('proxy', '_throttle/' . md5($host));
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return;
        }
        $fp = @fopen($file, 'c+');
        if (false === $fp) {
            return;
        }
        flock($fp, LOCK_EX);
        $wait = (float) stream_get_contents($fp) + $seconds - microtime(true);
        if ($wait > 0) {
            usleep((int) (min(2.0, $wait) * 1_000_000));
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) microtime(true));
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /** Absolute address of a redirect target (relative to the current URL), null if unusable */
    public static function resolve(string $base, string $location): ?string
    {
        if ('' === $location) {
            return null;
        }
        if (1 === preg_match('~^https?://~i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return null;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = (string) ($parts['path'] ?? '/');

        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    private static function pauseFile(string $host): string
    {
        return Path::addonCache('proxy', '_paused/' . md5($host));
    }

    /** @return array{status: int, type: string, body: string, error: string} */
    private static function failure(string $error, int $status = 0, string $type = ''): array
    {
        return ['status' => $status, 'type' => $type, 'body' => '', 'error' => $error];
    }
}
