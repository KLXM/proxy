<?php

namespace Klxm\Proxy\Tests;

use Closure;
use Klxm\Proxy\Fetcher;
use Klxm\Proxy\ProxySource;
use Klxm\Proxy\ProxySourceBuilder;
use Klxm\Proxy\Sources;
use Override;
use PHPUnit\Framework\TestCase;
use Redaxo\Core\Filesystem\Dir;
use Redaxo\Core\Filesystem\Path;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Fresh registry, empty cache and a mock HTTP client that records the requests */
abstract class ProxyTestCase extends TestCase
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    protected array $requests = [];

    /** @var list<MockResponse|Closure(string, string, array<string, mixed>): MockResponse> */
    protected array $responses = [];

    #[Override]
    protected function setUp(): void
    {
        Sources::reset();
        Dir::delete(Path::addonCache('proxy'));
        Dir::delete(Path::addonData('proxy'));
        $this->requests = [];
        $this->responses = [];
        Fetcher::setClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $next = array_shift($this->responses) ?? new MockResponse('', ['http_code' => 500]);

            return $next instanceof Closure ? $next($method, $url, $options) : $next;
        }));
    }

    #[Override]
    protected function tearDown(): void
    {
        Fetcher::setClient(null);
        Sources::reset();
    }

    /** @param Closure(ProxySourceBuilder): mixed $configure */
    protected function source(string $name, Closure $configure): void
    {
        Sources::register($name, new class($configure) implements ProxySource {
            /** @param Closure(ProxySourceBuilder): mixed $configure */
            public function __construct(
                private readonly Closure $configure,
            ) {}

            #[Override]
            public function configure(ProxySourceBuilder $s): void
            {
                ($this->configure)($s);
            }
        });
    }

    /** @param array<string, string|list<string>> $headers */
    protected static function ok(string $body, string $type = 'application/json', array $headers = []): MockResponse
    {
        return new MockResponse($body, ['http_code' => 200, 'response_headers' => ['content-type' => $type] + $headers]);
    }
}
