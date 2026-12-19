<?php

namespace Klxm\Proxy;

/**
 * Answer of the endpoint, built by Proxy::reply() and sent by Proxy::send() (separated for the tests).
 *
 * @internal
 */
final readonly class Reply
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers = [],
        /** File to send (body of a cached answer or its gzip copy) */
        public ?string $file = null,
        public string $body = '',
        /** Send the file with the core (ranges) */
        public bool $ranges = false,
    ) {}
}
