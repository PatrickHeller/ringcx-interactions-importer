# RingCX Interaktions-Importer

Holt Interaktionsdaten über die RingCX-Integrations-API (`interaction-metadata`, v2) und schreibt sie
idempotent in die MariaDB-Datenbank `ringcx_interactions` (Tabelle `interactions`, Schlüssel `segment_id`).

## Ablauf
- systemd-Timer `ringcx-interactions.timer` startet den Dienst alle 15 Minuten.
- Jeder Lauf fragt ein 30-Minuten-Fenster ab, das 35 Minuten in der Vergangenheit liegt. Die Überlappung
  fängt verspätet verarbeitete Segmente ab. Doppelte Segmente werden per `ON DUPLICATE KEY UPDATE` aktualisiert.
- Rate-Limit der API: max. 9 Requests in 15 min und 3 in 60 s je Sub-Account. Der Importer führt ein lokales Zeitfenster-Budget (`requests.json`) und sendet keine Anfrage ohne Budget. Bei 429 wird nicht wiederholt.
  bis zu dreimal mit wachsender Pause wiederholt.

## Einrichtung
1. Schema: `mysql ringcx_interactions < sql/schema.sql`
2. `config.example.php` nach `config.php` kopieren, `sub_account_id` und DB-Passwort eintragen (`config.php` wird nicht versioniert).
3. Lauf testen: `php bin/import.php`
4. Timer aktivieren: `sudo cp systemd/ringcx-interactions.* /etc/systemd/system/ && sudo systemctl daemon-reload && sudo systemctl enable --now ringcx-interactions.timer`

## Offene Punkte / Risiken
- Account-IDs: Hauptkonto `<HAUPTKONTO-ID>`, Sub-Account `<SUB-ACCOUNT-ID>` (getestet, HTTP 200).
- Der Importer testet bei jedem Lauf den Login. Abgelaufene Tokens werden einmal neu geholt.
- **Geteilter OAuth-Client:** Der Login läuft über denselben RingEX/RingCX-Client wie die Wallboards und SuiteCRM.
  Ein neuer JWT-Login kann dort den Refresh-Token verdrängen (siehe Kommentar in `RingCentralClient.php`).
  Der Importer meldet sich deshalb nur an, wenn das Token abgelaufen ist (Cache in `/var/lib/ringcx-interactions/token.json`).
  Empfehlung: eigene JWT-Anwendung/Credentials für den Importer.
- Der Dienst läuft als root, weil die Zugangsdaten in der Wallboard-Config liegen, die nur `www-data` lesen darf.
- Die bestehende Tabelle `RingCX.interaction` (leer, nur `callid`) wird nicht genutzt.
- Zeitstempel werden in UTC gespeichert.
- Aufbewahrung: Daten sind nur so lange abrufbar, wie das Retention-Fenster des Accounts reicht.

## Historischer Import (Backfill)
`php bin/backfill.php 'YYYY-MM-DD HH:MM' 'YYYY-MM-DD HH:MM' [config.php]`
Arbeitet in 3-Stunden-Fenstern (API-Maximum) und wartet, wenn das Rate-Limit-Budget erschöpft ist. Die Aufbewahrungsdauer des Accounts bestimmt, wie weit zurück Daten existieren.
Abfragen werden mit `includeNonAgentSessions=true` gestellt, damit auch Nicht-Agenten-Sitzungen enthalten sind.
