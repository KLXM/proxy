# AGENTS.md – Regeln für Beiträge (Menschen und KI)

**klxm/proxy** – zentraler Proxy für externe Inhalte in REDAXO 6. Basis-AddOn für andere AddOns (Composer-Abhängigkeit),
geschrieben wie ein Teil des Cores. Entstanden aus redaxo/core#6873 (Empfehlung: gemeinsames Basis-AddOn statt Core).

## Aufbau

- `src/Proxy.php` – öffentliche API: `url`, `endpoint`, `get`, `warm`, `allows`, `hosts`, `stats`, `clean`, `clear`;
  intern `reply()` (Antwort des Endpunkts als `Reply`, testbar) und `send()`.
- `src/AsProxySource.php`, `src/ProxySource.php`, `src/ProxySourceBuilder.php` – Anmeldung einer Quelle;
  `src/ProxyRequest.php` – eigene Anfrage je Adresse; `src/ProxyResult.php` – Antwort für den Server.
- `src/Source.php` (Regeln einer Quelle), `src/Sources.php` (ClassDiscovery + Extension Point), `src/Store.php`
  (Ablage, Aufräumen), `src/Fetcher.php` (HTTP-Client des Cores, Weiterleitungen, Grenzen, Pause, Abstand),
  `src/RateLimit.php` – alles `@internal`.
- `src/Builtin/VideoStills.php` – mitgelieferte Quelle `video`.
- `src/Api/ProxyApi.php` – Endpunkt; `pages/system.proxy.php` – Unterseite von System; `src/Command/`, `src/Cronjobs.php`.
- `tests/` – PHPUnit ohne REDAXO (MockHttpClient, `TestPathProvider`).

## Regeln

- Stil des Cores (REDAXO 6, `Redaxo\PhpCsFixerConfig\Config::redaxo6()`), Backend nur mit Komponenten des Cores, keine
  Inline-Styles oder -Skripte (Backend-CSP).
- Sicherheit zuerst: keine Weiterleitungen auf fremde Hosts, keine aktiven Inhaltstypen (HTML, SVG, XML, Skript), keine
  offenen Endpunkte. Jede Lockerung braucht eine Begründung und einen Test.
- Texte nur über `lang/de_de.lang` und `lang/en_gb.lang`.
- Code-Kommentare und Commits englisch (Conventional Commits), CHANGELOG/README deutsch (README.en.md englisch).
- Tags nie verschieben, Version hochzählen (`1.0.0-beta.N`), Release nur mit Freigabe, Text aus CHANGELOG.
- GitHub-Beschreibung beginnt mit „REDAXO 6 AddOn :: “.

## Prüfen vor dem Commit

- `php -l` (PHP 8.5), `vendor/bin/phpunit -c phpunit.dist.xml`, `vendor/bin/phpstan analyse -c phpstan.dist.neon`.
- In einer Testinstallation: System › Proxy hell und dunkel, `proxy:stats`, ein Abruf über den Endpunkt (MISS, HIT, 304).
