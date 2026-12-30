#!/usr/bin/env bash
# Lädt die App auf den Webserver. Sichert vorher den alten Stand.
#
#   ./deploy.sh                           neue Version hochladen
#   ./deploy.sh config                    config.php auf dem Server bearbeiten
#   ./deploy.sh schuetzen                 Zugangsdaten und Log aus dem Website-Ordner holen (einmalig)
#   ./deploy.sh zurueck backups/<ordner>  Sicherung wiederherstellen
set -euo pipefail
cd "$(dirname "$0")"

# Diese Dateien gehören auf den Webserver. index.php kommt zuletzt.
FILES=(
    lib/storage.php lib/log.php lib/midata.php lib/nuki.php
    assets/app.css assets/app.js
    assets/fonts/signika.woff2 assets/fonts/LICENSE-Signika.txt
    assets/icons/favicon.svg assets/icons/apple-touch-icon.png
    assets/icons/icon-192.png assets/icons/icon-512.png assets/icons/icon-maskable-512.png
    offline.html sw.js manifest.php
    app.php api.php auth.php auth/midata/index.php debug-roles.php index.php
)
# Diese Dateien gab es in früheren Versionen. Sie würden am neuen Log vorbei funktionieren.
OBSOLETE=(lock-control.php)

stop() { echo "ABBRUCH: $1"; exit 1; }

command -v lftp >/dev/null || stop "lftp fehlt. Installieren mit: sudo apt install lftp"
[ -f deploy.conf ] || stop "Zuerst deploy.conf.example nach deploy.conf kopieren und ausfüllen."
. ./deploy.conf
case "$PROTOKOLL" in ftp|sftp) ;; *) stop "PROTOKOLL in deploy.conf muss ftp oder sftp sein." ;; esac

MODE="${1:-hochladen}"
SOURCE=.
case "$MODE" in
    hochladen)
        for f in "${FILES[@]}"; do [ -f "$f" ] || stop "Diese Datei fehlt im Projekt: $f"; done ;;
    config|schuetzen) ;;
    zurueck)
        SOURCE="${2:-}"
        [ -n "$SOURCE" ] && [ -f "$SOURCE/index.php" ] || stop "Bitte den Ordner der Sicherung angeben, z. B. backups/2026-12-27_140000" ;;
    *) stop "Unbekannt: $MODE (möglich: config, schuetzen, zurueck)" ;;
esac

read -rsp "Passwort für $BENUTZER@$SERVER: " LFTP_PASSWORD; echo
export LFTP_PASSWORD
remote() {
    lftp -c "set cmd:fail-exit yes; set net:max-retries 2; set net:timeout 20; set ftp:ssl-force yes; set ftp:ssl-protect-data yes;
open --env-password -u \"$BENUTZER\" \"$PROTOKOLL://$SERVER\"
cd \"$ORDNER\"
$1"
}

umask 077 # Sicherungen enthalten Zugangsdaten: nur für dich lesbar
BACKUP="backups/$(date +%Y-%m-%d_%H%M%S)"
mkdir -p "$BACKUP"

# Holt die config.php. Verweist sie auf einen privaten Ordner, die richtige von dort.
PRIVATE=""
CONFIG=config.php
get_config() {
    [ -f "$BACKUP/config.php" ] || remote "get config.php -o \"$BACKUP/config.php\""
    PRIVATE=$(sed -n 's#^// PRIVAT: ##p' "$BACKUP/config.php" | head -1)
    if [ -n "$PRIVATE" ]; then
        CONFIG="$PRIVATE/config.php"
        mv "$BACKUP/config.php" "$BACKUP/config.verweis.php"
        remote "get \"$CONFIG\" -o \"$BACKUP/config.php\""
    fi
}

