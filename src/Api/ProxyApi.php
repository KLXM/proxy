<?php

namespace Klxm\Proxy\Api;

use Klxm\Proxy\Proxy;
use Override;
use Redaxo\Core\ApiFunction\ApiFunction;
use Redaxo\Core\ApiFunction\AsApiFunction;
use Redaxo\Core\ApiFunction\Result;

use const PHP_SESSION_ACTIVE;

/**
 * Endpoint of the proxy: index.php?rex-api-call=proxy&source=<name>&url=<external URL> (public, only sources that are
 * not server-only, only allowed addresses).
 *
 * @internal
 */
#[AsApiFunction(Proxy::API)]
final class ProxyApi extends ApiFunction
{
    protected bool $published = true;
    protected bool $requiresCsrfProtection = false;

    #[Override]
    public function execute(): Result
    {
        // never lock the session: maps load many tiles in parallel
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        Proxy::send(Proxy::reply((string) ($_GET['source'] ?? ''), (string) ($_GET['url'] ?? ''), $_SERVER));
    }
}
