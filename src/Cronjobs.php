<?php

namespace Klxm\Proxy;

use Redaxo\Core\Cronjob\AsCronjob;

/**
 * Cronjob of the proxy (core: console cronjob:run, env var REX_CRONJOBS).
 *
 * @internal
 */
final class Cronjobs
{
    /** Clean up all sources: entries older than their max age, the oldest above the max size, temporary files */
    #[AsCronjob('proxy_cleanup', '30 3 * * *')]
    public static function cleanup(): string
    {
        $d = Proxy::clean();

        return $d['files'] . ' files deleted (' . Format::bytes($d['bytes'], '.', ',') . ')';
    }
}