# --- config.php bearbeiten ---------------------------------------------------
if [ "$MODE" = config ]; then
    get_config
    cp "$BACKUP/config.php" "$BACKUP/config.neu.php"
    while true; do
        ${EDITOR:-nano} "$BACKUP/config.neu.php"
        command -v php >/dev/null || break
        php -l "$BACKUP/config.neu.php" >/dev/null 2>&1 && break
        php -l "$BACKUP/config.neu.php" 2>&1 | grep -m1 "error" || true
        read -rp "In der Datei ist ein Tippfehler. Enter = nochmals bearbeiten, a = abbrechen: " answer
        [ "$answer" != a ] || stop "Nichts hochgeladen."
    done
    if cmp -s "$BACKUP/config.php" "$BACKUP/config.neu.php"; then echo "Keine Änderung."; exit 0; fi
    read -rp "Geänderte config.php hochladen? (j/n) " answer
    [ "$answer" = j ] || { echo "Abgebrochen, nichts hochgeladen."; exit 0; }
    remote "put \"$BACKUP/config.neu.php\" -o \"$CONFIG\""
    echo "Fertig. Die alte config.php liegt in $BACKUP."
    exit 0
fi

# --- Zugangsdaten und Log aus dem Website-Ordner holen -----------------------------
fetch() { # Seite abrufen, mit curl oder wget
    if command -v curl >/dev/null; then curl -fsSL --max-time 30 "$1"; else wget -qO- --timeout=30 --tries=1 "$1"; fi
}

if [ "$MODE" = schuetzen ]; then
    command -v curl >/dev/null || command -v wget >/dev/null || stop "curl fehlt. Installieren mit: sudo apt install curl"
    get_config
    [ -z "$PRIVATE" ] || { echo "Schon erledigt: Zugangsdaten und Log liegen in $PRIVATE."; exit 0; }
    SITE=$(sed -nE "s#^[[:space:]]*define\('REDIRECT_URI', *'([^']+)/auth/midata.*#\1#p" "$BACKUP/config.php" | head -1)
    [ -n "$SITE" ] || stop "In der config.php fehlt eine gültige REDIRECT_URI."

    # Einen Ordner oberhalb suchen, der nicht selbst zu einer Website gehört.
    echo "Suche einen Ordner ausserhalb der Website ..."
    up=""; parent=""; found=""
    previous=$(remote "pwd")
    for _ in 1 2 3 4; do
        up+="../"
        where=$(remote "cd \"$up\"; pwd" 2>/dev/null) || break
        [ "$where" != "$previous" ] || break
        previous=$where
        listing=$(remote "cd \"$up\"; cls -1 --sort=name" 2>/dev/null) || break
        name=$(basename "$where")
        if [[ "${name,,}" =~ ^(public_html|www|htdocs|httpdocs|html|web|public|wwwroot)$ ]] \
            || grep -qiE '^(index\.(php|html?)|wp-config\.php|wp-login\.php)$' <<<"$listing"; then
            echo "  Der Ordner $name gehört selbst zu einer Website, suche weiter oben."
            continue
        fi
        parent=$where; found=$up
        break
    done
    [ -n "$found" ] || stop "Dein FTP-Zugang zeigt keinen passenden Ordner oberhalb der Website. Es wurde nichts geändert. Frag das Hosting nach einem Ordner ausserhalb des Webroots."

    label=$(sed -E 's#^https?://##; s#[^A-Za-z0-9.-]#-#g' <<<"$SITE")
    target="${found}nuki-privat-$label"
    echo
    shown=$(sed -E 's#^[a-z]+://[^/]*/*#/#; s#/$##' <<<"$parent")
    echo "Neuer Ordner:  $shown/nuki-privat-$label"
    echo "Daneben liegt: $(head -8 <<<"$listing" | tr '\n' ' ')"
    echo "Dorthin kommen config.php und das Log. Die Website bleibt $SITE"
    read -rp "Weiter? (j/n) " answer
    [ "$answer" = j ] || { echo "Abgebrochen, nichts geändert."; exit 0; }

    check="pruefung-$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n').php"
    cat > "$BACKUP/pruefung.php" <<PHP
