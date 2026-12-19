<?php

namespace Klxm\Proxy;

use Closure;

/**
 * Builder handed to ProxySource::configure() and to the extension point PROXY_SOURCE.
 *
 *     $s->allow('https://tiles.example.org/', 'https://fonts.example.org/glyphs/')
 *       ->ttl(30 * 86400)                       // or ->ttl(fn (string $url): int => …)
 *       ->types('application/x-protobuf', 'image/')
 *       ->maxBytes(5 * 1024 * 1024)             // largest single answer
 *       ->storage(Storage::Data)->maxSize(500)->maxAge(90)
 *       ->header('User-Agent', 'MyAddon (+https://example.org/)')
 *       ->serverOnly();                         // not reachable through the endpoint, only Proxy::get()
 */
final class ProxySourceBuilder
{
    public const array DEFAULT_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif', 'application/json',
        'application/geo+json', 'application/x-protobuf', 'application/vnd.mapbox-vector-tile', 'font/', 'application/font',
        'application/x-font', 'text/css', 'text/plain'];

    /** @var list<string> */
    private array $prefixes = [];
    private bool $public = true;
    /** @var int|Closure(string): int */
    private int|Closure $ttl = 86400;
    /** @var list<string> */
    private array $types = self::DEFAULT_TYPES;
    private int $maxBytes = 10 * 1024 * 1024;
    private Storage $storage = Storage::Cache;
    private int $maxSize = 500;
    private int $maxAge = 30;
    private int $missTtl = 600;
    private int $rateLimit = 3000;
    /** @var array<string, string> */
    private array $headers = [];
    /** @var (Closure(string): ?ProxyRequest)|null */
    private ?Closure $request = null;
    /** @var (Closure(string, string, string): string)|null */
    private ?Closure $process = null;
    /** @var (Closure(string, string, int): string)|null */
    private ?Closure $browserCache = null;
    private string $description = '';
    private string $label = '';

    /**
     * Allowed address prefixes (http or https with a host). A prefix without a path gets a trailing "/", so
     * https://example.org never allows https://example.org.evil.com. Invalid prefixes are dropped.
     */
    public function allow(string ...$prefixes): self
    {
        $this->prefixes = array_values(array_unique([...$this->prefixes, ...Source::normalizePrefixes($prefixes)]));

        return $this;
    }

    /** Remove prefixes again (e.g. in the extension point) */
    public function disallow(string ...$prefixes): self
    {
        $this->prefixes = array_values(array_diff($this->prefixes, Source::normalizePrefixes($prefixes)));

        return $this;
    }

    /** Only for the server (Proxy::get()), the endpoint answers 404 */
    public function serverOnly(bool $serverOnly = true): self
    {
        $this->public = !$serverOnly;

        return $this;
    }

    /** Lifetime of a cached answer in seconds (at least 60), or a function of the URL */
    public function ttl(int|Closure $seconds): self
    {
        $this->ttl = $seconds;

        return $this;
    }

    /** Allowed content types (prefixes such as "image/" allowed); replaces the defaults */
    public function types(string ...$types): self
    {
        $this->types = array_values(array_unique(array_map(static fn (string $t): string => strtolower(trim($t)), array_filter($types, static fn (string $t): bool => '' !== trim($t)))));

        return $this;
    }

    /** Largest single answer in bytes (larger downloads are aborted) */
    public function maxBytes(int $bytes): self
    {
        $this->maxBytes = $bytes;

        return $this;
    }

    public function storage(Storage $storage): self
    {
        $this->storage = $storage;

        return $this;
    }

    /** Largest size of the cache of this source in megabytes (0 = no limit); the oldest answers go first */
    public function maxSize(int $megabytes): self
    {
        $this->maxSize = $megabytes;

        return $this;
    }

    /** Answers not fetched again for so many days are deleted by the clean-up (cronjob proxy_cleanup) */
    public function maxAge(int $days): self
    {
        $this->maxAge = $days;

        return $this;
    }

    /** How long a 404/410/204 of the upstream is remembered (seconds, 0 = ask again every time) */
    public function missTtl(int $seconds): self
    {
        $this->missTtl = $seconds;

        return $this;
    }

    /** Requests to the upstream per visitor and 10 minutes (answers from the cache do not count; 0 = no limit) */
    public function rateLimit(int $requests): self
    {
        $this->rateLimit = $requests;

        return $this;
    }

    /** Header sent with every request of this source */
    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    /**
     * Build the upstream request of a URL (method, body, headers, timeout); null = plain GET.
     *
     * @param Closure(string $url): ?ProxyRequest $request
     */
    public function request(Closure $request): self
    {
        $this->request = $request;

        return $this;
    }

    /**
     * Change an answer before it is cached (e.g. fix or complete a JSON document). Gets body, content type and URL.
     *
     * @param Closure(string $body, string $type, string $url): string $process
     */
    public function process(Closure $process): self
    {
        $this->process = $process;

        return $this;
    }

    /**
     * Cache-Control for the browser. Default: "public, max-age=<ttl, at most a day>".
     *
     * @param Closure(string $url, string $type, int $ttl): string $browserCache
     */
    public function browserCache(Closure $browserCache): self
    {
        $this->browserCache = $browserCache;

        return $this;
    }

    /** Name on the page System › Proxy (wins over the label of the attribute, e.g. a translated text) */
    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /** Short text for the page System › Proxy (what is loaded, why) */
    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /** @internal */
    public function build(string $name, string $label, string $origin): Source
    {
        return new Source(
            name: $name,
            label: '' !== $this->label ? $this->label : ('' !== $label ? $label : $name),
            origin: $origin,
            prefixes: $this->prefixes,
            public: $this->public,
            ttl: $this->ttl,
            types: $this->types,
            maxBytes: max(1024, $this->maxBytes),
            storage: $this->storage,
            maxSize: max(0, $this->maxSize),
            maxAge: max(1, $this->maxAge),
            missTtl: max(0, $this->missTtl),
            rateLimit: max(0, $this->rateLimit),
            headers: $this->headers,
            request: $this->request,
            process: $this->process,
            browserCache: $this->browserCache,
            description: $this->description,
        );
    }
}
