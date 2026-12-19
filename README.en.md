# Proxy for REDAXO 6

Central proxy for external content: map tiles, fonts, stills, search, APIs. Addons register their **sources**, the
browser of the visitors only talks to the own server. The server fetches from the provider, checks and stores the
answer. The provider never sees the IP address, cookies or referer of the visitors.

[Deutsche Fassung](README.md) · Compatible with [fluid](https://github.com/KLXM/fluid)

## Why a package of its own?

Until now every addon had its own small proxy (maps, video player, consent tool) – with its own allow list, cache and
rules. Security-relevant code existed several times, tested to different degrees. This package puts it in one place;
addons only state *what* they load. Composer brings it along as a dependency.

## What the proxy guarantees

- **Allow list per source:** only addresses starting with a registered prefix are fetched. A prefix without a path
  always ends with `/` (`https://example.org` never allows `https://example.org.evil.com`). User info, control
  characters, backslashes and `..` segments are rejected.
- **Redirects** only to allowed addresses of the same source (at most three).
- **Content types** per source; HTML, SVG, XML and scripts are **never** served (they would run on the own domain).
  Script types of APIs are served as JSON.
- **Size limit** per answer, aborted while downloading.
- **Short timeouts**; a failing provider is paused for 30 seconds instead of blocking PHP processes. An expired copy
  is served if there is one.
- **Limit per visitor:** requests to the provider per (hashed) IP address and 10 minutes; answers from the cache do
  not count. The server never becomes a free tile or API server for others.
- **Response headers:** `ETag`/`304`, sensible `Cache-Control`, gzip for text and vector tiles, ranges, `nosniff` and a
  `Content-Security-Policy` with `sandbox`.
- **Requests with the HTTP client of the core** (`Core::getHttpClient()`), so a proxy server configured there is used.

## Registering a source

A class with the attribute `#[AsProxySource]` implementing `ProxySource`, found by the class discovery of the core.

```php
use Klxm\Proxy\AsProxySource;
use Klxm\Proxy\ProxySource;
use Klxm\Proxy\ProxySourceBuilder;
use Klxm\Proxy\Storage;

#[AsProxySource('tiles', label: 'Map tiles')]
final class TilesSource implements ProxySource
{
    public function configure(ProxySourceBuilder $s): void
    {
        $s->allow('https://tiles.example.org/', 'https://fonts.example.org/glyphs/')
          ->types('application/x-protobuf', 'image/')
          ->ttl(30 * 86400)                   // or fn (string $url): int => …
          ->storage(Storage::Data)            // survives cache:clear
          ->maxSize(500)                      // MB, the oldest entries go first
          ->maxAge(90)                        // days
          ->header('User-Agent', 'MyAddon (+https://example.org/)')
          ->description('Vector tiles for the maps');
    }
}
```

| Method | Default | Meaning |
|---|---|---|
| `allow(...$prefixes)` / `disallow(...)` | – | allowed address prefixes (http/https) |
| `serverOnly()` | off | only `Proxy::get()`, the endpoint answers 404 |
| `ttl(int\|Closure)` | 1 day | lifetime of an answer (at least 60 s), also per address |
| `types(...$types)` | images, JSON, protobuf, fonts, CSS, text | allowed content types, `image/` = all images |
| `maxBytes(int)` | 10 MB | largest single answer |
| `storage(Storage)` | `Cache` | `Cache` (emptied by `cache:clear`) or `Data` (kept) |
| `maxSize(int)` | 500 MB | storage of the source, 0 = unlimited |
| `maxAge(int)` | 30 days | clean up answers not fetched again for so long |
| `missTtl(int)` | 600 s | how long a 404/410/204 of the provider is remembered |
| `rateLimit(int)` | 3000 | requests to the provider per visitor and 10 minutes, 0 = off |
| `header(name, value)` | – | header of every request |
| `request(Closure)` | GET | own request per address: method, body, headers, timeout, interval (`ProxyRequest`) |
| `process(Closure)` | – | change an answer before it is stored (e.g. fix JSON) |
| `browserCache(Closure)` | `public, max-age=` up to 1 day | `Cache-Control` for the browser |
| `label()`, `description()` | – | texts for System › Proxy |

`ProxyRequest` allows e.g. long queries as POST or a minimum interval between two requests to a host (usage policies
such as Nominatim: one request per second, shared by all PHP processes):

```php
->request(fn (string $url): ?ProxyRequest => str_contains($url, 'nominatim')
    ? new ProxyRequest($url, headers: ['Referer' => 'https://example.org/'], timeout: 8, minInterval: 1.0)
    : null)
```

## Usage

```php
use Klxm\Proxy\Proxy;

// browser: address through the endpoint (index.php?rex-api-call=proxy&source=tiles&url=…)
$src = Proxy::url('tiles', 'https://tiles.example.org/1/2/3.pbf');
$base = Proxy::endpoint('tiles');            // for scripts that append "&url=…" themselves

// server: same allow list, cache and limits
$result = Proxy::get('https://api.example.org/search?q=Berlin');   // the source is found by the address
$json = $result?->json();
$body = Proxy::get($url, 'tiles')?->body();
$result->contentType; $result->cached; $result->fresh;               // fresh = false: expired copy

Proxy::warm($url, 'tiles');      // pre-fill: cached | fetched | failed | forbidden | paused
Proxy::allows($url);             // does any source allow the address?
Proxy::hosts();                  // hosts of all sources (e.g. for the privacy policy)
Proxy::stats('tiles'); Proxy::clean('tiles'); Proxy::clear('tiles');
```

### Built-in source `video`

Stills and oEmbed data of YouTube and Vimeo, server only (`i.ytimg.com/vi/`, `www.youtube.com/oembed`,
`vimeo.com/api/oembed.json`, `i.vimeocdn.com/video/`). Video player, consent placeholders and editor share one cache:
every still is fetched once.

## Examples

### Images of another server in a template

Images of a partner or an image database without the visitors' browser asking there. The website's Content Security
Policy then only needs `img-src 'self'`.

```php
#[AsProxySource('partner', label: 'Partner images')]
final class PartnerImages implements ProxySource
{
    public function configure(ProxySourceBuilder $s): void
    {
        $s->allow('https://cdn.example.org/images/')
          ->types('image/jpeg', 'image/png', 'image/webp')
          ->maxBytes(5 * 1024 * 1024)
          ->ttl(7 * 86400);
    }
}
```

```php
<img src="<?= escape(Proxy::url('partner', 'https://cdn.example.org/images/logo.png')) ?>" alt="Partner">
```

### JSON API on the server (e.g. weather)

`serverOnly()`: the endpoint doesn't answer for this source, only PHP code fetches. If the provider fails, the last
answer comes from the cache (`fresh` is `false` then); without one, `get()` returns `null`.

```php
#[AsProxySource('weather', label: 'Weather')]
final class WeatherSource implements ProxySource
{
    public function configure(ProxySourceBuilder $s): void
    {
        $s->serverOnly()
          ->allow('https://api.open-meteo.com/v1/forecast')
          ->types('application/json')
          ->ttl(30 * 60);                       // half an hour
    }
}
```

```php
$data = Proxy::get('https://api.open-meteo.com/v1/forecast?latitude=51.43&longitude=6.77&current=temperature_2m', 'weather')?->json();
echo null !== $data ? round($data['current']['temperature_2m']) . ' °C' : '';
```

### API with a key – the key stays on the server

Headers of the source go with every request but never reach the browser. With `serverOnly()` the endpoint can't be
abused as an open door to the paid API either.

```php
public function configure(ProxySourceBuilder $s): void
{
    $key = (string) MyAddon::instance()->getConfig('api_key');

    $s->serverOnly()
      ->allow('https://api.example.org/v2/')
      ->types('application/json')
      ->header('Authorization', 'Bearer ' . $key)
      ->header('Accept', 'application/json')
      ->rateLimit(0);                            // only the server asks, no limit per visitor needed
}
```

### In the browser with JavaScript

`Proxy::endpoint()` returns the address without `url`; the script appends the target. Only sources without
`serverOnly()`.

```php
<div data-search-endpoint="<?= escape(Proxy::endpoint('geo')) ?>"></div>
```

```js
const base = el.dataset.searchEndpoint;
const res = await fetch(base + '&url=' + encodeURIComponent('https://geo.example.org/search?q=' + encodeURIComponent(q)));
const hits = res.ok ? await res.json() : [];
```

### Lifetime per address

Tiles rarely change, search results more often:

```php
->ttl(static fn (string $url): int => match (true) {
    str_contains($url, '/tiles/') => 30 * 86400,
    str_contains($url, '/search') => 3600,
    default => 86400,
})
```

### Immutable files in the browser

For addresses with a version in the path the browser may keep the answer for a year without asking again:

```php
->browserCache(static fn (string $url, string $type, int $ttl): string => preg_match('~/v\d+(\.\d+)*/~', $url)
    ? 'public, max-age=31536000, immutable'
    : 'public, max-age=' . min($ttl, 86400))
```

### Clean up an answer before it is stored

`process()` gets body, content type and address; the result is stored and served. If the function throws, the
unchanged answer applies.

```php
->process(static function (string $body, string $type, string $url): string {
    if ('application/json' !== $type) {
        return $body;
    }
    $data = json_decode($body, true);
    unset($data['tracking'], $data['analytics']);   // don't pass on what nobody needs

    return (string) json_encode($data);
})
```

### Queries as POST, with a pause or a longer timeout

Long queries don't fit into an address, and some services allow only one request per second. `request()` turns the
address into a request of its own; the cache still applies to the address.

```php
->request(static fn (string $url): ?ProxyRequest => match (true) {
    // Overpass: query in the body instead of the address, may take longer, a timeout doesn't pause the host
    str_starts_with($url, 'https://overpass.example.org/api/interpreter?data=') => new ProxyRequest(
        'https://overpass.example.org/api/interpreter',
        method: 'POST',
        body: 'data=' . rawurlencode(rawurldecode(substr($url, strpos($url, '=') + 1))),
        headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
        timeout: 25,
        pauseOnFailure: false,
    ),
    // geocoder with a usage policy: at most one request per second, across all PHP processes
    str_starts_with($url, 'https://geocoder.example.org/') => new ProxyRequest($url, timeout: 8, minInterval: 1.0),
    default => null,   // normal GET request
})
```

### Excluding parts

```php
$s->allow('https://media.example.org/')
  ->disallow('https://media.example.org/private/', 'https://media.example.org/admin/');
```

### Pre-filling with a cronjob

So important content is there even when the provider fails, and the first request is fast:

```php
use Redaxo\Core\Cronjob\AsCronjob;

#[AsCronjob('partner_warm', '15 4 * * *')]
public static function warm(): void
{
    foreach (Partner::imageUrls() as $url) {
        Proxy::warm($url, 'partner');   // cached | fetched | failed | forbidden | paused
    }
}
```

### Privacy policy

`Proxy::hosts()` lists all hosts the server asks – handy for an always up-to-date paragraph "External services":

```php
foreach (Proxy::hosts() as $host) {
    echo '<li>' . escape($host) . '</li>';
}
```

### Checking

```bash
php bin/console proxy:fetch "https://cdn.example.org/images/logo.png"   # source, type, size, from the cache or fetched
php bin/console proxy:stats
```

On *System › Proxy*, "Check address" shows which source allows an address, without fetching it.

## Changing sources of other addons

Extension point `PROXY_SOURCE` (class `ProxySourceConfig`), the subject is the builder:

```php
use Klxm\Proxy\ExtensionPoint\ProxySourceConfig;
use Redaxo\Core\ExtensionPoint\AsExtension;

#[AsExtension]
public static function proxySource(ProxySourceConfig $ep): void
{
    if ('maps' === $ep->source) {
        $ep->subject->allow('https://tiles.example.org/')->maxSize(2000);
    }
}
```

## Administration: System › Proxy

Admins only. The page lists all sources with access (visitors/server), storage, lifetime, limits, entries, size and
oldest fetch, plus "Clean up" and "Clear" per source and for all. "Check an address" shows which source allows an
address (nothing is fetched). "Allowed addresses" lists all prefixes and content types. Paused providers are shown as a
notice.

## Console and cronjob

```bash
php bin/console proxy:stats                      # sources, entries, size
php bin/console proxy:clean [source] [--all]     # clean up (age, size) or clear with --all
php bin/console proxy:fetch <url> [source]       # fetch an address through the proxy (test)
```

Cronjob `proxy_cleanup` (daily 3:30, `console cronjob:run`, env var `REX_CRONJOBS`) cleans up all sources. The proxy
also cleans a random subfolder now and then.

## Storage

`var/cache/addons/proxy/<source>/` or `var/data/addons/proxy/<source>/`: per address a body (`sha1` of the address)
and next to it `<hash>.json` with address, status, type, time of the fetch, lifetime and ETag. Written atomically
(temporary file + rename).

## License

MIT, © KLXM Crossmedia GmbH
