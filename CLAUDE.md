@AGENTS.md

# Orientierung

Einstieg: `src/Proxy.php` (API, Endpunkt), dann `src/ProxySourceBuilder.php` und `src/Fetcher.php`. Vorbild war
`Core\Proxy` von KLXM Studio und der Proxy von klxm/maps. Lokale Testinstallation: REDAXO 6 (redaxo6), Paket per
Composer-Pfad eingebunden; Tests mit PHP 8.5 im Container `redaxo-redaxo6-web`.