<?php
// Kurzzeitige Prüfung durch deploy.sh. Wird danach wieder gelöscht.
header('Cache-Control: no-store');
\$private = __DIR__ . '/$target';
if (!isset(\$_GET['move'])) {
    echo 'read=', @hash_file('sha256', \$private . '/config.php') === '$(sha256sum "$BACKUP/config.php" | cut -d' ' -f1)' ? 1 : 0;
    \$test = \$private . '/test-' . bin2hex(random_bytes(4));
    echo ' write=', @mkdir(\$test) && @rmdir(\$test) ? 1 : 0;
    exit;
}
if (function_exists('opcache_invalidate')) {
    @opcache_invalidate(__DIR__ . '/config.php', true);
}
\$old = __DIR__ . '/data';
\$new = \$private . '/data';
if (@is_dir(\$old) && !@is_dir(\$new)) {
    @rename(\$old, \$new);
}
if (@is_dir(\$old)) { // Die App hat den neuen Ordner schon angelegt: Log dazulegen.
    @mkdir(\$new . '/log', 0700, true);
    foreach (glob(\$old . '/log/????-??.php') ?: [] as \$file) {
        \$goal = \$new . '/log/' . basename(\$file);
        \$text = (string)file_get_contents(\$file);
        \$more = @is_file(\$goal) ? (string)substr((string)file_get_contents(\$goal), strpos((string)file_get_contents(\$goal), "\n") + 1) : '';
        if (file_put_contents(\$goal, \$text . \$more, LOCK_EX) !== false) {
            @chmod(\$goal, 0600);
            unlink(\$file);
        }
    }
    foreach (['', '/log', '/sessions'] as \$part) {
        foreach (array_diff(@scandir(\$old . \$part) ?: [], ['.', '..']) as \$file) {
            if (is_file("\$old\$part/\$file") && !(\$part === '/log' && preg_match('/^\d{4}-\d{2}\.php\$/', \$file))) {
                unlink("\$old\$part/\$file");
            }
        }
    }
    @rmdir(\$old . '/log');
    @rmdir(\$old . '/sessions');
    @rmdir(\$old);
}
echo 'moved=', @is_dir(\$old) ? 0 : 1;
PHP
    printf 'Require all denied\n' > "$BACKUP/htaccess"

    cleanup() { remote "rm -f \"$check\"" >/dev/null 2>&1 || echo "Bitte von Hand löschen: $check"; }
    undo() {
        cleanup
        remote "rm -f \"$target/config.php\" \"$target/.htaccess\"; rmdir \"$target\"" >/dev/null 2>&1 || true
        stop "$1 Es bleibt alles, wie es war."
    }
    remote "mkdir -p -f \"$target\"
put \"$BACKUP/htaccess\" -o \"$target/.htaccess\"
put \"$BACKUP/config.php\" -o \"$target/config.php\"
put \"$BACKUP/pruefung.php\" -o \"$check\"" || undo "Der Ordner konnte nicht angelegt werden."

    answer=$(fetch "$SITE/$check" 2>/dev/null) || undo "Die Prüfung über $SITE hat nicht geklappt."
    [[ "$answer" == *read=1* ]] || undo "PHP darf auf diesem Hosting nicht ausserhalb der Website lesen."

    {
        echo "<?php"
        echo "// Zugangsdaten und Log liegen ausserhalb der Website. Bearbeiten mit: ./deploy.sh config"
        echo "// PRIVAT: $target"
        echo "require_once __DIR__ . '/$target/config.php';"
        if [[ "$answer" == *write=1* ]]; then
            echo "defined('DATA_DIR') || define('DATA_DIR', __DIR__ . '/$target/data');"
        fi
    } > "$BACKUP/config.verweis.php"
    remote "put \"$BACKUP/config.verweis.php\" -o config.php" \
        || { remote "put \"$BACKUP/config.php\" -o config.php"; undo "Die neue config.php konnte nicht hochgeladen werden."; }

    if ! fetch "$SITE/manifest.php" 2>/dev/null | grep -q start_url; then
        remote "put \"$BACKUP/config.php\" -o config.php"
        undo "Die Website hat nach der Umstellung nicht geantwortet."
    fi
    # Erst jetzt das Log verschieben: Die Website läuft nachweislich mit dem neuen Ordner.
    if [[ "$answer" == *write=1* ]]; then
        moved=$(fetch "$SITE/$check?move=1" 2>/dev/null) || moved=""
    fi
    cleanup

    echo
    echo "Fertig. Die Zugangsdaten liegen jetzt ausserhalb der Website."
    if [[ "$answer" != *write=1* ]]; then
        echo "Das Log bleibt im Ordner data/ der Website, weil PHP im neuen Ordner nicht schreiben darf. Es ist dort weiterhin gesperrt."
    elif [[ "$moved" == *moved=1* ]]; then
        echo "Das Log ist mit umgezogen."
    else
        echo "ACHTUNG: Der alte Ordner data/ liess sich nicht ganz verschieben. Neue Einträge landen am neuen Ort, alte liegen noch in data/."
    fi
    echo "Melde dich zur Kontrolle an: $SITE"
    exit 0
