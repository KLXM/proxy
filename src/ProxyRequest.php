<?php

namespace Klxm\Proxy;

/**
 * The request the proxy sends upstream for a URL. The default is a GET of the URL itself; a source can change it with
 * ProxySourceBuilder::request(), e.g. a POST with the query of the URL as body, other headers or a longer timeout.
 */
final readonly class ProxyRequest
{
    public function __construct(
        public string $url,
        public string $method = 'GET',
        /** Request body (POST); null = none */
        public ?string $body = null,
        /** @var array<string, string> additional headers (win over the headers of the source) */
        public array $headers = [],
        /** Seconds for the whole request */
        public int $timeout = 10,
        /** Pause the host after a timeout or a server error (false e.g. for queries that may just be too large) */
        public bool $pauseOnFailure = true,
        /** Seconds between two requests to the host, from all PHP processes (usage policies such as Nominatim: 1) */
        public float $minInterval = 0.0,
    ) {}
}
