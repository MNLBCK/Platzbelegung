# Platzbelegung

Durchsucht online Quellen (vorrangig fussball.de) nach Spielen auf einem oder mehreren bestimmten Sportplätzen und stellt die Platzbelegung übersichtlich dar.

## Datenquellen und Architektur

Der Webkalender lädt Spielpläne direkt von fussball.de. Die CLI erzeugt separat Snapshots und eine offline lesbare HTML-Seite mit Spielen und Trainingszeiten. Beide nutzen den [PHP-Spielplanparser](src/platzbelegung/parse_matchplan.php). Der [Architekturüberblick](ARCHITECTURE.md) beschreibt die Datenwege, Zeitgrenzen und Trainingsmeldungen.

## Voraussetzungen

- Python 3.10 oder neuer
- PHP 8.1 oder neuer mit DOM, mbstring und aktiviertem `allow_url_fopen` für HTTPS-Abrufe

## Python-Installation

```bash
# Abhängigkeiten installieren (im Editable-Modus mit Dev-Extras)
pip install -e ".[dev]"
```

## Konfiguration

Alle Einstellungen werden in `config.yaml` im Repo-Root verwaltet.

### Wichtige Felder

```yaml
club:
  id: "00ES8GNAVO00000PVV0AG08LVUPGND5I"   # Vereins-ID aus fussball.de-URL
  name: "SKV Hochberg"

season: "2627"   # Metadaten im Snapshot. date_range steuert den Abruf.

venues:           # Zu überwachende Sportstätten
  - id: "BEISPIEL_ID"
    name: "Kunstrasenplatz"

date_range:
  mode: "auto"    # oder "manual" mit start/end

scraper:
  preparation_buffer_minutes: 15   # Puffer vor Anpfiff
  game_durations:
    Herren: 90
    "A-Junioren": 70
    # …

output:
  data_dir: "data"
  html_file: "data/latest.html"
```

Die Platz-ID steht in `venueId` im Spielplan. `platzbelegung scrape --debug-raw-matchplan` zeigt alle Namen und IDs vor der Filterung. Exakte Namen, `aliases` und reguläre Ausdrücke in `name_patterns` sind ebenfalls möglich. Eine leere Liste `venues: []` übernimmt alle Spielstätten.

Bei `date_range.mode: manual` sind `start` und `end` im Format `YYYY-MM-DD` erforderlich. Im Automatikmodus reicht der Zeitraum vom Monatsanfang bis zum Ende des Monats, in dem das Datum in drei Wochen liegt. CLI und Browser laden alle Folgeseiten mit jeweils bis zu 200 Einträgen. Der optionale Parameter `max` begrenzt die Gesamtzahl der Spiele.

## Lokaler Workflow

```bash
# 1. Daten scrapen und Snapshot speichern
#    Verwendet primär club matchplan API, filtert nach konfigurierten Sportstätten
platzbelegung scrape

# 2a. Platzbelegung im Terminal anzeigen
platzbelegung show

# 2b. Statische HTML-Datei generieren (offline-fähig)
platzbelegung html
# → data/latest.html

# Eigene HTML-Ausgabedatei
platzbelegung html --output /tmp/belegung.html
```

## Web-Server (PHP)

Für die Vereinssuche und den Live-Kalender genügt der PHP-Server. Die Snapshot-Endpunkte lesen zusätzlich `data/latest.json`. Ist der dort hinterlegte Hauptverein ausgewählt, zeigt der Kalender dessen wöchentliche Trainingszeiten mit Quellen und Abrufdatum. Die SKV-Mannschaftsseiten geben keinen konkreten Platz an.

```bash
php -S 127.0.0.1:3210 backend.php
# → http://127.0.0.1:3210
```

### API-Endpunkte

| Endpunkt | Beschreibung |
|---|---|
| `GET /` | Web-UI (public/index.html) |
| `GET /admin` | Passwortgeschützte Admin-Webseite (Statistik, Konfiguration) |
| `GET /api/snapshot` | Vollständiger aktuellster Snapshot (JSON) |
| `GET /api/games?venueId=ID` | Spiele einer oder mehrerer Sportstätten |
| `GET /api/search?q=Name` | Sportstätten auf fussball.de suchen |
| `GET /api/admin/club-parse-stats` | Anonyme Nutzungsstatistik pro Verein (sortiert nach Parse-Anzahl) |
| `GET /api/admin/config` | Vollständige bestehende `config.yaml` (passwortgeschützt) |
| `GET /api/admin/dashboard` | Kombinierte Admin-Daten (Statistik, Konfiguration) |
| `GET /api/search/clubs?q=Name` | Verein suchen |
| `GET /api/club-matchplan?id=ID&dateFrom=YYYY-MM-DD&dateTo=YYYY-MM-DD` | Live-Spielplan |
| `POST /api/shared-config` | Vereinsauswahl unter neuer ID speichern. Bei belegter ID antwortet der Server mit HTTP 409. |
| `GET /api/shared-config?id=ID` | Vereinsauswahl laden |
| `POST /api/requests/submit` | Training zur manuellen Prüfung melden |
| `GET /api/demo` | Demo-Daten (kein Snapshot erforderlich) |

