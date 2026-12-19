<?php

namespace Klxm\Proxy;

use function is_array;

/** Answer of Proxy::get(): a cached file of the proxy */
final readonly class ProxyResult
{
    /** @internal */
    public function __construct(
        /** URL as fetched (normalised) */
        public string $url,
        /** Name of the source */
        public string $source,
        /** Path of the cached body – read only, the proxy may replace or delete it at any time */
        public string $file,
        /** Content type without parameters */
        public string $contentType,
        /** false: expired copy, because the upstream failed */
        public bool $fresh,
        /** true: from the cache without a request */
        public bool $cached,
    ) {}

    public function body(): string
    {
        return Proxy::read($this->file) ?? '';
    }

    /** @return array<mixed>|null decoded JSON, null if the body is no JSON object/array */
    public function json(): ?array
    {
        $data = json_decode($this->body(), true);

        return is_array($data) ? $data : null;
    }
}
