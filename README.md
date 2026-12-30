# RWA Nuki Control

Eine Web-App für Pfadi-Abteilungen: Leitende öffnen und schliessen ein Nuki-Schloss mit ihrem MiData-Login, direkt vom Handy.

## Was die App kann

- **Öffnen und Schliessen** mit Rückmeldung, ob es geklappt hat
- **Zustand** des Schlosses (offen, geschlossen, blockiert, offline), **Batterie** und **letzte Bedienung**
- **Eigener Verlauf** für jede Person
- **Admin-Bereich** mit dem Log aller Personen, dem Protokoll des Schlosses (auch von Hand oder am Keypad) und allen Einstellungen: berechtigte Gruppen, Admins, Schloss und Name
- **Einrichtung im Browser**, ohne Dateien zu bearbeiten
- **Installierbar** auf dem Home-Bildschirm von iPhone und Android, hell und dunkel

Die App braucht keine Datenbank. Sie läuft auf normalem PHP-Webhosting.

## Was du brauchst

- ein **Webhosting** mit PHP 7.4 oder neuer (mit cURL und mbstring) und SSL-Zertifikat
- eine eigene **Domain oder Subdomain** für die App, z. B. `schloss.meine-abteilung.ch`
- ein **Nuki-Schloss**, das mit Nuki Web verbunden ist
- einen **OAuth-Zugang zur MiData**. Den beantragst du bei der PBS, die Einrichtung zeigt dir, was du angeben musst: [MiData-Dokumentation](https://docu.scout.ch/de/documentation/article-15)

## Installieren

1. **Herunterladen:** Auf GitHub auf „Code“ und „Download ZIP“ klicken und die Datei entpacken.
2. **Hochladen:** Lege auf dem Webserver einen neuen Ordner an, z. B. `schloss`. Lade mit deinem FTP-Programm die drei Ordner `public`, `lib` und `privat` hinein.
3. **Domain einstellen:** Lass im Kundenbereich deines Hostings die Domain auf den Ordner `schloss/public` zeigen und schalte das SSL-Zertifikat ein.
4. **Einrichten:** Öffne die Domain im Browser. Die Seite führt dich durch vier Schritte:
   1. Code eingeben. Er liegt auf dem Webserver in `privat/EINRICHTUNGS-CODE.php`. So kann nur jemand die App einrichten, der Zugang zum Webserver hat.
   2. Zugang zur MiData eintragen.
   3. Mit dem eigenen MiData-Login anmelden.
   4. Berechtigte Gruppen, Admins und Schloss auswählen.

Danach wird der Code gelöscht, und es gilt nur noch das MiData-Login. Ein Standard-Passwort gibt es absichtlich nicht: Der Quellcode ist öffentlich, jeder könnte es nachlesen.

**Nur `public` darf öffentlich sein.** In `privat` liegen Zugangsdaten und Log. Heisst der öffentliche Ordner bei deinem Hosting fix `public_html`, `httpdocs` oder ähnlich, lade den *Inhalt* von `public` dort hinein und `lib` und `privat` **daneben**, nicht hinein.

### Eine neue Version einspielen

Lade `public` und `lib` neu hoch und überschreibe die alten Dateien. Den Ordner `privat` auf dem Server nie löschen oder ersetzen. Siehst du danach noch die alte Version, warte eine Minute: Manche Hostings speichern PHP-Dateien kurz zwischen.

## Einstellungen

Admins finden sie in der App unter **Admin, Einstellungen**.

| Einstellung | Gut zu wissen |
|---|---|
| Wer darf das Schloss bedienen? | Gruppen aus der MiData auswählen und Rollen ankreuzen, auf Wunsch auch für alle Untergruppen |
| Wer ist Admin? | Admins sehen das ganze Log und ändern alle Einstellungen, auch wer das Schloss bedienen darf. Halte die Gruppe klein. Sich selbst aussperren geht nicht |
| Nuki-Schloss | Token hinterlegen und Schloss auswählen. Die App zeigt nur das Log des gewählten Schlosses |
| Name der App | steht auf der Login-Seite und unter dem Symbol auf dem Handy |
| Letzte Änderungen | wer wann welche Einstellung geändert hat |

Änderungen gelten sofort für alle, auch für Personen, die schon angemeldet sind. Wer sich in der MiData nur selbst registriert hat, bekommt nie automatisch Zugriff, auch nicht mit „Alle“.

### Nuki-Token

Den Token erstellst du auf [web.nuki.io](https://web.nuki.io) im Menü „API“. Er braucht nur diese drei Rechte, entferne alle anderen Häkchen. Als Zweck passt „Persönliche Nutzung“.

| Recht | Wofür |
|---|---|
| Geräte anzeigen (`smartlock.readOnly`) | Zustand und Batterie |
| Geräte bedienen (`smartlock.action`) | Öffnen und Schliessen |
| Protokoll ansehen und Benachrichtigungen erhalten (`smartlock.log`) | Letzte Bedienung von Hand, Protokoll im Admin-Bereich |

Ändert jemand das Passwort bei Nuki Web, werden alle Tokens ungültig. Dann braucht es einen neuen.

### Niemand kommt mehr in den Admin-Bereich?

1. Lege auf dem Webserver im Ordner `privat` eine leere Datei mit dem Namen `neu-einrichten.txt` an.
2. Öffne `setup.php` auf deiner Domain. Die App legt einen neuen Code an, und du kannst alles anpassen. Die bisherigen Einstellungen bleiben, und die App läuft für alle anderen weiter.
3. Klicke am Schluss auf „Einrichtung abschliessen“. Vergisst du es, schliesst sie sich nach 24 Stunden von selbst.

### Lieber mit einer Datei?

Alle Einstellungen und zusätzlich die Texte der App lassen sich auch in `privat/config.php` festlegen. Die Vorlage ist `config.example.php`. Was Admins in der App ändern, geht vor diese Datei.

## Sicherheit und Datenschutz

- Anmelden geht nur über die MiData. Die App bleibt 7 Tage angemeldet, prüft die Rollen aber alle 30 Minuten neu. Wer die Rolle verliert, hat spätestens dann keinen Zugriff mehr. Vor jeder Änderung an den Einstellungen prüft sie die Admin-Rolle ganz frisch.
- Nuki-Token und Client Secret bleiben auf dem Server. Die App zeigt sie nie an.
- Zu jeder Bedienung speichert die App Name, Pfadiname, Zeit und Resultat. Jede Person sieht ihre eigenen Einträge, Admins sehen alle. Nach 365 Tagen werden die Einträge monatsweise gelöscht (`LOG_RETENTION_DAYS`).
- Nuki kennt nur das Nuki-Konto der App, nicht die Person. Im Protokoll des Schlosses ordnet die App die Namen darum über Zeitpunkt und Bedienung zu. Verbindlich ist das Log unter „Personen“.

## Als App aufs Handy

- **iPhone:** Seite in Safari öffnen, „Teilen“, „Zum Home-Bildschirm“
- **Android:** Seite in Chrome öffnen, Menü, „App installieren“

Die Anleitung steht auch in der App unter **Profil**.

## Wenn etwas nicht geht

- **Zustand „Unbekannt“ oder fehlende Batterie:** Unter **Admin, Einstellungen** steht bei „Funktioniert alles?“ der Grund.
- **„Kein Zugriff“, obwohl die Rolle stimmt:** In `privat/config.php` die Zeile `define('DEBUG_ROLES_ENABLED', true);` eintragen. Dann zeigt `debug-roles.php` der angemeldeten Person ihre Rollen und die Regeln. Danach wieder auf `false`.
- **Der Zustand hinkt nach:** Die App fragt Nuki höchstens alle 30 Sekunden, weil Nuki darum bittet. Nach dem Öffnen oder Schliessen fragt sie sofort. Ein Tipp auf „Stand“ aktualisiert.
- **Die MiData meldet „Der Weiterleitungs-URI in der Anfrage ist ungültig“:** In der MiData ist eine andere Redirect URI eingetragen, als die App schickt. Gehe in der Einrichtung zurück zu „Jetzt anmelden“ und wähle dort die eingetragene Adresse aus. Ist die Einrichtung schon abgeschlossen, öffne sie zuerst wieder, siehe [Niemand kommt mehr in den Admin-Bereich?](#niemand-kommt-mehr-in-den-admin-bereich)
- **„HTTP 403“ beim Speichern oder Einrichten:** Die Firewall des Webservers hat die Anfrage blockiert, oft heisst sie „ModSecurity“. Bitte den Support deines Hostings, die Domain von der Regel auszunehmen, die anschlägt.
- **„Die Einstellungen der App lassen sich nicht lesen“:** Die Datei `privat/data/settings.php` ist beschädigt. Der vorherige Stand liegt daneben in `settings-vorher.php`: diese Datei in `settings.php` umbenennen.

## Für Fortgeschrittene

### Hochladen mit einem Befehl

`deploy.conf.example` nach `deploy.conf` kopieren und ausfüllen. Braucht `lftp`.

| Befehl | Was passiert |
|---|---|
| `./deploy.sh` | Sichert den Stand auf dem Server nach `backups/`, zeigt die Änderungen, fragt nach und lädt hoch. `privat` bleibt unberührt |
| `./deploy.sh zurueck backups/<ordner>` | Stellt eine Sicherung wieder her |

### Lokal testen

Braucht `php-cli`, `php-curl` und `php-mbstring`.

| Befehl | Was passiert |
|---|---|
| `./dev/start.sh` | App auf <http://localhost:8000>, MiData und Schloss simuliert |
| `./dev/start.sh neu` | frische Installation, zum Ausprobieren der Einrichtung |
| `./dev/start.sh handy` | auch auf dem Handy im gleichen WLAN |
| `./dev/start.sh einrichten` | Echtes Schloss auswählen: fragt nach dem Nuki-Token und speichert ihn in `dev/nuki.local.php` |
| `./dev/start.sh echtes-schloss` | MiData simuliert, **echtes** Schloss |
| `./dev/start.sh echtes-schloss handy` | dasselbe auf dem Handy im gleichen WLAN; das Login verlangt den Code aus dem Terminal |

Auf Port 8001 gibt es ein Test-Pult: Dort schaltest du Störungen ein, z. B. „Motor blockiert“ oder „Batterie fast leer“.

### Aufbau

```text
public/                 nur dieser Ordner ist öffentlich
  index.php             Seite der App (Login, kein Zugriff, App)
  setup.php             Ersteinrichtung
  api.php               Schnittstelle zwischen Browser und Server
  auth.php              anmelden, abmelden
  auth/midata/          Rückkehr vom MiData-Login
  debug-roles.php       zeigt die geladenen MiData-Rollen
  manifest.php, sw.js, offline.html   damit sich die Seite wie eine App verhält
  assets/               Aussehen, Verhalten, Schrift, Symbole
lib/
  app.php               Grundgerüst, Anmeldung
  settings.php          Einstellungen aus dem Admin-Bereich
  setup.php             Regeln der Ersteinrichtung
  midata.php            Gruppen, Rollen, wer was darf
  role-names.php, group-types.php   Rollen und Gruppen der MiData
  nuki.php              Zustand, Batterie, Öffnen und Schliessen, Schloss auswählen
  log.php               Log
  storage.php           geschützte Dateiablage
  page.php              Kopf der Seiten
privat/                 Zugangsdaten, Einstellungen, Log
dev/                    lokal testen, gehört nicht auf den Webserver
deploy.sh               hochladen
```

Die Farben stehen zuoberst in `public/assets/app.css`, die Symbole liegen in `public/assets/icons/`.

## Lizenz

GNU General Public License v3.0. Siehe `LICENSE`.
Die Schrift [Signika](https://github.com/googlefonts/Signika) steht unter der SIL Open Font License. Siehe `public/assets/fonts/LICENSE-Signika.txt`.