Für alle `/api/admin/`-Routen sowie `PUT /api/config/club` und `PUT /api/config/venues` ist der Header `X-Admin-Password` erforderlich. Die Admin-Seite kodiert den Wert mit `encodeURIComponent`. Passwortparameter in der URL werden ignoriert. Für die YAML-Routen muss Python mit PyYAML verfügbar sein.

Das Passwort wird außerhalb von Git gesetzt.

- entweder über Umgebungsvariable `PLATZBELEGUNG_STATS_PASSWORD`
- oder über eine lokale Datei `.stats_password` im Repo-Root (eine Zeile mit dem Passwort)

### Deployment

#### Variante A: eigener Server / VPS

Für ein Hosting auf einem Webserver (z.B. VPS, Render, Railway, Fly.io):
1. Repo deployen
2. Sicherstellen, dass `data/latest.json` vorhanden ist (z.B. per Cronjob via Python-Scraper) oder den Scraper separat deployen
3. `php -S 0.0.0.0:3210 backend.php` starten (oder äquivalent via Prozessmanager)

#### Variante B: Shared Hosting / Webspace mit FTP-Upload

Für klassisches Webhosting ohne dauerhaft laufende Python- oder Node-Prozesse kann die Anwendung ebenfalls betrieben werden. Der typische Ablauf ist:

1. **Projekt lokal vorbereiten**
   - Python-Abhängigkeiten lokal installieren
   - `config.yaml` mit Vereins-ID, Saison und Sportstätten pflegen
   - Snapshot lokal erzeugen:

   ```bash
   platzbelegung scrape
   ```

   Dadurch entsteht insbesondere `data/latest.json`.

2. **Dateien auf den Server hochladen**
   - per **FTP/SFTP** in das Zielverzeichnis der Domain oder Subdomain hochladen, z.B. `platzbelegung.sghochx.de`
   - mindestens diese Dateien/Ordner werden benötigt:
     - `backend.php` und `src/platzbelegung/parse_matchplan.php`
     - `public/`
     - `data/latest.json` für die Snapshot-Endpunkte
     - optional `data/latest.html`
     - `config.yaml` (nur nötig, wenn die Web-UI Konfigurationen lesen/ändern soll)

3. **Anfragen an `backend.php` leiten**
   - Auf Apache mit aktivem `mod_rewrite` die mitgelieferte `.htaccess` im Projektverzeichnis verwenden. Nur Dateien unter `public/` dürfen direkt ausgeliefert werden.
   - Vor Freigabe prüfen, dass Konfigurationsdateien, Passwörter und Dateien unter `data/` nicht direkt abrufbar sind.

4. **PHP aktivieren**
   - erforderlich ist PHP **8.1 oder neuer**
   - `backend.php` muss im Zielsystem ausgeführt werden können

5. **Snapshot regelmäßig aktualisieren**
   - auf einfachem Shared Hosting läuft der Python-Scraper oft **nicht dauerhaft direkt auf dem Server**
   - daher gibt es zwei praxistaugliche Wege:
     - **lokal oder auf einem anderen Host scrapen** und anschließend `data/latest.json` per FTP/SFTP hochladen
     - falls beim Hoster Python + Cronjobs verfügbar sind, den Scraper direkt dort per Cron ausführen

#### Beispiel: lokale Aktualisierung + FTP-Upload

Ein typischer manueller Release-/Update-Ablauf sieht so aus:

```bash
# lokal neue Daten holen
platzbelegung scrape

# danach die erzeugte Datei hochladen
# hochzuladen ist mindestens: data/latest.json
```

Wenn der Hoster kein SSH anbietet, genügt bereits ein FTP-Client wie FileZilla, Cyberduck oder das Deployment-Tool des Providers.

#### Release per Skript

Für versionierte Releases gibt es zusätzlich ein Release-Skript. Es synchronisiert die relevanten Versionsdateien, erstellt Commit + Tag, pusht beides und legt anschließend ein GitHub Release mit automatisch generierten Notes an. Releases sind dabei nur auf dem Branch `main` erlaubt.

