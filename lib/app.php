<?php
/*
 * Grundgerüst der App. Wird von jeder Seite zuerst geladen.
 *
 * Aufbau auf dem Server:
 *   public/   Darauf zeigt die Domain. Nur dieser Ordner ist öffentlich.
 *   lib/      der Rest vom Programm
 *   privat/   Zugangsdaten, Einstellungen und Log
 *
 * lib/settings.php  Einstellungen, die Admins in der App ändern
 * lib/setup.php     Ersteinrichtung mit Einmal-Code
 * lib/midata.php    Anmeldung, Gruppen, Rollen, wer was darf
 * lib/nuki.php      Zustand, Batterie, Öffnen und Schliessen
 * lib/log.php       wer wann was ausgelöst hat
 * lib/storage.php   Dateiablage im Ordner privat/data
 */

// Fehlermeldungen gehören ins Fehler-Log des Servers, nicht auf die Seite.
ini_set('display_errors', '0');
date_default_timezone_set('Europe/Zurich');

define('DEFAULT_APP_NAME', 'Schloss');

// Für lokale Tests lassen sich beide Orte über Umgebungsvariablen ändern (siehe dev/start.sh).
define('PRIVATE_DIRECTORY', getenv('NUKI_APP_PRIVAT') ?: dirname(__DIR__) . '/privat');
$configFile = getenv('NUKI_APP_CONFIG') ?: PRIVATE_DIRECTORY . '/config.php';

// Die config.php ist freiwillig. Alles Nötige lässt sich auch im Browser einrichten.
if (@is_file($configFile)) {
    require_once $configFile;
}

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/setup.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/midata.php';
require_once __DIR__ . '/nuki.php';

// manifest.php braucht keine Anmeldung und setzt darum APP_WITHOUT_SESSION.
if (!defined('APP_WITHOUT_SESSION')) {
    startAppSession();
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Adresse innerhalb der App. Funktioniert auch, wenn die App in einem Unterordner liegt. */
function appUrl($path) {
    $callbackPath = (string)parse_url((string)setting('REDIRECT_URI', ''), PHP_URL_PATH);
    if ($callbackPath === '') {
        // Noch nicht eingerichtet: aus der Adresse der aufgerufenen Seite ableiten.
        $callbackPath = preg_replace('#/[^/]*$#', '', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    }
    return preg_replace('#/auth/midata.*$#', '', $callbackPath) . '/' . $path;
}

function redirect($url) {
    header('Location: ' . $url);
    exit;
}

/** Bricht ab, wenn etwas auf dem Server nicht stimmt. Einzelheiten stehen nur im Fehler-Log. */
function stopApp($message, $details) {
    error_log($details);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit($message);
}

// ---------------------------------------------------------------------
// Anmeldung (Session)
// ---------------------------------------------------------------------

function isHttps() {
    return (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function sessionSeconds() {
    return 86400 * max(1, (int)setting('SESSION_DAYS', 7));
}

function sessionCookieOptions() {
    return [
        'path' => '/',
        'secure' => isHttps(),
        'httponly' => true,    // JavaScript kann das Cookie nicht lesen
        'samesite' => 'Lax',   // andere Websites können keine Befehle im Namen der Person schicken
    ];
}

function startAppSession() {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)sessionSeconds());

    // Eigener Ordner: Im gemeinsamen Ordner des Hostings würden Anmeldungen oft nach 24 Minuten gelöscht.
    $directory = ini_get('session.save_handler') === 'files' ? storageDirectory('sessions') : null;
    if ($directory !== null) {
        session_save_path($directory);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }

    session_name('nuki_app');
    session_set_cookie_params(['lifetime' => sessionSeconds()] + sessionCookieOptions());
    session_start();

    if (!isLoggedIn()) {
        return;
    }

    $now = time();
    if ($now - (int)($_SESSION['last_seen_at'] ?? 0) > sessionSeconds()) {
        endLogin();
        return;
    }
    $_SESSION['last_seen_at'] = $now;

    // Wer die App benutzt, bleibt angemeldet: Cookie einmal pro Tag verlängern.
    if ($now - (int)($_SESSION['cookie_renewed_at'] ?? 0) > 86400) {
        $_SESSION['cookie_renewed_at'] = $now;
        setcookie(session_name(), session_id(), ['expires' => $now + sessionSeconds()] + sessionCookieOptions());
    }
}

function isLoggedIn() {
    return !empty($_SESSION['user_id']);
}

/** Meldet ab. Die Session selbst bleibt leer bestehen. */
function endLogin() {
    $_SESSION = [];
}

/** Geheimer Wert, den nur die eigene Seite kennt. Jede Änderung muss ihn mitschicken. */
function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function isCsrfValid($given) {
    return is_string($given) && hash_equals(csrfToken(), $given);
}

function currentPerson() {
    return [
        'user_id' => $_SESSION['user_id'] ?? null,
        'user_name' => (string)($_SESSION['user_name'] ?? ''),
        'scout_name' => trim((string)($_SESSION['user_info']['nickname'] ?? '')),
    ];
}

/** Pfadiname oder, wenn es keinen gibt, der Name. $entry ist currentPerson() oder ein Eintrag im Log. */
function personName(array $entry) {
    $scoutName = (string)($entry['scout_name'] ?? '');
    return $scoutName !== '' ? $scoutName : (string)($entry['user_name'] ?? '');
}
