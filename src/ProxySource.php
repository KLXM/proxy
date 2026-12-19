<?php

namespace Klxm\Proxy;

/** A source of the proxy, registered with #[AsProxySource] */
interface ProxySource
{
    public function configure(ProxySourceBuilder $s): void;
}
