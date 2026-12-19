<?php

namespace Klxm\Proxy\ExtensionPoint;

use Klxm\Proxy\ProxySourceBuilder;
use Redaxo\Core\ExtensionPoint\ExtensionPoint;

/**
 * A source of the proxy right after its own configuration – projects add or remove addresses, change lifetimes or
 * limits of sources of other addons.
 *
 *     #[AsExtension]
 *     public static function proxySource(ProxySourceConfig $ep): void
 *     {
 *         if ('maps' === $ep->source) {
 *             $ep->subject->allow('https://tiles.example.org/')->maxSize(2000);
 *         }
 *     }
 *
 * @extends ExtensionPoint<ProxySourceBuilder>
 */
final class ProxySourceConfig extends ExtensionPoint
{
    public const string NAME = 'PROXY_SOURCE';

    /** @internal */
    public function __construct(
        /** Key of the source */
        public readonly string $source,
        ProxySourceBuilder $builder,
    ) {
        parent::__construct(self::NAME, $builder);
    }
}
