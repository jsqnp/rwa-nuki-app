# RWA Nuki Control

Eine Web-App für Pfadi-Abteilungen: Leitende öffnen und schliessen ein Nuki-Schloss mit ihrem MiData-Login, direkt vom Handy.

## Was die App kann

- **Öffnen und Schliessen** mit Rückmeldung, ob es geklappt hat
- **Zustand** des Schlosses (offen, geschlossen, blockiert, offline), **Batterie** und **letzte Bedienung**
- **Eigener Verlauf** für jede Person
- **Admin-Bereich** für eine MiData-Gruppe: Log aller Personen, Protokoll des Schlosses (auch von Hand oder am Keypad) und ein Selbsttest
- **Installierbar** auf dem Home-Bildschirm von iPhone und Android, hell und dunkel

Die App braucht keine Datenbank und kein Framework. Sie läuft auf normalem PHP-Webhosting.

## Voraussetzungen

- Webhosting mit HTTPS und PHP 7.4 oder neuer, mit cURL und mbstring
- ein MiData OAuth2 Client mit den Scopes `with_roles` und `groups`
- ein Nuki-Schloss, das mit Nuki Web verbunden ist, und ein API-Token

## Einrichtung

1. `config.example.php` nach `config.php` kopieren und die Platzhalter ersetzen
2. Dateien auf den Webserver laden (siehe [Upload](#upload))
3. Als AL anmelden und unter **Admin, System** schauen, ob überall ein grüner Haken steht

### Nuki-Token

Den Token erstellst du auf [web.nuki.io](https://web.nuki.io) im Menü „API“. Er braucht diese Rechte:

| Recht | Wofür |
|---|---|
| Geräte bedienen (`smartlock.action`) | Öffnen und Schliessen |
| Geräte ansehen (`smartlock.readOnly`) | Zustand und Batterie |
| Aktivitätsprotokolle ansehen (`smartlock.log`) | Letzte Bedienung von Hand, Protokoll im Admin-Bereich |

Fehlt ein Recht, funktioniert der Rest trotzdem. Unter **Admin, System** steht dann, was zu tun ist.
Ändert jemand das Passwort bei Nuki Web, werden alle Tokens ungültig.

### Wer darf was?

`ACCESS_RULES` legt fest, wer das Schloss bedienen darf, `ADMIN_RULES`, wer den Admin-Bereich sieht. Beide sind gleich aufgebaut:

- `name`: frei wählbar
- `layer_group_id`: Nummer der Gruppe in MiData (steht dort in der Adresszeile, z. B. `.../groups/4711`)
- `include_subgroups`: `true`, wenn auch Rollen in Untergruppen zählen
- `allowed_roles`: erlaubte Rollen mit ihrem deutschen Namen; eine leere Liste erlaubt alle Rollen der Gruppe. Das klappt auch, wenn MiData die Namen auf Französisch oder Italienisch liefert (`lib/role-names.php`)

Ohne `ADMIN_RULES` sehen Abteilungsleiter\*in, Abteilungsleiter\*in Stv, Heimverwalter\*in und Materialwart\*in den Admin-Bereich.

Die App merkt sich die Anmeldung 7 Tage lang, prüft die Rollen aber alle 30 Minuten neu. Wer die Rolle verliert, hat also spätestens dann keinen Zugriff mehr. Beides lässt sich in der `config.php` ändern.

## Upload

1. `deploy.conf.example` nach `deploy.conf` kopieren und ausfüllen
2. `./deploy.sh` ausführen (braucht `lftp`)

| Befehl | Was passiert |
|---|---|
| `./deploy.sh` | Sichert den Stand auf dem Server nach `backups/`, zeigt die Änderungen, fragt nach und lädt hoch |
| `./deploy.sh config` | Öffnet die `config.php` vom Server im Editor, prüft sie auf Tippfehler und lädt sie zurück |
| `./deploy.sh schuetzen` | Einmalig: verschiebt Zugangsdaten und Log in einen Ordner ausserhalb der Website, falls das Hosting es erlaubt. In der Website bleibt eine `config.php`, die nur dorthin verweist |
| `./deploy.sh zurueck backups/<ordner>` | Stellt eine Sicherung wieder her |

`config.php` und das Log auf dem Server werden von `./deploy.sh` nie überschrieben.
Siehst du nach dem Upload noch die alte Version, warte eine Minute: Manche Hostings speichern PHP-Dateien kurz zwischen.

Lädst du von Hand hoch: alles ausser `dev/`, `deploy.*`, `backups/` und `config.example.php`. Lösche dabei `lock-control.php` von früheren Versionen, sonst lässt sich das Schloss am Log vorbei bedienen.

## Lokal testen

Benötigt `php-cli`, `php-curl` und `php-mbstring`.

| Befehl | Was passiert |
|---|---|
| `./dev/start.sh` | App auf <http://localhost:8000>, MiData und Schloss simuliert |
| `./dev/start.sh handy` | dasselbe, auch auf dem Handy im gleichen WLAN |
| `./dev/start.sh einrichten` | Echtes Schloss auswählen: fragt nach dem Nuki-Token und speichert ihn in `dev/nuki.local.php` |
| `./dev/start.sh echtes-schloss` | MiData simuliert, **echtes** Schloss |
| `./dev/start.sh echtes-schloss handy` | dasselbe auf dem Handy im gleichen WLAN; das Login verlangt den Code aus dem Terminal |

Auf Port 8001 gibt es ein Test-Pult: Dort schaltest du Störungen ein, z. B. „Motor blockiert“ oder „Batterie fast leer“.

Der Ordner `dev/` gehört nicht auf den Webserver.

## Als App aufs Handy

- **iPhone:** Seite in Safari öffnen, „Teilen“, „Zum Home-Bildschirm“
- **Android:** Seite in Chrome öffnen, Menü, „App installieren“

Die Anleitung steht auch in der App unter **Profil**.

## Log und Datenschutz

Zu jeder Bedienung speichert die App Name, Pfadiname, Zeit und Resultat. Jede Person sieht ihre eigenen Einträge, Admins sehen alle. Nach 365 Tagen werden die Einträge monatsweise gelöscht (`LOG_RETENTION_DAYS`).

Log und Anmeldungen liegen im Ordner `data/`. Er ist vor dem Browser geschützt: durch eine `.htaccess` und dadurch, dass jede Log-Datei beim Aufrufen sofort abbricht. Noch besser liegt er ausserhalb des Webroots: `./deploy.sh schuetzen` erledigt das.

Nuki kennt nur das Nuki-Konto der App, nicht die Person. Im Protokoll des Schlosses ordnet die App die Namen darum über Zeitpunkt und Bedienung zu. Verbindlich ist das Log unter „Personen“.

Steht in der `config.php` ein anderes Schloss, zeigt die App nur dessen Log. Die Einträge des vorherigen bleiben gespeichert.

## Wenn etwas nicht geht

- **Zustand „Unbekannt“ oder fehlende Batterie:** Unter **Admin, System** steht der Grund.
- **„Kein Zugriff“, obwohl die Rolle stimmt:** `DEBUG_ROLES_ENABLED` auf `true` setzen und `debug-roles.php` öffnen. Danach wieder auf `false`.
- **Der Zustand hinkt nach:** Die App fragt Nuki höchstens alle 30 Sekunden, weil Nuki darum bittet. Nach dem Öffnen oder Schliessen fragt sie sofort. Ein Tipp auf „Stand“ aktualisiert.

## Aufbau

```text
index.php            Seite der App (Login, kein Zugriff, App)
api.php              Schnittstelle zwischen Handy und Server
auth.php             anmelden, abmelden
auth/midata/         Rückkehr vom MiData-Login
app.php              Grundgerüst: Einstellungen, Anmeldung
lib/midata.php       Rollen und Regeln
lib/nuki.php         Zustand, Batterie, Öffnen und Schliessen
lib/log.php          Log
lib/storage.php      geschützte Dateiablage
assets/              Aussehen, Verhalten, Schrift, Symbole
manifest.php, sw.js, offline.html   damit sich die Seite wie eine App verhält
debug-roles.php      zeigt die geladenen MiData-Rollen
dev/                 lokal testen
deploy.sh            hochladen
```

Die Farben stehen zuoberst in `assets/app.css`, die Symbole liegen in `assets/icons/`.

## Lizenz

GNU General Public License v3.0. Siehe `LICENSE`.
Die Schrift [Signika](https://github.com/googlefonts/Signika) steht unter der SIL Open Font License. Siehe `assets/fonts/LICENSE-Signika.txt`.
