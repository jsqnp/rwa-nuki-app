<?php
/*
 * Grundgerüst der App. Wird von jeder Seite zuerst geladen.
 *
 * lib/midata.php   Anmeldung, Rollen, wer was darf
 * lib/nuki.php     Zustand, Batterie, Öffnen und Schliessen
 * lib/log.php      wer wann was ausgelöst hat
 * lib/storage.php  geschützte Dateiablage im Ordner data/
 */

// Fehlermeldungen gehören ins Fehler-Log des Servers, nicht auf die Seite.
ini_set('display_errors', '0');
date_default_timezone_set('Europe/Zurich');

// Normalfall: config.php im gleichen Ordner. Für lokale Tests kann über die
// Umgebungsvariable NUKI_APP_CONFIG eine andere Datei geladen werden (siehe dev/start.sh).
require_once getenv('NUKI_APP_CONFIG') ?: __DIR__ . '/config.php';

require_once __DIR__ . '/lib/storage.php';
require_once __DIR__ . '/lib/log.php';
require_once __DIR__ . '/lib/midata.php';
require_once __DIR__ . '/lib/nuki.php';

// manifest.php braucht keine Anmeldung und setzt darum APP_WITHOUT_SESSION.
if (!defined('APP_WITHOUT_SESSION')) {
    startAppSession();
}

/** Einstellung aus der config.php oder der Standardwert, wenn sie dort fehlt. */
function setting($name, $default) {
    return defined($name) ? constant($name) : $default;
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Adresse innerhalb der App. Funktioniert auch, wenn die App in einem Unterordner liegt. */
function appUrl($path) {
    $callbackPath = (string)parse_url(REDIRECT_URI, PHP_URL_PATH);
    return preg_replace('#/auth/midata.*$#', '', $callbackPath) . '/' . $path;
}

function redirect($url) {
    header('Location: ' . $url);
    exit;
}

// ---------------------------------------------------------------------
// Anmeldung (Session)
// ---------------------------------------------------------------------

function sessionSeconds() {
    return 86400 * max(1, (int)setting('SESSION_DAYS', 7));
}

function sessionCookieOptions() {
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';

    return [
        'path' => '/',
        'secure' => $isHttps,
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

/** Geheimer Wert, den nur die eigene Seite kennt. Jede Bedienung muss ihn mitschicken. */
function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function currentPerson() {
    return [
        'user_id' => $_SESSION['user_id'] ?? null,
        'user_name' => (string)($_SESSION['user_name'] ?? ''),
        'scout_name' => trim((string)($_SESSION['user_info']['nickname'] ?? '')),
    ];
}
