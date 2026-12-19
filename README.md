# Proxy für REDAXO 6

Zentraler Proxy für externe Inhalte: Kartenkacheln, Schriften, Vorschaubilder, Suche, APIs. AddOns melden ihre
**Quellen** an, der Browser der Besucher spricht nur mit dem eigenen Server. Der Server holt beim Anbieter, prüft und
speichert die Antwort. Der Anbieter sieht weder IP-Adresse noch Cookies oder Referer der Besucher.

[English version](README.en.md) · Kompatibel mit [fluid](https://github.com/KLXM/fluid)

## Warum ein eigenes Paket?

Bisher hatte jedes AddOn seinen eigenen kleinen Proxy (Karten, Video-Player, Consent-Tool) – mit eigener Positivliste,
eigenem Cache, eigenen Regeln. Sicherheitsrelevanter Code steckte mehrfach und unterschiedlich gut geprüft im System.
Dieses Paket bündelt das an einer Stelle; AddOns geben nur noch an, *was* sie laden. Über Composer kommt es als
Abhängigkeit automatisch mit.

## Was der Proxy garantiert

- **Positivliste je Quelle:** Abgerufen werden nur Adressen, die mit einem angemeldeten Präfix beginnen. Ein Präfix
  ohne Pfad endet immer mit `/` (`https://example.org` erlaubt nie `https://example.org.evil.com`). Benutzerangaben
  in der Adresse, Steuerzeichen, Backslashes und `..`-Segmente werden abgewiesen.
- **Weiterleitungen** nur auf erlaubte Adressen derselben Quelle (höchstens drei).
- **Inhaltstypen** je Quelle; HTML, SVG, XML und Skripte werden **nie** ausgeliefert (sie würden auf der eigenen Domain
  laufen). Skripttypen von APIs werden als JSON ausgeliefert.
- **Größengrenze** je Antwort, Abbruch schon beim Herunterladen.
- **Kurze Zeitlimits**, ein ausgefallener Anbieter wird 30 Sekunden pausiert, statt PHP-Prozesse zu blockieren. Ist
  eine abgelaufene Kopie vorhanden, wird sie ausgeliefert.
- **Begrenzung je Besucher:** Anfragen an den Anbieter je IP-Adresse (gehasht) und 10 Minuten; Antworten aus dem
  Cache zählen nicht. So wird der Server nicht zum freien Kachel- oder API-Server für andere.
- **Antwort-Header:** `ETag`/`304`, sinnvolles `Cache-Control`, gzip für Text und Vektorkacheln, Bereichsanfragen
  (`Range`), `X-Content-Type-Options: nosniff` und eine `Content-Security-Policy` mit `sandbox`.
- **Anfragen über den HTTP-Client des Cores** (`Core::getHttpClient()`), also auch über einen dort eingestellten
  Proxy-Server.

## Quelle anmelden

Eine Klasse mit dem Attribut `#[AsProxySource]`, die `ProxySource` implementiert. Der Core findet sie über seine
Class-Discovery.

```php
use Klxm\Proxy\AsProxySource;
use Klxm\Proxy\ProxySource;
use Klxm\Proxy\ProxySourceBuilder;
use Klxm\Proxy\Storage;

#[AsProxySource('tiles', label: 'Kartenkacheln')]
final class TilesSource implements ProxySource
{
    public function configure(ProxySourceBuilder $s): void
    {
        $s->allow('https://tiles.example.org/', 'https://fonts.example.org/glyphs/')
          ->types('application/x-protobuf', 'image/')
          ->ttl(30 * 86400)                   // oder fn (string $url): int => …
          ->storage(Storage::Data)            // übersteht cache:clear
          ->maxSize(500)                      // MB, die ältesten Einträge gehen zuerst
          ->maxAge(90)                        // Tage
          ->header('User-Agent', 'MeinAddon (+https://example.org/)')
          ->description('Vektorkacheln für die Karten');
    }
}
```

| Methode | Standard | Bedeutung |
|---|---|---|
| `allow(...$präfixe)` / `disallow(...)` | – | erlaubte Adress-Präfixe (http/https) |
| `serverOnly()` | aus | nur `Proxy::get()`, der Endpunkt antwortet 404 |
| `ttl(int\|Closure)` | 1 Tag | Lebensdauer einer Antwort (mind. 60 s), auch je Adresse |
| `types(...$typen)` | Bilder, JSON, Protobuf, Schriften, CSS, Text | erlaubte Inhaltstypen, `image/` = alle Bilder |
| `maxBytes(int)` | 10 MB | größte einzelne Antwort |
| `storage(Storage)` | `Cache` | `Cache` (leert `cache:clear`) oder `Data` (bleibt) |
| `maxSize(int)` | 500 MB | Speicher der Quelle, 0 = unbegrenzt |
| `maxAge(int)` | 30 Tage | Aufräumen von Antworten, die so lange nicht neu geholt wurden |
| `missTtl(int)` | 600 s | wie lange ein 404/410/204 des Anbieters gemerkt wird |
| `rateLimit(int)` | 3000 | Anfragen an den Anbieter je Besucher und 10 Minuten, 0 = aus |
| `header(name, wert)` | – | Header für jede Anfrage |
| `request(Closure)` | GET | eigene Anfrage je Adresse: Methode, Body, Header, Zeitlimit, Abstand (`ProxyRequest`) |
| `process(Closure)` | – | Antwort vor dem Speichern ändern (z. B. JSON korrigieren) |
| `browserCache(Closure)` | `public, max-age=` bis 1 Tag | `Cache-Control` für den Browser |
| `label()`, `description()` | – | Texte für System › Proxy |

`ProxyRequest` erlaubt zum Beispiel lange Abfragen als POST oder einen Mindestabstand zwischen zwei Anfragen an einen
Host (Nutzungsregeln wie bei Nominatim: eine Anfrage je Sekunde, gilt für alle PHP-Prozesse):

```php
->request(fn (string $url): ?ProxyRequest => str_contains($url, 'nominatim')
    ? new ProxyRequest($url, headers: ['Referer' => 'https://example.org/'], timeout: 8, minInterval: 1.0)
    : null)
```

## Verwenden

```php
use Klxm\Proxy\Proxy;

// Browser: Adresse über den Endpunkt (index.php?rex-api-call=proxy&source=tiles&url=…)
$src = Proxy::url('tiles', 'https://tiles.example.org/1/2/3.pbf');
$base = Proxy::endpoint('tiles');            // für Skripte, die „&url=…“ selbst anhängen

// Server: dieselbe Positivliste, derselbe Cache, dieselben Grenzen
$result = Proxy::get('https://api.example.org/search?q=Berlin');   // Quelle wird über die Adresse gefunden
$json = $result?->json();
$body = Proxy::get($url, 'tiles')?->body();
$result->contentType; $result->cached; $result->fresh;               // fresh = false: abgelaufene Kopie

Proxy::warm($url, 'tiles');      // vorfüllen: cached | fetched | failed | forbidden | paused
Proxy::allows($url);             // erlaubt irgendeine Quelle die Adresse?
Proxy::hosts();                  // Hosts aller Quellen (z. B. für die Datenschutzerklärung)
Proxy::stats('tiles'); Proxy::clean('tiles'); Proxy::clear('tiles');
```

### Mitgelieferte Quelle `video`

Vorschaubilder und oEmbed-Daten von YouTube und Vimeo, nur für den Server (`i.ytimg.com/vi/`,
`www.youtube.com/oembed`, `vimeo.com/api/oembed.json`, `i.vimeocdn.com/video/`). Video-Player, Consent-Platzhalter und
Editor teilen sich so einen Cache: Jedes Bild wird einmal geholt.

## Beispiele

### Bilder eines anderen Servers im Template

Bilder eines Partners oder einer Bilddatenbank, ohne dass der Browser der Besucher dort anfragt. Die Content Security
Policy der Website braucht dann nur `img-src 'self'`.

```php
#[AsProxySource('partner', label: 'Bilder des Partners')]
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

### JSON-API auf dem Server (z. B. Wetter)

`serverOnly()`: Der Endpunkt antwortet für diese Quelle nicht, abgerufen wird nur im PHP-Code. Fällt der Anbieter aus,
kommt die letzte Antwort aus dem Cache (`fresh` ist dann `false`); gibt es keine, liefert `get()` `null`.

```php
#[AsProxySource('weather', label: 'Wetter')]
final class WeatherSource implements ProxySource
{
    public function configure(ProxySourceBuilder $s): void
    {
        $s->serverOnly()
          ->allow('https://api.open-meteo.com/v1/forecast')
          ->types('application/json')
          ->ttl(30 * 60);                       // eine halbe Stunde
    }
}
```

```php
$data = Proxy::get('https://api.open-meteo.com/v1/forecast?latitude=51.43&longitude=6.77&current=temperature_2m', 'weather')?->json();
echo null !== $data ? round($data['current']['temperature_2m']) . ' °C' : '';
```

### API mit Schlüssel – der Schlüssel bleibt auf dem Server

Header der Quelle gehen bei jeder Anfrage mit, erscheinen aber nie im Browser. Mit `serverOnly()` lässt sich der
Endpunkt auch nicht als offener Zugang zur bezahlten API missbrauchen.

```php
public function configure(ProxySourceBuilder $s): void
{
    $key = (string) MyAddon::instance()->getConfig('api_key');

    $s->serverOnly()
      ->allow('https://api.example.org/v2/')
      ->types('application/json')
      ->header('Authorization', 'Bearer ' . $key)
      ->header('Accept', 'application/json')
      ->rateLimit(0);                            // nur der Server fragt, keine Grenze je Besucher nötig
}
```

### Im Browser per JavaScript

`Proxy::endpoint()` liefert die Adresse ohne `url`; das Skript hängt die Zieladresse an. Nur Quellen ohne
`serverOnly()`.

```php
<div data-search-endpoint="<?= escape(Proxy::endpoint('geo')) ?>"></div>
```

```js
const base = el.dataset.searchEndpoint;
const res = await fetch(base + '&url=' + encodeURIComponent('https://geo.example.org/search?q=' + encodeURIComponent(q)));
const hits = res.ok ? await res.json() : [];
```

### Lebensdauer je Adresse

Kacheln ändern sich selten, Suchergebnisse öfter:

```php
->ttl(static fn (string $url): int => match (true) {
    str_contains($url, '/tiles/') => 30 * 86400,
    str_contains($url, '/search') => 3600,
    default => 86400,
})
```

### Unveränderliche Dateien im Browser

Für Adressen mit Version im Pfad darf der Browser die Antwort ein Jahr behalten, ohne nachzufragen:

```php
->browserCache(static fn (string $url, string $type, int $ttl): string => preg_match('~/v\d+(\.\d+)*/~', $url)
    ? 'public, max-age=31536000, immutable'
    : 'public, max-age=' . min($ttl, 86400))
```

### Antwort vor dem Speichern bereinigen

`process()` bekommt Body, Inhaltstyp und Adresse; das Ergebnis wird gespeichert und ausgeliefert. Wirft die Funktion
einen Fehler, gilt die unveränderte Antwort.

```php
->process(static function (string $body, string $type, string $url): string {
    if ('application/json' !== $type) {
        return $body;
    }
    $data = json_decode($body, true);
    unset($data['tracking'], $data['analytics']);   // nichts weitergeben, was niemand braucht

    return (string) json_encode($data);
})
```

### Abfragen als POST, mit Abstand oder längerem Zeitlimit

Lange Abfragen passen nicht in eine Adresse, und manche Dienste erlauben nur eine Anfrage je Sekunde. Mit `request()`
wird aus der Adresse eine eigene Anfrage; der Cache gilt weiter für die Adresse.

```php
->request(static fn (string $url): ?ProxyRequest => match (true) {
    // Overpass: Abfrage im Body statt in der Adresse, darf länger dauern, ein Zeitlimit pausiert den Host nicht
    str_starts_with($url, 'https://overpass.example.org/api/interpreter?data=') => new ProxyRequest(
        'https://overpass.example.org/api/interpreter',
        method: 'POST',
        body: 'data=' . rawurlencode(rawurldecode(substr($url, strpos($url, '=') + 1))),
        headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
        timeout: 25,
        pauseOnFailure: false,
    ),
    // Geocoder mit Nutzungsregeln: höchstens eine Anfrage je Sekunde, über alle PHP-Prozesse
    str_starts_with($url, 'https://geocoder.example.org/') => new ProxyRequest($url, timeout: 8, minInterval: 1.0),
    default => null,   // normale GET-Anfrage
})
```

### Bereiche ausnehmen

```php
$s->allow('https://media.example.org/')
  ->disallow('https://media.example.org/private/', 'https://media.example.org/admin/');
```

### Vorfüllen per Cronjob

Damit wichtige Inhalte auch bei einem Ausfall des Anbieters da sind und die erste Anfrage schnell ist:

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

### Datenschutzerklärung

`Proxy::hosts()` nennt alle Hosts, die der Server abfragt – nützlich für einen automatisch aktuellen Absatz
„Externe Dienste“:

```php
foreach (Proxy::hosts() as $host) {
    echo '<li>' . escape($host) . '</li>';
}
```

### Prüfen

```bash
php bin/console proxy:fetch "https://cdn.example.org/images/logo.png"   # Quelle, Typ, Größe, aus dem Cache oder neu
php bin/console proxy:stats
```

Auf *System › Proxy* zeigt „Adresse prüfen“, welche Quelle eine Adresse erlaubt, ohne sie abzurufen.

## Quellen anderer AddOns anpassen

Extension Point `PROXY_SOURCE` (Klasse `ProxySourceConfig`), Subject ist der Builder:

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

## Verwaltung: System › Proxy

Nur für Admins. Die Seite zeigt alle Quellen mit Abruf (Besucher/Server), Speicherort, Lebensdauer, Grenzen,
Einträgen, Größe und ältestem Abruf, dazu „Aufräumen“ und „Leeren“ je Quelle und für alle. Unter „Adresse prüfen“
steht, welche Quelle eine Adresse erlaubt (es wird nichts abgerufen). Unter „Erlaubte Adressen“ stehen alle Präfixe
und Inhaltstypen. Gerade pausierte Anbieter erscheinen als Hinweis.

## Konsole und Cronjob

```bash
php bin/console proxy:stats                      # Quellen, Einträge, Größe
php bin/console proxy:clean [quelle] [--all]     # aufräumen (Alter, Größe) oder mit --all leeren
php bin/console proxy:fetch <url> [quelle]       # Adresse über den Proxy holen (Test)
```

Cronjob `proxy_cleanup` (täglich 3:30 Uhr, `console cronjob:run`, Umgebungsvariable `REX_CRONJOBS`) räumt alle Quellen
auf. Zusätzlich räumt der Proxy nebenbei einen zufälligen Unterordner auf.

## Ablage

`var/cache/addons/proxy/<quelle>/` bzw. `var/data/addons/proxy/<quelle>/`: je Adresse ein Body (`sha1` der Adresse)
und daneben `<hash>.json` mit Adresse, Status, Typ, Abrufzeit, Lebensdauer und ETag. Geschrieben wird atomar (temporäre
Datei + Umbenennen).

## Lizenz

MIT, © KLXM Crossmedia GmbH
