<?php

namespace Klxm\Proxy;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Redaxo\Core\Filesystem\Dir;
use SplFileInfo;
use Throwable;

use function dirname;
use function is_array;
use function is_string;
use function strlen;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Cached answers of a source on disk: <folder>/<2 hex>/<sha1 of the URL> holds the body, "<hash>.json" next to it the
 * meta data (URL, status, content type, time of the fetch, lifetime, ETag). Written atomically; temporary files and
 * gzip copies start with a dot.
 *
 * @internal
 */
final class Store
{
    /** @return array{url: string, status: int, type: string, fetched: int, ttl: int, etag: string, size: int}|null */
    public static function meta(Source $source, string $url): ?array
    {
        $file = self::file($source, $url);
        $raw = @file_get_contents($file . '.json');
        $meta = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($meta) || ($meta['url'] ?? null) !== $url) {
            return null;
        }
        if (200 === (int) ($meta['status'] ?? 0) && !is_file($file)) {
            return null;
        }

        return [
            'url' => $url,
            'status' => (int) ($meta['status'] ?? 0),
            'type' => (string) ($meta['type'] ?? ''),
            'fetched' => (int) ($meta['fetched'] ?? 0),
            'ttl' => (int) ($meta['ttl'] ?? 0),
            'etag' => (string) ($meta['etag'] ?? ''),
            'size' => (int) ($meta['size'] ?? 0),
        ];
    }

    /** @param array{fetched: int, ttl: int} $meta */
    public static function isFresh(array $meta, ?int $now = null): bool
    {
        return ($now ?? time()) - $meta['fetched'] < $meta['ttl'];
    }

    /** Path of the body of a URL */
    public static function file(Source $source, string $url): string
    {
        $hash = sha1($url);

        return $source->directory() . substr($hash, 0, 2) . '/' . $hash;
    }

    /**
     * Store an answer (status 200 with body, or a remembered miss without body).
     *
     * @return array{url: string, status: int, type: string, fetched: int, ttl: int, etag: string, size: int}
     */
    public static function put(Source $source, string $url, int $status, string $type, string $body, int $ttl): array
    {
        $file = self::file($source, $url);
        $meta = ['url' => $url, 'status' => $status, 'type' => $type, 'fetched' => time(), 'ttl' => $ttl,
            'etag' => substr(sha1($body), 0, 20), 'size' => strlen($body)];
        if (200 === $status) {
            self::write($file, $body);
            @unlink(self::gzipFile($file));
        } else {
            @unlink($file);
        }
        self::write($file . '.json', (string) json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $meta;
    }

    /** Mark an answer as fetched now (upstream said "not modified") */
    public static function touch(Source $source, string $url, int $ttl): void
    {
        $meta = self::meta($source, $url);
        if (null !== $meta) {
            $meta['fetched'] = time();
            $meta['ttl'] = $ttl;
            self::write(self::file($source, $url) . '.json', (string) json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    public static function gzipFile(string $file): string
    {
        return dirname($file) . '/.' . basename($file) . '.gz';
    }

    /** Gzip copy next to the body (created once, renewed with the body); null if it does not pay off */
    public static function gzipCopy(string $file): ?string
    {
        $gz = self::gzipFile($file);
        if (is_file($gz) && (int) @filemtime($gz) >= (int) @filemtime($file)) {
            return $gz;
        }
        $raw = @file_get_contents($file);
        // already compressed (some tile servers store gzipped tiles): never twice
        if (!is_string($raw) || str_starts_with($raw, "\x1f\x8b")) {
            return null;
        }
        $packed = gzencode($raw, 6);
        if (!is_string($packed) || strlen($packed) >= strlen($raw)) {
            return null;
        }
        self::write($gz, $packed);

        return is_file($gz) ? $gz : null;
    }

    /** Write atomically (temporary file + rename): parallel readers never see half a file */
    public static function write(string $file, string $content): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (false === @file_put_contents($tmp, $content) || !@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * Entries of a source (meta files), oldest fetch first is up to the caller.
     *
     * @return list<array{body: string, size: int, fetched: int}>
     */
    public static function entries(Source $source): array
    {
        $dir = rtrim($source->directory(), '/');
        if (!is_dir($dir)) {
            return [];
        }
        $entries = [];
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            /** @var SplFileInfo $f */
            foreach ($it as $f) {
                $name = $f->getFilename();
                if (!$f->isFile() || !str_ends_with($name, '.json') || str_starts_with($name, '.')) {
                    continue;
                }
                $body = substr($f->getPathname(), 0, -5);
                $raw = @file_get_contents($f->getPathname());
                $meta = is_string($raw) ? json_decode($raw, true) : null;
                $fetched = is_array($meta) ? (int) ($meta['fetched'] ?? 0) : (int) $f->getMTime();
                $size = (int) $f->getSize() + (is_file($body) ? (int) @filesize($body) : 0);
                $gz = self::gzipFile($body);
                if (is_file($gz)) {
                    $size += (int) @filesize($gz);
                }
                $entries[] = ['body' => $body, 'size' => $size, 'fetched' => $fetched];
            }
        } catch (Throwable) {
            // files vanish while the proxy cleans up: take what was found
        }

        return $entries;
    }

    /**
     * Files, bytes and the oldest/newest fetch of a source.
     *
     * @return array{files: int, bytes: int, oldest: int|null, newest: int|null}
     */
    public static function stats(Source $source): array
    {
        $stats = ['files' => 0, 'bytes' => 0, 'oldest' => null, 'newest' => null];
        foreach (self::entries($source) as $e) {
            ++$stats['files'];
            $stats['bytes'] += $e['size'];
            $stats['oldest'] = null === $stats['oldest'] ? $e['fetched'] : min($stats['oldest'], $e['fetched']);
            $stats['newest'] = null === $stats['newest'] ? $e['fetched'] : max($stats['newest'], $e['fetched']);
        }

        return $stats;
    }

    /**
     * Which entries does the clean-up delete? Older than the max age, then the oldest until the size is below 90 % of
     * the max size (0 = no limit).
     *
     * @param list<array{body: string, size: int, fetched: int}> $entries
     * @return list<string> body paths
     */
    public static function select(array $entries, int $now, int $maxAgeDays, int $maxBytes): array
    {
        usort($entries, static fn (array $a, array $b): int => $a['fetched'] <=> $b['fetched']);
        $delete = [];
        $total = 0;
        $keep = [];
        foreach ($entries as $e) {
            if ($now - $e['fetched'] > $maxAgeDays * 86400) {
                $delete[] = $e['body'];
            } else {
                $keep[] = $e;
                $total += $e['size'];
            }
        }
        if ($maxBytes > 0 && $total > $maxBytes) {
            foreach ($keep as $e) {
                if ($total <= $maxBytes * 0.9) {
                    break;
                }
                $delete[] = $e['body'];
                $total -= $e['size'];
            }
        }

        return $delete;
    }

    /**
     * Clean up a source: old entries, entries above the max size, temporary files older than an hour.
     *
     * @return array{files: int, bytes: int}
     */
    public static function clean(Source $source, ?int $now = null): array
    {
        $now ??= time();
        $entries = self::entries($source);
        $sizes = array_column($entries, 'size', 'body');
        $deleted = ['files' => 0, 'bytes' => 0];
        foreach (self::select($entries, $now, $source->maxAge, $source->maxSize * 1024 * 1024) as $body) {
            self::delete($body);
            ++$deleted['files'];
            $deleted['bytes'] += $sizes[$body] ?? 0;
        }
        self::cleanTemp(rtrim($source->directory(), '/'), $now);

        return $deleted;
    }

    /** Delete everything of a source: renamed first (the proxy sees an empty cache at once), then deleted */
    public static function clear(Source $source): bool
    {
        $dir = rtrim($source->directory(), '/');
        if (!is_dir($dir)) {
            return true;
        }
        $trash = $dir . '.old-' . bin2hex(random_bytes(3));

        return Dir::delete(@rename($dir, $trash) ? $trash : $dir);
    }

    /** Clean one random subfolder (on the fly, every few hundred requests) */
    public static function cleanRandom(Source $source): void
    {
        $dir = $source->directory() . bin2hex(random_bytes(1));
        if (!is_dir($dir)) {
            return;
        }
        $now = time();
        foreach ((array) @scandir($dir) as $name) {
            if (!is_string($name) || !str_ends_with($name, '.json') || str_starts_with($name, '.')) {
                continue;
            }
            $raw = @file_get_contents($dir . '/' . $name);
            $meta = is_string($raw) ? json_decode($raw, true) : null;
            $fetched = is_array($meta) ? (int) ($meta['fetched'] ?? 0) : 0;
            if ($now - $fetched > $source->maxAge * 86400) {
                self::delete($dir . '/' . substr($name, 0, -5));
            }
        }
        self::cleanTemp($dir, $now);
    }

    private static function delete(string $body): void
    {
        @unlink($body . '.json');
        @unlink($body);
        @unlink(self::gzipFile($body));
    }

    private static function cleanTemp(string $dir, int $now): void
    {
        if (!is_dir($dir)) {
            return;
        }
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            /** @var SplFileInfo $f */
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.tmp') && $now - (int) $f->getMTime() > 3600) {
                    @unlink($f->getPathname());
                }
            }
        } catch (Throwable) {
        }
    }
}
