# Changelog

## 1.0.0-beta.1 – 2026-12-19

Erste Fassung: zentraler Proxy für externe Inhalte, statt eines eigenen Proxys in jedem AddOn.

- **Quellen per Attribut:** `#[AsProxySource('name')]` an einer Klasse mit `ProxySource::configure(ProxySourceBuilder)`
  – erlaubte Adress-Präfixe, Inhaltstypen, Lebensdauer (auch je Adresse), Größengrenzen, Speicherort (Cache oder
  Daten), Begrenzung je Besucher, eigene Anfragen (`ProxyRequest`: POST, Header, Zeitlimit, Mindestabstand je Host),
  Nachbearbeitung und Browser-Cache.
- **Endpunkt** `index.php?rex-api-call=proxy&source=…&url=…`: nur angemeldete Quellen und erlaubte Adressen,
  Weiterleitungen nur innerhalb der Quelle, kein HTML/SVG/XML/Skript, ETag/304, gzip, Bereichsanfragen, Pause bei
  ausgefallenem Anbieter, abgelaufene Kopie statt Fehler.
- **Für den Server:** `Proxy::get()`, `Proxy::warm()` mit derselben Positivliste und demselben Cache; Quellen „nur
  Server“ sind über den Endpunkt nicht erreichbar.
- **Mitgelieferte Quelle `video`:** Vorschaubilder und oEmbed-Daten von YouTube und Vimeo für Video-Player,
  Consent-Platzhalter und Editor (ein gemeinsamer Cache).
- **System › Proxy:** Übersicht aller Quellen mit Größe und Grenzen, Aufräumen und Leeren, Adresse prüfen, erlaubte
  Adressen.
- **Konsole** `proxy:stats`, `proxy:clean`, `proxy:fetch`; **Cronjob** `proxy_cleanup`.
- **Extension Point** `PROXY_SOURCE` (`ProxySourceConfig`): Projekte ergänzen oder ändern Quellen anderer AddOns.
