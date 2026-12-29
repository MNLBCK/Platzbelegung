# Platzbelegung

Die Anwendung zeigt Spiele von fussball.de und die Belegung der Spielstätten. Für den konfigurierten Hauptverein ergänzt sie wöchentliche Trainingszeiten aus dem letzten Snapshot.

## Betrieb

- [Produktivseite](https://platzbelegung.sghochx.de/) und [Versionsinformationen](https://platzbelegung.sghochx.de/api/meta)
- Lokaler Webserver mit PHP ab 8.1 über `php -S 127.0.0.1:3210 backend.php`
- CLI mit Python ab 3.10 über `platzbelegung scrape`, `platzbelegung show` und `platzbelegung html`
- Einrichtung und Deployment in der [README](README.md), Datenwege in der [Architektur](ARCHITECTURE.md)

## Änderungen prüfen

- `python3 -m pytest -q` prüft die Python-Anwendung, die API und das Deployment.
- `npm test` führt die JavaScript- und PHP-Tests aus.
- `backend.php` und die CLI nutzen gemeinsam `src/platzbelegung/parse_matchplan.php`. Beide Abrufwege müssen für denselben Zeitraum dieselben Partien liefern.

## Veröffentlichung

`VERSION` führt die Release-Version. Auf `main` erstellt `scripts/release.sh` den Versionscommit, das Tag und das GitHub-Release. `scripts/deploy.sh` überträgt die Webanwendung. Den Snapshot `data/latest.json` für die Trainingsübersicht separat erzeugen, prüfen und übertragen.
