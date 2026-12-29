# Platzbelegung

## Spielpläne

Webserver und Kommandozeile nutzen denselben Parser in [src/platzbelegung/parse_matchplan.php](src/platzbelegung/parse_matchplan.php). Das Skript [parse_matchplan.php](parse_matchplan.php) im Projektverzeichnis ist der Einstieg für direkte CLI-Aufrufe. Das Python-Paket enthält den Parser und benötigt auch nach der Installation PHP.

- Der Abruf über `ajax.club.matchplan` verwendet Vereins-ID, Zeitraum und Spieltyp. Der Standard ist Spieltyp 1. PHP folgt dem Offset von „Mehr laden“ bis zur letzten Seite und entfernt doppelte Spiele. 200 ist die Seitengröße. Ein explizites `max` gilt für alle Seiten zusammen. Ein fehlender oder nicht steigender Folge-Offset führt zum Fehler.
- PHP liest die Spielplantabelle, verwirft spielfreie und abgesagte Spiele und ergänzt fehlende Daten über Spielseiten. Deutsche Anstoßzeiten erhalten den für das jeweilige Datum gültigen Offset für `Europe/Berlin`.
- Eine leere Spielplantabelle liefert eine leere Liste. Fehlt die Tabelle ganz, meldet der Webserver einen Abruffehler und die CLI bricht vor dem Speichern ab.
- Die Platz-ID wird aus dem normalisierten Ortsnamen gebildet. Bei abweichenden Ortsbezeichnungen unterstützen die CLI-Filter auch Namen, Aliasse und reguläre Ausdrücke.

## Webkalender

[public/app.js](public/app.js) lädt Spielpläne je Verein direkt über [backend.php](backend.php). Das Zeitfenster umfasst den Monat, in dem die Ansicht beginnt, und den Folgemonat. Außerhalb dieses Fensters lädt der Browser einen neuen Ausschnitt. Bei Vereinswechseln oder schneller Navigation verwirft er überholte Antworten.

Der Kalender führt identische Partien mehrerer Vereine zusammen. Fehlende Spielpläne werden mit dem Vereinsnamen gemeldet. Die Ergebnisse erfolgreicher Abrufe bleiben sichtbar. Nur vollständige Antworten gelangen für fünf Minuten in den Sitzungsspeicher. Cookies speichern die Auswahl der Vereine und Spielstätten sowie die Ansicht. Eine öffentliche Konfig-ID teilt die Vereinsauswahl.

## Snapshots und Training

[main.py](src/platzbelegung/main.py) ruft den PHP-Parser auf, filtert die Spiele und liest separat die in `clubs` konfigurierten Trainingsseiten mit BeautifulSoup. Wiederkehrende Zeiten bleiben im Snapshot als Wochentage gespeichert. Erst `show` und `html` expandieren sie über den konfigurierten Zeitraum. Die Ausgabe enthält Spiele mit Vorbereitungszeit und Trainingszeiten. Der Webkalender zeigt neben den live geladenen Spielen die Wochenübersicht aus `/api/snapshot`, wenn die Vereins-ID des Hauptvereins ausgewählt ist.

[storage.py](src/platzbelegung/storage.py) schreibt das Archiv und `latest.json` jeweils über eine temporäre Datei im Zielverzeichnis. Die HTTP-Endpunkte `/api/snapshot` und `/api/games` lesen `data/latest.json`. Das Deployment überträgt diese Datei nicht.

Öffentliche Trainingsmeldungen landen in `data/requests/pending/`. Die manuelle Prüfung über [agent_interface.py](src/platzbelegung/agent_interface.py) ist vom Abruf getrennt. Genehmigte Quellen stehen in `data/training_sources.json`. Für den regulären CLI-Abruf werden die gewünschten Vereinsseiten in `config.yaml` gepflegt.

## Betrieb

Die Webanwendung benötigt Schreibrechte für `data/`. Konfigurationsänderungen benötigen zusätzlich Schreibrechte im Verzeichnis von `config.yaml` sowie Python mit PyYAML. Der Server nutzt bevorzugt `.venv/bin/python`. Die [README](README.md) beschreibt Admin-Zugang, Tests und Deployment.
