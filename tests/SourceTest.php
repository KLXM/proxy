<?php

namespace Klxm\Proxy\Tests;

use InvalidArgumentException;
use Klxm\Proxy\ExtensionPoint\ProxySourceConfig;
use Klxm\Proxy\Proxy;
use Klxm\Proxy\ProxySourceBuilder;
use Klxm\Proxy\Source;
use Klxm\Proxy\Sources;
use Klxm\Proxy\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Redaxo\Core\ExtensionPoint\Extension;

/**
 * @internal
 */
final class SourceTest extends ProxyTestCase
{
    public function testNormalizePrefixes(): void
    {
        self::assertSame([
            'https://tiles.example.org/',
            'https://api.example.org/v1/',
            'http://example.net:8080/',
            'https://www.example.org/oembed',
        ], Source::normalizePrefixes([
            'https://Tiles.Example.org',
            ' https://api.example.org/v1/ ',
            'http://example.net:8080',
            'https://www.example.org/oembed',
            '# comment',
            '',
            'ftp://example.org/',
            'https://user:pw@example.org/',
            'https://example.org/?q=1',
            'https://exa mple.org/',
            'javascript:alert(1)',
            'https://tiles.example.org',
            42,
        ]));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function urls(): iterable
    {
        yield 'tile' => ['https://tiles.example.org/planet/1/2/3.pbf', true];
        yield 'query' => ['https://tiles.example.org/styles/x?lang=de', true];
        yield 'other host with prefix as subdomain' => ['https://tiles.example.org.evil.com/x', false];
        yield 'other host' => ['https://evil.com/https://tiles.example.org/', false];
        yield 'http instead of https' => ['http://tiles.example.org/x', false];
        yield 'user info' => ['https://tiles.example.org@evil.com/', false];
        yield 'backslash' => ['https://tiles.example.org\\@evil.com/', false];
        yield 'control character' => ["https://tiles.example.org/\nx", false];
        yield 'space' => ['https://tiles.example.org/a b', false];
        yield 'dot segment' => ['https://api.example.org/v1/../admin', false];
        yield 'encoded dot segment' => ['https://api.example.org/v1/%2e%2e/admin', false];
        yield 'path prefix' => ['https://api.example.org/v1/search', true];
        yield 'outside the path prefix' => ['https://api.example.org/v2/search', false];
        yield 'empty' => ['', false];
        yield 'relative' => ['/index.php', false];
    }

    #[DataProvider('urls')]
    public function testAllows(string $url, bool $allowed): void
    {
        $source = new ProxySourceBuilder()->allow('https://tiles.example.org', 'https://api.example.org/v1/')->build('t', '', Source::ORIGIN_CODE);

        self::assertSame($allowed, $source->allows($url));
    }

    public function testActiveTypesAreNeverAllowed(): void
    {
        $source = new ProxySourceBuilder()->types('image/', 'text/', 'application/')->build('t', '', Source::ORIGIN_CODE);

        self::assertTrue($source->allowsType('image/png'));
        self::assertTrue($source->allowsType('application/json'));
        self::assertFalse($source->allowsType('image/svg+xml'));
        self::assertFalse($source->allowsType('text/html'));
        self::assertFalse($source->allowsType('application/xhtml+xml'));
        self::assertFalse($source->allowsType('text/javascript'));
        self::assertFalse($source->allowsType('application/xml'));
        self::assertFalse($source->allowsType(''));
    }

    public function testDefaults(): void
    {
        $source = new ProxySourceBuilder()->build('t', '', Source::ORIGIN_CODE);

        self::assertSame('t', $source->label);
        self::assertTrue($source->public);
        self::assertSame(Storage::Cache, $source->storage);
        self::assertSame(86400, $source->ttlFor('https://x/'));
        self::assertSame('public, max-age=86400', $source->browserCacheFor('https://x/', 'image/png', 30 * 86400));
        self::assertTrue($source->allowsType('image/png'));
        self::assertFalse($source->allowsType('application/zip'));
        self::assertSame(['GET', 'https://x/'], [$source->requestFor('https://x/')->method, $source->requestFor('https://x/')->url]);
    }

    public function testTtlPerUrlAndMinimum(): void
    {
        $source = new ProxySourceBuilder()->ttl(static fn (string $url): int => str_ends_with($url, '.pbf') ? 30 * 86400 : 5)->build('t', '', Source::ORIGIN_CODE);

        self::assertSame(30 * 86400, $source->ttlFor('https://x/1.pbf'));
        self::assertSame(60, $source->ttlFor('https://x/style'));
    }

    public function testDisallow(): void
    {
        $source = new ProxySourceBuilder()->allow('https://a.example.org/', 'https://b.example.org/')->disallow('https://b.example.org')->build('t', '', Source::ORIGIN_CODE);

        self::assertSame(['https://a.example.org/'], $source->prefixes);
    }

    public function testInvalidAndDuplicateNames(): void
    {
        self::assertTrue(Source::validName('maps'));
        self::assertTrue(Source::validName('video-stills_2'));
        self::assertFalse(Source::validName('Maps'));
        self::assertFalse(Source::validName('../x'));
        self::assertFalse(Source::validName(''));
        self::assertFalse(Source::validName(str_repeat('a', 41)));

        $this->source('dup', static fn (ProxySourceBuilder $s) => $s->allow('https://a.example.org/'));
        $this->expectException(InvalidArgumentException::class);
        $this->source('dup', static fn (ProxySourceBuilder $s) => $s->allow('https://b.example.org/'));
    }

    public function testExtensionPointChangesASource(): void
    {
        Extension::register(ProxySourceConfig::NAME, static function (ProxySourceConfig $ep): void {
            if ('ext' === $ep->source) {
                $ep->subject->allow('https://extra.example.org/')->maxSize(42);
            }
        });
        $this->source('ext', static fn (ProxySourceBuilder $s) => $s->allow('https://a.example.org/'));
        $this->source('other', static fn (ProxySourceBuilder $s) => $s->allow('https://b.example.org/'));

        self::assertSame(['https://a.example.org/', 'https://extra.example.org/'], Sources::get('ext')?->prefixes);
        self::assertSame(42, Sources::get('ext')->maxSize);
        self::assertSame(['https://b.example.org/'], Sources::get('other')?->prefixes);
        self::assertSame('ext', Proxy::sourceFor('https://extra.example.org/x.png'));
        self::assertSame(['a.example.org', 'extra.example.org', 'b.example.org'], array_values(array_unique([...Proxy::hosts('ext'), ...Proxy::hosts()])));
    }

    public function testNormalizeUrl(): void
    {
        self::assertSame('https://tiles.example.org/fonts/Noto%20Sans%20Regular,Noto%20Sans%20Bold/0-255.pbf',
            Proxy::normalizeUrl('https://tiles.example.org/fonts/Noto Sans Regular,Noto Sans Bold/0-255.pbf'));
        self::assertSame('https://x.example.org/a%20b?q=a%20b', Proxy::normalizeUrl('https://x.example.org/a%20b?q=a b'));
        self::assertSame('https://x.example.org/%C3%A4', Proxy::normalizeUrl('https://x.example.org/ä'));
        self::assertSame('', Proxy::normalizeUrl("https://x.example.org/\r\nHost: evil"));
    }
}
