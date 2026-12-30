#!/usr/bin/env bash
# Lädt die App per FTP oder SFTP auf den Webserver. Sichert vorher den alten Stand.
#
#   ./deploy.sh                           hochladen, beim ersten Mal und bei jeder neuen Version
#   ./deploy.sh zurueck backups/<ordner>  Sicherung wiederherstellen
#
# Hochgeladen werden nur public/ und lib/. Der Ordner privat/ mit Zugangsdaten und Log bleibt unberührt.
set -euo pipefail
cd "$(dirname "$0")"

stop() { echo "ABBRUCH: $1"; exit 1; }

command -v lftp >/dev/null || stop "lftp fehlt. Installieren mit: sudo apt install lftp"
[ -f deploy.conf ] || stop "Zuerst deploy.conf.example nach deploy.conf kopieren und ausfüllen."
. ./deploy.conf
case "$PROTOKOLL" in ftp|sftp) ;; *) stop "PROTOKOLL in deploy.conf muss ftp oder sftp sein." ;; esac

SOURCE=.
if [ "${1:-}" = zurueck ]; then
    SOURCE="${2:-}"
    [ -n "$SOURCE" ] && [ -f "$SOURCE/public/index.php" ] || stop "Bitte den Ordner der Sicherung angeben, z. B. backups/2026-12-27_140000"
elif [ $# -gt 0 ]; then
    stop "Unbekannt: $1 (möglich: zurueck)"
fi

read -rsp "Passwort für $BENUTZER@$SERVER: " LFTP_PASSWORD; echo
export LFTP_PASSWORD
remote() {
    lftp -c "set cmd:fail-exit yes; set net:max-retries 2; set net:timeout 20; set ftp:ssl-force yes; set ftp:ssl-protect-data yes;
open --env-password -u \"$BENUTZER\" \"$PROTOKOLL://$SERVER\"
cd \"$ORDNER\"
$1"
}

# --- Sichern -------------------------------------------------------------------
listing=$(remote "cls -1 --sort=name") || stop "Keine Verbindung, oder den ORDNER aus deploy.conf gibt es nicht."
has() { grep -qx "$1/\?" <<<"$listing"; }
if has index.php && ! has public; then
    stop "In diesem Ordner liegt direkt eine index.php. ORDNER in deploy.conf muss der Ordner sein, in dem public/, lib/ und privat/ liegen."
fi

BACKUP="backups/$(date +%Y-%m-%d_%H%M%S)"
mkdir -p "$BACKUP"
if has public; then
    echo "Sichere den aktuellen Stand nach $BACKUP ..."
    for d in public lib; do if has "$d"; then remote "mirror \"$d\" \"$BACKUP/$d\""; fi; done
else
    echo "Auf dem Server ist die App noch nicht installiert."
fi

# --- Vergleichen ------------------------------------------------------------------
# Zuerst lib/, zuletzt public/index.php: So passt während des Hochladens alles zusammen.
upload=()
while IFS= read -r f; do
    cmp -s "$SOURCE/$f" "$BACKUP/$f" || upload+=("$f")
done < <(cd "$SOURCE" && find lib public -type f ! -path public/index.php | sort; echo public/index.php)

if [ ${#upload[@]} -eq 0 ]; then echo "Alles bereits aktuell."; exit 0; fi
echo "Diese Dateien werden hochgeladen:"; printf '  %s\n' "${upload[@]}"
read -rp "Weiter? (j/n) " answer
[ "$answer" = j ] || { echo "Abgebrochen, nichts geändert."; exit 0; }

# --- Hochladen -------------------------------------------------------------------
commands=""
if ! has privat; then
    commands+="mkdir -f privat"$'\n'"put privat/.htaccess -o privat/.htaccess"$'\n'
fi
while IFS= read -r d; do
    [ -d "$BACKUP/$d" ] || commands+="mkdir -p -f \"$d\""$'\n'
done < <(for f in "${upload[@]}"; do dirname "$f"; done | sort -u)
for f in "${upload[@]}"; do commands+="put \"$SOURCE/$f\" -o \"$f\""$'\n'; done
remote "$commands"

if has public; then
    echo "Fertig. Zurück zum alten Stand: ./deploy.sh zurueck $BACKUP"
else
    echo "Fertig. Lass jetzt im Kundenbereich deines Hostings die Domain auf den Ordner public zeigen und öffne die Seite."
fi
