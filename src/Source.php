<?php

namespace Klxm\Proxy;

use Closure;
use Redaxo\Core\Filesystem\Path;

use function in_array;
use function is_string;
use function sprintf;

use const PHP_URL_HOST;
use const PHP_URL_PATH;

/**
 * A registered source: allowed prefixes and rules (built by ProxySourceBuilder).
 *
 * @internal
 */
final readonly class Source
{
    public const string ORIGIN_CODE = 'code';
    public const string ORIGIN_BUILTIN = 'builtin';

    /** Types that are never served as they are: the answer would run as script or page on the own domain */
    private const array ACTIVE_TYPES = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml',
        'text/javascript', 'application/javascript', 'application/x-javascript', 'application/ecmascript', 'text/ecmascript'];

    /**
     * @param list<string> $prefixes
     * @param int|Closure(string): int $ttl
     * @param list<string> $types
     * @param array<string, string> $headers
     * @param (Closure(string): ?ProxyRequest)|null $request
     * @param (Closure(string, string, string): string)|null $process
     * @param (Closure(string, string, int): string)|null $browserCache
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $origin,
        public array $prefixes,
        public bool $public,
        public int|Closure $ttl,
        public array $types,
        public int $maxBytes,
        public Storage $storage,
        public int $maxSize,
        public int $maxAge,
        public int $missTtl,
        public int $rateLimit,
        public array $headers,
        public ?Closure $request,
        public ?Closure $process,
        public ?Closure $browserCache,
        public string $description,
    ) {}

    public static function validName(string $name): bool
    {
        return 1 === preg_match('~^[a-z0-9][a-z0-9_-]{0,39}$~', $name);
    }

    /**
     * Clean prefixes: only http(s) with a host, no user info, query or fragment, always ending with "/" unless the
     * path already names a file or ends with a separator.
     *
     * @param iterable<mixed> $lines
     * @return list<string>
     */
    public static function normalizePrefixes(iterable $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (!is_string($line)) {
                continue;
            }
            $line = trim($line);
            if ('' === $line || str_starts_with($line, '#') || 1 !== preg_match('~^https?://[a-z0-9.-]+(:\d{1,5})?(/[^\s?#\\\\]*)?$~i', $line)) {
                continue;
            }
            $parts = parse_url($line);
            $host = strtolower((string) ($parts['host'] ?? ''));
            if (false === $parts || '' === $host || str_contains($host, '..')) {
                continue;
            }
            $line = strtolower((string) ($parts['scheme'] ?? 'https')) . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
            if (null === parse_url($line, PHP_URL_PATH)) {
                $line .= '/';
            }
            $out[] = $line;
        }

        return array_values(array_unique($out));
    }

    /** May this source fetch the URL? An allowed prefix, http(s), no control characters, backslashes or user info */
    public function allows(string $url): bool
    {
        if ('' === $url || 1 === preg_match('~[\x00-\x20\x7f\\\\]~', $url) || 1 !== preg_match('~^https?://~i', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (false === $parts || isset($parts['user']) || isset($parts['pass']) || !isset($parts['host'])) {
            return false;
        }
        // dot segments could leave an allowed path prefix after normalisation by the upstream
        if (1 === preg_match('~(^|/)(\.|%2e){1,2}(/|$)~i', (string) ($parts['path'] ?? ''))) {
            return false;
        }
        foreach ($this->prefixes as $prefix) {
            if (str_starts_with($url, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** Lifetime of the answer of a URL in seconds (at least 60) */
    public function ttlFor(string $url): int
    {
        return max(60, $this->ttl instanceof Closure ? (int) ($this->ttl)($url) : $this->ttl);
    }

    public function requestFor(string $url): ProxyRequest
    {
        return (null !== $this->request ? ($this->request)($url) : null) ?? new ProxyRequest($url);
    }

    /** Is the (normalised) content type allowed? Active types (HTML, SVG, XML, script) never are. */
    public function allowsType(string $type): bool
    {
        if ('' === $type || in_array($type, self::ACTIVE_TYPES, true)) {
            return false;
        }
        foreach ($this->types as $allowed) {
            if ($type === $allowed || (str_ends_with($allowed, '/') && str_starts_with($type, $allowed))) {
                return true;
            }
        }

        return false;
    }

    public function browserCacheFor(string $url, string $type, int $ttl): string
    {
        if (null !== $this->browserCache) {
            return ($this->browserCache)($url, $type, $ttl);
        }

        return sprintf('public, max-age=%d', min($ttl, 86400));
    }

    /** Folder of the cached answers */
    public function directory(): string
    {
        return Storage::Data === $this->storage ? Path::addonData('proxy', $this->name . '/') : Path::addonCache('proxy', $this->name . '/');
    }

    /**
     * Hosts of the prefixes (for the overview and the CSP of other addons).
     *
     * @return list<string>
     */
    public function hosts(): array
    {
        $hosts = [];
        foreach ($this->prefixes as $prefix) {
            $hosts[] = (string) parse_url($prefix, PHP_URL_HOST);
        }

        return array_values(array_unique($hosts));
    }
}
