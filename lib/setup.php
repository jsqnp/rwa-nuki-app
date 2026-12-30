<?php
/*
 * Ersteinrichtung im Browser (setup.php).
 *
 * Es gibt absichtlich kein Standard-Passwort: Der Quellcode ist öffentlich, jeder könnte es nachlesen.
 * Stattdessen legt die App einen einmaligen Code in den Ordner privat. Ihn kann nur lesen, wer Zugang
 * zum Webserver hat. Ist die Einrichtung fertig, wird der Code gelöscht, und es gilt nur noch MiData.
 *
 * Notausgang, falls sich alle Admins ausgesperrt haben: im Ordner privat eine leere Datei
 * "neu-einrichten.txt" anlegen und setup.php öffnen. Die App legt dann einen neuen Code an.
 */

define('SETUP_CODE_FILE', 'EINRICHTUNGS-CODE.php');
define('SETUP_REOPEN_HOURS', 24);

// Diese MiData-Adressen stehen zur Auswahl.
define('MIDATA_SITES', [
    'https://db.scout.ch' => 'MiData',
    'https://pbs.puzzle.ch' => 'Testumgebung der MiData',
]);

function isMidataSetUp() {
    return (string)setting('HITOBITO_CLIENT_ID', '') !== ''
        && (string)setting('HITOBITO_CLIENT_SECRET', '') !== ''
        && (string)setting('REDIRECT_URI', '') !== '';
}

/** Ist alles da, was die App braucht, und die Einrichtung abgeschlossen? */
function isSetUp() {
    return isMidataSetUp()
        && getAccessRules() !== []
        && nukiToken() !== '' && nukiLockId() !== ''
        && !setting('SETUP_OPEN', false);
}

/** Was auf dem Server noch fehlt, bevor die Einrichtung beginnen kann. */
function setupProblems() {
    $problems = [];

    if (PHP_VERSION_ID < 70400) {
        $problems[] = 'Die App braucht PHP 7.4 oder neuer, hier läuft PHP ' . PHP_VERSION . '. Bei den meisten Hostings stellst du die Version im Kundenbereich um.';
    }
    foreach (['curl' => 'cURL', 'mbstring' => 'mbstring', 'json' => 'JSON'] as $extension => $label) {
        if (!extension_loaded($extension)) {
            $problems[] = 'Die PHP-Erweiterung ' . $label . ' fehlt. Schalte sie im Kundenbereich deines Hostings ein oder frag den Support.';
        }
    }
    if (!isHttps() && !preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', (string)($_SERVER['HTTP_HOST'] ?? ''))) {
        $problems[] = 'Diese Seite läuft ohne Verschlüsselung. Schalte im Kundenbereich deines Hostings zuerst das SSL-Zertifikat ein und öffne die Seite mit https://.';
    }
    if (!@is_dir(PRIVATE_DIRECTORY)) {
        $problems[] = 'Der Ordner „privat“ fehlt. Er gehört neben den öffentlichen Ordner, nicht hinein.';
    } elseif (!@is_writable(PRIVATE_DIRECTORY) || storageDirectory() === null) {
        $problems[] = 'Die App darf im Ordner „privat“ nicht schreiben. Gib dem Ordner in deinem FTP-Programm die Rechte 755, und wenn das nicht reicht 775.';
    }

    return $problems;
}

function setupCodePath() {
    return PRIVATE_DIRECTORY . '/' . SETUP_CODE_FILE;
}

function readSetupCode() {
    $text = (string)@file_get_contents(setupCodePath());
    return preg_match('/\b[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}\b/', $text, $match) ? $match[0] : null;
}

function createSetupCode() {
    $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // ohne I, L, O, 0 und 1: leicht zu verwechseln
    $code = '';
    for ($i = 0; $i < 12; $i++) {
        $code .= ($i > 0 && $i % 4 === 0 ? '-' : '') . $letters[random_int(0, strlen($letters) - 1)];
    }

    $isSaved = @file_put_contents(setupCodePath(), STORAGE_GUARD . "\nDein Code für die Einrichtung:\n\n    $code\n\n"
        . "Gib ihn auf der Seite setup.php ein. Danach wird diese Datei gelöscht.\n") !== false;
    return $isSaved ? $code : null;
}

/** Der gültige Code, solange die Einrichtung offen ist, sonst null. Legt ihn an, wenn es ihn braucht. */
function openSetupCode() {
    $isSetUp = isSetUp();
    $markers = array_filter(@scandir(PRIVATE_DIRECTORY) ?: [], function ($file) {
        return stripos($file, 'neu-einrichten') === 0;
    });

    if ($markers !== []) {
        // Zuerst löschen: Bleibt die Datei liegen, wäre die Einrichtung für immer offen.
        $isRemoved = array_filter($markers, function ($file) {
            return !@unlink(PRIVATE_DIRECTORY . '/' . $file);
        }) === [];
        if ($isRemoved) {
            return createSetupCode();
        }
    }

    $code = readSetupCode();
    if ($code !== null && $isSetUp && time() - (int)@filemtime(setupCodePath()) > SETUP_REOPEN_HOURS * 3600) {
        closeSetup();
        return null;
    }

    return $code ?? ($isSetUp ? null : createSetupCode());
}

/** Prüft den eingegebenen Code. Gross- und Kleinschreibung, Striche und Leerzeichen sind egal. */
function enterSetupCode($given) {
    $code = openSetupCode();
    $clean = function ($text) {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$text));
    };

    if ($code === null || !is_string($given) || !hash_equals($clean($code), $clean($given))) {
        sleep(1);
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['setup'] = hash('sha256', $code);
    return true;
}