fi

# --- Sichern und vergleichen ---------------------------------------------------
echo "Sichere aktuellen Stand nach $BACKUP ..."
remote "mirror --exclude ^cache/ --exclude ^data/ --exclude ^\\.git/ . \"$BACKUP\""

[ -f "$BACKUP/index.php" ] && [ -f "$BACKUP/config.php" ] \
    || stop "index.php oder config.php nicht gefunden. Stimmt ORDNER in deploy.conf?"
get_config
if [ "$MODE" = hochladen ] && ! grep -q "ACCESS_RULES'" "$BACKUP/config.php"; then
    stop "Die config.php auf dem Server hat ein älteres Format und passt nicht zu dieser Version. Es wurde nichts hochgeladen."
fi

upload=()
delete=()
if [ "$MODE" = hochladen ]; then
    wanted=("${FILES[@]}")
    for f in "${OBSOLETE[@]}"; do [ ! -f "$BACKUP/$f" ] || delete+=("$f"); done
else
    wanted=("${OBSOLETE[@]}" "${FILES[@]}")
    for f in "${FILES[@]}"; do [ -f "$SOURCE/$f" ] || [ ! -f "$BACKUP/$f" ] || delete+=("$f"); done
fi
for f in "${wanted[@]}"; do
    if [ -f "$SOURCE/$f" ] && ! cmp -s "$SOURCE/$f" "$BACKUP/$f"; then upload+=("$f"); fi
done

if [ $((${#upload[@]} + ${#delete[@]})) -eq 0 ]; then echo "Alles bereits aktuell."; exit 0; fi
if [ ${#upload[@]} -gt 0 ]; then echo "Diese Dateien werden hochgeladen:"; printf '  %s\n' "${upload[@]}"; fi
if [ ${#delete[@]} -gt 0 ]; then echo "Diese Dateien werden auf dem Server gelöscht (Kopie in der Sicherung):"; printf '  %s\n' "${delete[@]}"; fi
read -rp "Weiter? (j/n) " answer
[ "$answer" = j ] || { echo "Abgebrochen, nichts geändert."; exit 0; }

# --- Hochladen -------------------------------------------------------------------
commands=""
made=" . "
for f in "${upload[@]}"; do
    directory=$(dirname "$f")
    if [ ! -d "$BACKUP/$directory" ] && [[ "$made" != *" $directory "* ]]; then
        commands+="mkdir -p -f \"$directory\""$'\n'
        made+="$directory "
    fi
    commands+="put \"$SOURCE/$f\" -o \"$f\""$'\n'
done
for f in "${delete[@]}"; do commands+="rm \"$f\""$'\n'; done
remote "$commands"

echo "Fertig. Zurück zum alten Stand: ./deploy.sh zurueck $BACKUP"