```bash
bash scripts/release.sh v0.1.71
```

Das Skript aktualisiert dabei:

- `VERSION`
- `pyproject.toml`
- `package.json`
- `package-lock.json`
- statische Fallback-Version in `public/index.html`

Versionen und Build-Metadaten folgen dabei einer klaren Quelle:

- `VERSION` ist die führende Release-Quelle (Tag-Format, z. B. `v0.2.2`).
- `pyproject.toml` und `package.json` leiten daraus die Paketversion ohne `v` ab.
- `BUILD_META.json` wird beim Deploy aus `VERSION` plus Git-Status abgeleitet (`displayVersion`, `releaseVersion`, Commit-/Datei-Deltas).
- `backend.php` liest bevorzugt `BUILD_META.json` und fällt ohne Build-Metadaten auf `VERSION` zurück.

#### Empfohlene Struktur auf dem Server

Beispiel für eine Subdomain wie `platzbelegung.sghochx.de`:

```text
/home/<user>/platzbelegung/
├── backend.php
├── src/platzbelegung/parse_matchplan.php
├── config.yaml
├── data/
│   └── latest.json
└── public/
    ├── index.html
    ├── app.js
    └── style.css
```

#### Wichtiger Hinweis zu Shared Hosting

Der Live-Kalender benötigt ausgehende HTTPS-Verbindungen zu fussball.de. Snapshots lassen sich unabhängig davon lokal erzeugen und separat hochladen.

#### Deploy per Skript (empfohlen)

Im Repo liegt ein Deploy-Skript, das die nötigen Dateien automatisch hochlädt, ohne echte Zugangsdaten ins Git zu legen.

1. Beispielkonfiguration kopieren:

```bash
cp deploy.example.env .deploy.local.env
```

2. `.deploy.local.env` lokal mit den echten Zugangsdaten füllen.

3. Deploy starten:

```bash
bash scripts/deploy.sh
```

Optional mit anderer Konfigurationsdatei:

```bash
bash scripts/deploy.sh /pfad/zu/meiner.deploy.env
```

#### Was das Skript macht

- lädt `public/`, `backend.php`, `src/platzbelegung/parse_matchplan.php` und Build-Metadaten hoch
- lädt optional zusätzlich `config.yaml`, `.htaccess` und `data/latest.html` hoch
- überträgt `.stats_password` nur bei `UPLOAD_STATS_PASSWORD=1` über FTPS, SFTP oder rsync
- unterstützt `ftp`, `ftps`, `sftp` und `rsync`

Hinweis: `data/latest.json` wird bewusst nicht mehr durch das Deploy-Skript erzeugt oder hochgeladen, weil das Scraping separat (z. B. via MSZ) gemanagt wird.

#### Wichtige Dateien für das Skript

- `scripts/release.sh` → Release-Logik für Version, Tag und GitHub Release
- `scripts/deploy.sh` → Deploy-Logik
- `deploy.example.env` → commitbare Vorlage ohne echte Zugangsdaten
- `.deploy.local.env` → lokale Datei mit echten Zugangsdaten, wird nicht committed
- `.htaccess` → leitet Requests an `backend.php` weiter, damit `/` und `/api/...` auf klassischem Hosting funktionieren

## Tests

```bash
# Python und HTTP-Integration mit isoliertem PHP-Server
python -m pytest -q

# Kalenderlogik und PHP-Parser, ohne externe Netzwerkzugriffe
npm test
```

## Snapshot-Format

`data/latest.json` hat folgendes Format:

```json
{
  "generated_at": "2026-03-30T10:00:00Z",
  "config": {
    "club_id": "00ES8GNAVO00000PVV0AG08LVUPGND5I",
    "club_name": "SKV Hochberg",
    "season": "2627",
    "venues": ["VENUE_ID"]
  },
  "games": [
    {
      "venueId": "VENUE_ID",
      "venueName": "Kunstrasenplatz",
      "date": "28.03.2026",
      "time": "14:00",
      "homeTeam": "SKV Hochberg – Herren",
      "guestTeam": "FC Muster",
      "competition": "Kreisliga A",
      "startDate": "2026-03-28T14:00:00",
      "scrapedAt": "2026-03-30T10:00:00Z"
    }
  ]
}
```

## Hinweise

- Die App scrapt fussball.de; Änderungen im Layout können das Scraping beeinflussen.
- Beachte die Nutzungsbedingungen von fussball.de.
- `data/` ist gitignoriert – Snapshots werden lokal gespeichert.
