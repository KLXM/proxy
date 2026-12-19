<?php

namespace Klxm\Proxy\Tests;

use Klxm\Proxy\Fetcher;
use Klxm\Proxy\Proxy;
use Klxm\Proxy\ProxyRequest;
use Klxm\Proxy\ProxySourceBuilder;
use Klxm\Proxy\Sources;
use Klxm\Proxy\Storage;
use Klxm\Proxy\Store;
use RuntimeException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;

use const PHP_URL_QUERY;

/**
 * @internal
 */
final class ProxyTest extends ProxyTestCase
{
    private const string TILE = 'https://tiles.example.org/1/2/3.pbf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->source('tiles', static fn (ProxySourceBuilder $s) => $s->allow('https://tiles.example.org/')->ttl(3600));
    }

    public function testUnknownSourceAndServerOnlySourceAnswer404(): void
    {
        $this->source('secret', static fn (ProxySourceBuilder $s) => $s->allow('https://secret.example.org/')->serverOnly());

        self::assertSame(404, Proxy::reply('nope', self::TILE, [])->status);
        self::assertSame(404, Proxy::reply('secret', 'https://secret.example.org/x.json', [])->status);
        self::assertSame([], $this->requests);
    }

    public function testForbiddenUrl(): void
    {
        $reply = Proxy::reply('tiles', 'https://evil.example.com/x.pbf', []);

        self::assertSame(403, $reply->status);
        self::assertSame('no-store', $reply->headers['Cache-Control']);
        self::assertSame([], $this->requests);
    }

    public function testMissThenHitThenNotModified(): void
    {
        $this->responses[] = self::ok('tile-data', 'application/x-protobuf');

        $first = Proxy::reply('tiles', self::TILE, ['REMOTE_ADDR' => '192.0.2.1']);
        self::assertSame(200, $first->status);
        self::assertSame('MISS', $first->headers['X-Proxy-Cache']);
        self::assertSame('application/x-protobuf', $first->headers['Content-Type']);
        self::assertSame('nosniff', $first->headers['X-Content-Type-Options']);
        self::assertStringContainsString('sandbox', $first->headers['Content-Security-Policy']);
        self::assertSame('tile-data', file_get_contents((string) $first->file));

        $second = Proxy::reply('tiles', self::TILE, []);
        self::assertSame('HIT', $second->headers['X-Proxy-Cache']);
        self::assertSame($first->headers['ETag'], $second->headers['ETag']);

        $third = Proxy::reply('tiles', self::TILE, ['HTTP_IF_NONE_MATCH' => 'W/' . $first->headers['ETag']]);
        self::assertSame(304, $third->status);
        self::assertNull($third->file);

        self::assertCount(1, $this->requests);
        self::assertSame('GET', $this->requests[0]['method']);
        self::assertSame(self::TILE, $this->requests[0]['url']);
        self::assertSame(0, $this->requests[0]['options']['max_redirects']);
    }

    public function testExpiredAnswerIsFetchedAgainAndServedStaleOnFailure(): void
    {
        $this->responses[] = self::ok('v1', 'application/x-protobuf');
        Proxy::reply('tiles', self::TILE, []);
        $this->expire(self::TILE);

        $this->responses[] = self::ok('v2', 'application/x-protobuf');
        $reply = Proxy::reply('tiles', self::TILE, []);
        self::assertSame('MISS', $reply->headers['X-Proxy-Cache']);
        self::assertSame('v2', file_get_contents((string) $reply->file));

        $this->expire(self::TILE);
        $this->responses[] = new MockResponse('', ['http_code' => 503]);
        $stale = Proxy::reply('tiles', self::TILE, []);
        self::assertSame(200, $stale->status);
        self::assertSame('STALE', $stale->headers['X-Proxy-Cache']);
        self::assertSame('public, max-age=300', $stale->headers['Cache-Control']);
        self::assertSame('v2', file_get_contents((string) $stale->file));
    }

    public function testUpstreamFailurePausesTheHost(): void
    {
        $this->responses[] = new MockResponse('', ['http_code' => 500]);
        self::assertSame(502, Proxy::reply('tiles', self::TILE, [])->status);
        self::assertTrue(Fetcher::paused('tiles.example.org'));
        self::assertSame(['tiles.example.org'], Fetcher::pausedHosts());

        $reply = Proxy::reply('tiles', 'https://tiles.example.org/other.pbf', []);
        self::assertSame(503, $reply->status);
        self::assertSame((string) Fetcher::PAUSE, $reply->headers['Retry-After']);
        self::assertCount(1, $this->requests);
    }

    public function testTimeoutPausesTheHost(): void
    {
        $this->responses[] = static fn (): MockResponse => throw new TransportException('timeout');
        self::assertSame(502, Proxy::reply('tiles', self::TILE, [])->status);
        self::assertTrue(Fetcher::paused('tiles.example.org'));
    }

    public function testNoPauseWhenTheRequestSaysSo(): void
    {
        $this->source('query', static fn (ProxySourceBuilder $s) => $s->allow('https://query.example.org/')
            ->request(static fn (string $url): ProxyRequest => new ProxyRequest($url, pauseOnFailure: false)));
        $this->responses[] = new MockResponse('', ['http_code' => 504]);

        self::assertSame(502, Proxy::reply('query', 'https://query.example.org/q', [])->status);
        self::assertFalse(Fetcher::paused('query.example.org'));
    }

    public function testNotFoundIsRemembered(): void
    {
        $this->responses[] = new MockResponse('', ['http_code' => 404]);

        self::assertSame(404, Proxy::reply('tiles', self::TILE, [])->status);
        $again = Proxy::reply('tiles', self::TILE, []);
        self::assertSame(404, $again->status);
        self::assertSame('HIT', $again->headers['X-Proxy-Cache']);
        self::assertCount(1, $this->requests);
        self::assertNull(Proxy::get(self::TILE));
    }

    public function testTypeNotAllowed(): void
    {
        $this->responses[] = self::ok('<script>alert(1)</script>', 'text/html; charset=utf-8');
        self::assertSame(502, Proxy::reply('tiles', 'https://tiles.example.org/page', [])->status);

        $this->responses[] = self::ok('<svg onload="alert(1)"/>', 'image/svg+xml');
        self::assertSame(502, Proxy::reply('tiles', 'https://tiles.example.org/icon.svg', [])->status);
        self::assertSame(0, Proxy::stats('tiles')['files']);
    }

    public function testScriptTypeIsServedAsJson(): void
    {
        $this->responses[] = self::ok('{"a":1}', 'text/javascript');
        $reply = Proxy::reply('tiles', 'https://tiles.example.org/data', []);

        self::assertSame('application/json; charset=utf-8', $reply->headers['Content-Type']);
    }

    public function testTypeFromTheExtensionWhenMissing(): void
    {
        $this->responses[] = new MockResponse('pbf', ['http_code' => 200]);
        $reply = Proxy::reply('tiles', self::TILE, []);

        self::assertSame(200, $reply->status);
        self::assertSame('application/x-protobuf', $reply->headers['Content-Type']);
    }

    public function testTooLarge(): void
    {
        $this->source('small', static fn (ProxySourceBuilder $s) => $s->allow('https://small.example.org/')->maxBytes(2048));
        $this->responses[] = self::ok(str_repeat('x', 5000), 'text/plain');

        self::assertSame(502, Proxy::reply('small', 'https://small.example.org/big.txt', [])->status);
        self::assertFalse(Fetcher::paused('small.example.org'));
    }

    public function testRedirectWithinTheSourceIsFollowed(): void
    {
        $this->responses[] = new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => '/4/5/6.pbf']]);
        $this->responses[] = self::ok('moved', 'application/x-protobuf');

        $reply = Proxy::reply('tiles', self::TILE, []);
        self::assertSame(200, $reply->status);
        self::assertSame('https://tiles.example.org/4/5/6.pbf', $this->requests[1]['url']);
    }

    public function testRedirectToAnotherHostIsNotFollowed(): void
    {
        $this->responses[] = new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => 'https://evil.example.com/x']]);

        self::assertSame(502, Proxy::reply('tiles', self::TILE, [])->status);
        self::assertCount(1, $this->requests);
    }

    public function testGzipCopyForCompressibleTypes(): void
    {
        $json = json_encode(array_fill(0, 200, ['name' => 'value']));
        $this->responses[] = self::ok((string) $json, 'application/json');

        $plain = Proxy::reply('tiles', 'https://tiles.example.org/style.json', ['HTTP_ACCEPT_ENCODING' => 'br']);
        self::assertArrayNotHasKey('Content-Encoding', $plain->headers);
        self::assertSame('Accept-Encoding', $plain->headers['Vary']);

        $gz = Proxy::reply('tiles', 'https://tiles.example.org/style.json', ['HTTP_ACCEPT_ENCODING' => 'gzip, deflate, br']);
        self::assertSame('gzip', $gz->headers['Content-Encoding']);
        self::assertSame($json, gzdecode((string) file_get_contents((string) $gz->file)));

        $range = Proxy::reply('tiles', 'https://tiles.example.org/style.json', ['HTTP_ACCEPT_ENCODING' => 'gzip', 'HTTP_RANGE' => 'bytes=0-10']);
        self::assertArrayNotHasKey('Content-Encoding', $range->headers);
        self::assertTrue($range->ranges);
    }

    public function testImagesAreNotCompressed(): void
    {
        $this->responses[] = self::ok(str_repeat('x', 4000), 'image/png');
        $reply = Proxy::reply('tiles', 'https://tiles.example.org/a.png', ['HTTP_ACCEPT_ENCODING' => 'gzip']);

        self::assertArrayNotHasKey('Content-Encoding', $reply->headers);
        self::assertArrayNotHasKey('Vary', $reply->headers);
    }

    public function testRateLimitPerVisitor(): void
    {
        $this->source('limited', static fn (ProxySourceBuilder $s) => $s->allow('https://l.example.org/')->rateLimit(2));
        for ($i = 0; $i < 3; ++$i) {
            $this->responses[] = self::ok('x', 'text/plain');
        }

        self::assertSame(200, Proxy::reply('limited', 'https://l.example.org/1', ['REMOTE_ADDR' => '192.0.2.1'])->status);
        self::assertSame(200, Proxy::reply('limited', 'https://l.example.org/2', ['REMOTE_ADDR' => '192.0.2.1'])->status);
        $blocked = Proxy::reply('limited', 'https://l.example.org/3', ['REMOTE_ADDR' => '192.0.2.1']);
        self::assertSame(429, $blocked->status);
        // answers from the cache do not count
        self::assertSame(200, Proxy::reply('limited', 'https://l.example.org/1', ['REMOTE_ADDR' => '192.0.2.1'])->status);
        // other visitors are not affected
        self::assertSame(200, Proxy::reply('limited', 'https://l.example.org/3', ['REMOTE_ADDR' => '192.0.2.2'])->status);
        self::assertCount(3, $this->requests);
    }

    public function testProcessAndHeadersAndRequest(): void
    {
        $this->source('api', static fn (ProxySourceBuilder $s) => $s->allow('https://api.example.org/')
            ->header('User-Agent', 'Test/1.0')
            ->request(static fn (string $url): ?ProxyRequest => str_contains($url, '/interpreter?')
                ? new ProxyRequest(strtok($url, '?'), 'POST', (string) parse_url($url, PHP_URL_QUERY), ['Content-Type' => 'application/x-www-form-urlencoded'], 25)
                : null)
            ->process(static fn (string $body, string $type, string $url): string => str_replace('upstream', 'processed', $body))
            ->browserCache(static fn (string $url, string $type, int $ttl): string => 'public, max-age=' . $ttl . ', immutable'));
        $this->responses[] = self::ok('{"from":"upstream"}');
        $this->responses[] = self::ok('{"elements":[]}');

        $reply = Proxy::reply('api', 'https://api.example.org/x.json', []);
        self::assertSame('{"from":"processed"}', file_get_contents((string) $reply->file));
        self::assertSame('public, max-age=86400, immutable', $reply->headers['Cache-Control']);
        self::assertContains('User-Agent: Test/1.0', $this->requests[0]['options']['headers']);

        Proxy::reply('api', 'https://api.example.org/interpreter?data=node(1)', []);
        self::assertSame('POST', $this->requests[1]['method']);
        self::assertSame('https://api.example.org/interpreter', $this->requests[1]['url']);
        self::assertSame('data=node(1)', $this->requests[1]['options']['body']);
    }

    public function testMinIntervalBetweenRequestsToAHost(): void
    {
        $this->source('polite', static fn (ProxySourceBuilder $s) => $s->allow('https://p.example.org/')
            ->request(static fn (string $url): ProxyRequest => new ProxyRequest($url, minInterval: 0.3)));
        $this->responses[] = self::ok('{"a":1}');
        $this->responses[] = self::ok('{"a":2}');

        $start = microtime(true);
        Proxy::get('https://p.example.org/1');
        Proxy::get('https://p.example.org/2');
        self::assertGreaterThanOrEqual(0.25, microtime(true) - $start);
        self::assertCount(2, $this->requests);
    }

    public function testFailingProcessKeepsTheAnswer(): void
    {
        $this->source('broken', static fn (ProxySourceBuilder $s) => $s->allow('https://b.example.org/')
            ->process(static fn (): string => throw new RuntimeException('nope')));
        $this->responses[] = self::ok('{"a":1}');

        self::assertSame('{"a":1}', Proxy::get('https://b.example.org/a')?->body());
    }

    public function testGetForTheServer(): void
    {
        $this->source('secret', static fn (ProxySourceBuilder $s) => $s->allow('https://secret.example.org/')->serverOnly());
        $this->responses[] = self::ok('{"ok":true}');

        $result = Proxy::get('https://secret.example.org/a b.json');
        self::assertNotNull($result);
        self::assertSame('secret', $result->source);
        self::assertSame('https://secret.example.org/a%20b.json', $result->url);
        self::assertSame(['ok' => true], $result->json());
        self::assertFalse($result->cached);
        self::assertTrue(Proxy::get('https://secret.example.org/a b.json')?->cached);

        self::assertNull(Proxy::get('https://unknown.example.org/'));
        self::assertNull(Proxy::get('https://secret.example.org/x', 'tiles'));
        self::assertCount(1, $this->requests);
    }

    public function testWarm(): void
    {
        $this->responses[] = self::ok('t', 'application/x-protobuf');

        self::assertSame('fetched', Proxy::warm(self::TILE));
        self::assertSame('cached', Proxy::warm(self::TILE));
        self::assertSame('forbidden', Proxy::warm('https://evil.example.com/'));
        $this->responses[] = new MockResponse('', ['http_code' => 500]);
        self::assertSame('failed', Proxy::warm('https://tiles.example.org/9.pbf'));
        self::assertSame('paused', Proxy::warm('https://tiles.example.org/10.pbf'));
    }

    public function testStorageFolders(): void
    {
        $this->source('kept', static fn (ProxySourceBuilder $s) => $s->allow('https://k.example.org/')->storage(Storage::Data));

        self::assertStringContainsString('/var/data/addons/proxy/kept/', (string) Sources::get('kept')?->directory());
        self::assertStringContainsString('/var/cache/addons/proxy/tiles/', (string) Sources::get('tiles')?->directory());
    }

    public function testStatsCleanAndClear(): void
    {
        $this->source('small', static fn (ProxySourceBuilder $s) => $s->allow('https://s.example.org/')->maxAge(1));
        $this->responses[] = self::ok('one', 'text/plain');
        $this->responses[] = self::ok('two', 'text/plain');
        Proxy::get('https://s.example.org/1');
        Proxy::get('https://s.example.org/2');
        $this->expire('https://s.example.org/1', 'small', 2 * 86400);

        $stats = Proxy::stats('small');
        self::assertSame(2, $stats['files']);
        self::assertGreaterThan(0, $stats['bytes']);

        $deleted = Proxy::clean('small');
        self::assertSame(1, $deleted['files']);
        self::assertSame(1, Proxy::stats('small')['files']);

        self::assertTrue(Proxy::clear('small'));
        self::assertSame(0, Proxy::stats('small')['files']);
        self::assertSame(['files' => 0, 'bytes' => 0, 'oldest' => null, 'newest' => null], Proxy::stats('unknown'));
    }

    public function testSelectDeletesOldestAboveTheSizeLimit(): void
    {
        $now = 1_000_000;
        $entries = [
            ['body' => 'a', 'size' => 400, 'fetched' => $now - 10],
            ['body' => 'b', 'size' => 400, 'fetched' => $now - 30],
            ['body' => 'c', 'size' => 400, 'fetched' => $now - 20],
            ['body' => 'old', 'size' => 10, 'fetched' => $now - 40 * 86400],
        ];

        self::assertSame(['old', 'b'], Store::select($entries, $now, 30, 1000));
        self::assertSame(['old', 'b', 'c'], Store::select($entries, $now, 30, 700));
        self::assertSame(['old'], Store::select($entries, $now, 30, 0));
    }

    public function testEtagMatches(): void
    {
        self::assertTrue(Proxy::etagMatches('"abc"', '"abc"'));
        self::assertTrue(Proxy::etagMatches('W/"abc"', '"abc"'));
        self::assertTrue(Proxy::etagMatches('"x", W/"abc"', '"abc"'));
        self::assertTrue(Proxy::etagMatches('*', '"abc"'));
        self::assertTrue(Proxy::etagMatches('"a,b"', '"a,b"'));
        self::assertFalse(Proxy::etagMatches('"a", "b"', '"a,b"'));
        self::assertFalse(Proxy::etagMatches('', '"abc"'));
        self::assertFalse(Proxy::etagMatches('abc', '"abc"'));
        self::assertFalse(Proxy::etagMatches('"abcd"', '"abc"'));
    }

    public function testAcceptsGzip(): void
    {
        self::assertTrue(Proxy::acceptsGzip('gzip, deflate, br'));
        self::assertTrue(Proxy::acceptsGzip('br;q=1.0, gzip;q=0.8'));
        self::assertFalse(Proxy::acceptsGzip('gzip;q=0'));
        self::assertFalse(Proxy::acceptsGzip('br'));
        self::assertFalse(Proxy::acceptsGzip('x-gzip2'));
    }

    public function testResolveRedirect(): void
    {
        self::assertSame('https://a.example.org/x', Fetcher::resolve('https://a.example.org/b/c', '/x'));
        self::assertSame('https://a.example.org/b/x', Fetcher::resolve('https://a.example.org/b/c', 'x'));
        self::assertSame('https://other.example.org/', Fetcher::resolve('https://a.example.org/', 'https://other.example.org/'));
        self::assertNull(Fetcher::resolve('https://a.example.org/', '//evil.example.com/'));
        self::assertNull(Fetcher::resolve('https://a.example.org/', ''));
    }

    /** Pretend the answer of a URL was fetched $ago seconds ago (and is expired) */
    private function expire(string $url, string $source = 'tiles', int $ago = 7200): void
    {
        $src = Sources::get($source);
        self::assertNotNull($src);
        $file = Store::file($src, $url) . '.json';
        $meta = json_decode((string) file_get_contents($file), true);
        $meta['fetched'] = time() - $ago;
        file_put_contents($file, json_encode($meta));
    }
}
