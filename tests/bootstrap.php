<?php

/*
 * The tests run without a REDAXO installation: the composer autoloader of the addon (`composer install`) brings the
 * core classes; the paths of the core point to a temporary directory (TestPathProvider), the HTTP client is a mock.
 */

use Klxm\Proxy\Tests\TestPathProvider;
use Redaxo\Core\Filesystem\Path;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

Path::init(new TestPathProvider(sys_get_temp_dir() . '/klxm-proxy-tests-' . getmypid()));
