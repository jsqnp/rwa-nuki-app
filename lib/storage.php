<?php
/*
 * Dateiablage der App: Log, Zwischenspeicher und Anmeldungen.
 *
 * Alles liegt im Ordner data/. Damit niemand die Dateien über den Browser lesen kann:
 *  - beginnt jede Datei mit einem PHP-Befehl, der sofort abbricht (STORAGE_GUARD),
 *    und endet auf .php. Der Webserver gibt dann nie den Inhalt aus.
 *  - sperrt zusätzlich eine .htaccess den ganzen Ordner.
 *
 * Mit DATA_DIR in der config.php kann der Ordner auch ausserhalb des Webroots liegen.
 */

define('STORAGE_GUARD', "<?php exit; ?>\n");
define('STORAGE_JSON', JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);

/** Gibt den Ordner zurück (und legt ihn bei Bedarf an) oder null, wenn er nicht beschreibbar ist. */
function storageDirectory($subdirectory = '') {
    static $known = [];

    if (array_key_exists($subdirectory, $known)) {
        return $known[$subdirectory];
    }

    $directory = rtrim((string)setting('DATA_DIR', dirname(__DIR__) . '/data'), '/\\');

    if (!@is_dir($directory) && !@mkdir($directory, 0700, true) && !@is_dir($directory)) {
        return $known[$subdirectory] = null;
    }

    if (!@is_file($directory . '/.htaccess')) {
        @file_put_contents($directory . '/.htaccess', implode("\n", [
            '# Diesen Ordner darf niemand über den Browser öffnen.',
            '<IfModule mod_authz_core.c>',
            '    Require all denied',
            '</IfModule>',
            '<IfModule !mod_authz_core.c>',
            '    Order deny,allow',
            '    Deny from all',
            '</IfModule>',
            '',
        ]));
    }

    hideDirectoryListing($directory);

    if ($subdirectory !== '') {
        $directory .= '/' . $subdirectory;
        if (!@is_dir($directory) && !@mkdir($directory, 0700) && !@is_dir($directory)) {
            return $known[$subdirectory] = null;
        }
        hideDirectoryListing($directory);
    }

    return $known[$subdirectory] = @is_writable($directory) ? $directory : null;
}

/** Falls der Webserver die .htaccess ignoriert: keine Liste der Dateien zeigen. */
function hideDirectoryListing($directory) {
    if (!@is_file($directory . '/index.php')) {
        @file_put_contents($directory . '/index.php', "<?php\nhttp_response_code(404);\n");
    }
}

/** Liest eine gespeicherte Liste. Gibt null zurück, wenn es sie nicht gibt. */
function readStore($name) {
    $directory = storageDirectory();
    $raw = $directory === null ? false : @file_get_contents($directory . '/' . $name . '.php');

    if ($raw === false || strncmp($raw, STORAGE_GUARD, strlen(STORAGE_GUARD)) !== 0) {
        return null;
    }

    $data = json_decode(substr($raw, strlen(STORAGE_GUARD)), true);
    return is_array($data) ? $data : null;
}

/** Speichert eine Liste. Schreibt zuerst eine zweite Datei, damit nie eine halbe Datei gelesen wird. */
function writeStore($name, array $data) {
    $directory = storageDirectory();
    if ($directory === null) {
        return false;
    }

    $temporary = $directory . '/' . $name . '.' . bin2hex(random_bytes(6)) . '.tmp.php';
    if (@file_put_contents($temporary, STORAGE_GUARD . json_encode($data, STORAGE_JSON)) === false) {
        return false;
    }

    @chmod($temporary, 0600);
    if (!@rename($temporary, $directory . '/' . $name . '.php')) {
        @unlink($temporary);
        return false;
    }

    return true;
}

/**
 * Führt $callback aus, während kein anderer Aufruf dasselbe tut.
 * Ist $whenBusy angegeben, wird nicht gewartet, sondern $whenBusy ausgeführt.
 */
function withStoreLock($name, callable $callback, ?callable $whenBusy = null) {
    $directory = storageDirectory();
    $handle = $directory === null ? false : @fopen($directory . '/' . $name . '.lock.php', 'c');

    if ($handle === false) {
        return $callback();
    }

    if (!flock($handle, $whenBusy === null ? LOCK_EX : LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return $whenBusy === null ? $callback() : $whenBusy();
    }

    try {
        return $callback();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