/** Hat diese Person den gültigen Code eingegeben? Ist der Code gelöscht, gilt das nicht mehr. */
function isSetupPerson() {
    if (empty($_SESSION['setup'])) {
        return false;
    }
    $code = openSetupCode();
    return $code !== null && hash_equals(hash('sha256', $code), (string)$_SESSION['setup']);
}

/** Speichert die MiData-Angaben aus der Einrichtung. Gibt null oder eine Fehlermeldung zurück. */
function saveMidataAccess(array $input) {
    $text = function ($name) use ($input) {
        return is_string($input[$name] ?? null) ? trim($input[$name]) : '';
    };
    $name = cleanAppName($text('name'));
    $site = midataSites()[$text('site')]['address'] ?? null;
    $clientId = $text('client_id');
    // Leer heisst: das gespeicherte Secret behalten.
    $clientSecret = $text('client_secret') !== '' ? $text('client_secret') : (string)setting('HITOBITO_CLIENT_SECRET', '');

    if ($name === '') {
        return 'Gib der App einen Namen.';
    }
    if ($site === null) {
        return 'Wähle die MiData aus.';
    }
    if (!preg_match('/^[\x21-\x7E]{1,200}$/D', $clientId) || !preg_match('/^[\x21-\x7E]{1,200}$/D', $clientSecret)) {
        return 'Kopiere Client ID und Client Secret nochmals vollständig aus der MiData.';
    }

    $result = checkMidataClient($site, $clientId, $clientSecret, setupRedirectUri());
    if ($result === 'denied') {
        return 'Die MiData kennt diese Client ID nicht, oder das Client Secret stimmt nicht. Kopiere beides nochmals.';
    }
    if ($result === 'unavailable') {
        return 'Die MiData antwortet gerade nicht. Versuche es in ein paar Minuten nochmals.';
    }

    return saveSettings(storedSettings()['version'], [
        'APP_NAME' => $name,
        'HITOBITO_BASE_URL' => $site,
        'HITOBITO_CLIENT_ID' => $clientId,
        'HITOBITO_CLIENT_SECRET' => $clientSecret,
        'REDIRECT_URI' => setupRedirectUri(),
    ], 'Einrichtung: Zugang zur MiData gespeichert');
}

/**
 * Auswahl der MiData, zum Beispiel ['db.scout.ch' => ['address' => 'https://db.scout.ch', 'label' => 'MiData']].
 * Das Formular schickt nur den Teil ohne https://, weil manche Webserver ganze Adressen als Angriff blockieren.
 * Steht in der config.php eine andere Adresse, kommt sie dazu.
 */
function midataSites() {
    $sites = [];
    foreach (MIDATA_SITES + [midataUrl('') => null] as $address => $label) {
        $host = preg_replace('#^https?://#', '', $address);
        $sites[$host] = ['address' => $address, 'label' => $label ?? $host];
    }
    return $sites;
}

/**
 * An diese Adressen kann die MiData nach dem Login zurückschicken, sie führen alle zur App. Die MiData
 * verlangt aber genau die, die dort eingetragen ist. Die erste geht auf jedem Webserver.
 */
function redirectUris() {
    $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    $site = (isHttps() ? 'https://' : 'http://') . $host;
    $folder = $site . appUrl('auth/midata');
    $uris = [$folder . '/index.php', $folder, $folder . '/'];

    // Eine besondere Adresse aus der config.php bleibt, ausser die App ist auf eine andere Domain umgezogen.
    $current = (string)setting('REDIRECT_URI', '');
    if (strpos($current, $site . '/') === 0 && !in_array($current, $uris, true)) {
        $uris[] = $current;
    }
    return $uris;
}

/** Die Adresse, die jetzt gilt. */
function setupRedirectUri() {
    $uris = redirectUris();
    $current = (string)setting('REDIRECT_URI', '');
    return in_array($current, $uris, true) ? $current : $uris[0];
}

/** Merkt sich, welche Adresse in der MiData eingetragen ist. Gibt null oder eine Fehlermeldung zurück. */
function saveRedirectUri($number) {
    $uri = is_string($number) ? (redirectUris()[$number] ?? null) : null;
    if ($uri === null) {
        return 'Wähle zuerst eine Adresse aus.';
    }
    return saveSettings(storedSettings()['version'], ['REDIRECT_URI' => $uri], 'Einrichtung: Redirect URI geändert');
}

/** Schliesst die Einrichtung ab. Gibt null oder eine Fehlermeldung zurück. */
function finishSetup() {
    if (getAccessRules() === [] || nukiToken() === '' || nukiLockId() === '') {
        return 'Es fehlt noch etwas. Schau in der Liste, was noch offen ist.';
    }
    if (findMatchingRole(getAdminRules()) === null) {
        return 'Wähle zuerst, wer Admin ist. Du selbst musst dabei sein, sonst kommst du nachher nicht mehr in den Admin-Bereich.';
    }
    if (setting('SETUP_OPEN', false)) {
        $error = saveSettings(storedSettings()['version'], ['SETUP_OPEN' => null], 'Einrichtung abgeschlossen');
        if ($error !== null) {
            return $error;
        }
    }

    unset($_SESSION['setup']);
    return closeSetup() ? null : 'Lösche bitte die Datei ' . SETUP_CODE_FILE . ' im Ordner privat von Hand. Danach ist alles fertig.';
}

function closeSetup() {
    return @unlink(setupCodePath()) || !@is_file(setupCodePath());
}
