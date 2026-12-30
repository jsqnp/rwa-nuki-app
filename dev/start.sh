#!/usr/bin/env bash
# Startet die App zum Testen. Beenden mit Ctrl+C.
#
#   ./dev/start.sh                         auf diesem Computer, MiData und Schloss simuliert
#   ./dev/start.sh handy                   auch auf dem Handy im gleichen WLAN, alles simuliert
#   ./dev/start.sh neu                     frische Installation, zum Ausprobieren der Ersteinrichtung
#
#   ./dev/start.sh einrichten              echtes Schloss auswählen (einmal nötig)
#   ./dev/start.sh echtes-schloss          auf diesem Computer, MiData simuliert, ECHTES Schloss
#   ./dev/start.sh echtes-schloss handy    dasselbe auf dem Handy im gleichen WLAN, mit Code
set -euo pipefail
cd "$(dirname "$0")/.."

command -v php >/dev/null || { echo "PHP fehlt: sudo apt install php-cli php-curl php-mbstring"; exit 1; }
for m in curl mbstring; do
    php -m | grep -qix "$m" || { echo "PHP-Modul fehlt: sudo apt install php-$m"; exit 1; }
done

if [ "${1:-}" = einrichten ]; then
    echo "Den Token erstellst du auf https://web.nuki.io im Menü „API“."
    read -rsp "Token einfügen (er bleibt unsichtbar) und Enter drücken: " NUKI_SETUP_TOKEN; echo
    export NUKI_SETUP_TOKEN
    exec php dev/einrichten.php
fi

real=0
phone=0
new=0
for argument in "$@"; do
    case "$argument" in
        handy) phone=1 ;;
        neu) new=1 ;;
        echtes-schloss) real=1 ;;
        *) echo "Unbekannt: $argument (möglich: handy, neu, echtes-schloss, einrichten)"; exit 1 ;;
    esac
done
[ $((new + phone)) -lt 2 ] && [ $((new + real)) -lt 2 ] || { echo "„neu“ geht nur allein."; exit 1; }

export NUKI_APP_CONFIG="$PWD/dev/config.dev.php"
export NUKI_DEV_REAL=$real
export NUKI_DEV_HOST=localhost
export NUKI_DEV_CODE=

if [ $new = 1 ]; then
    export NUKI_APP_CONFIG="$PWD/dev/config.neu.php"
    export NUKI_APP_PRIVAT="$PWD/dev/privat-neu"
    rm -rf dev/privat-neu
    mkdir -p dev/privat-neu
fi

if [ $phone = 1 ]; then
    NUKI_DEV_HOST=$(hostname -I | awk '{print $1}')
    [ -n "$NUKI_DEV_HOST" ] || { echo "Keine Netzwerk-Adresse gefunden. Bist du im WLAN?"; exit 1; }
fi
if [ $real = 1 ]; then
    [ -f dev/nuki.local.php ] || { echo "Zuerst das Schloss einrichten: ./dev/start.sh einrichten"; exit 1; }
    if [ $phone = 1 ]; then
        # Im WLAN könnte sich sonst jede Person im simulierten MiData als AL anmelden.
        NUKI_DEV_CODE=$(php -r 'echo random_int(10000000, 99999999);')
    fi
fi

php -S "$NUKI_DEV_HOST:8001" dev/mock-server.php &
mock=$!
trap 'kill "$mock" 2>/dev/null || true' EXIT
echo
echo "App:       http://$NUKI_DEV_HOST:8000"
if [ $real = 1 ]; then
    echo "ACHTUNG:   Die Knöpfe bedienen das ECHTE Schloss ($(sed -n 's#^// Schloss: ##p' dev/nuki.local.php))."
    if [ -n "$NUKI_DEV_CODE" ]; then echo "Code fürs Login auf dem Handy: ${NUKI_DEV_CODE:0:4} ${NUKI_DEV_CODE:4}"; fi
else
    echo "Test-Pult: http://$NUKI_DEV_HOST:8001  (Störungen ein- und ausschalten)"
fi
if [ $new = 1 ]; then
    echo "Den Code findest du nach dem ersten Aufruf in dev/privat-neu/EINRICHTUNGS-CODE.php"
    echo "Client ID, Client Secret und Nuki-Token heissen hier alle: test"
fi
echo
php -S "$NUKI_DEV_HOST:8000" -t public
