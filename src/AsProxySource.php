<?php

namespace Klxm\Proxy;

use Attribute;

/**
 * Registers a source of the proxy: a class implementing ProxySource, found by the class discovery of the core.
 *
 *     #[AsProxySource('tiles', label: 'Map tiles')]
 *     final class TilesSource implements ProxySource
 *     {
 *         public function configure(ProxySourceBuilder $s): void
 *         {
 *             $s->allow('https://tiles.example.org/')
 *               ->ttl(30 * 86400)
 *               ->types('application/x-protobuf', 'image/png')
 *               ->storage(Storage::Data)->maxSize(500);
 *         }
 *     }
 *
 * Browser: Proxy::url('tiles', 'https://tiles.example.org/1/2/3.pbf'), server: Proxy::get('https://tiles.example.org/…').
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsProxySource
{
    public function __construct(
        /** Key: a-z, 0-9, "_" and "-", at most 40 characters; also the name of the cache folder */
        public string $name,
        /** Name on the page System › Proxy (default: the key) */
        public string $label = '',
    ) {}
}
