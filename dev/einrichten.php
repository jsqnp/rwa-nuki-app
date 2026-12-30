<?php
/*
 * Richtet ein echtes Nuki-Schloss für lokale Tests ein. Start: ./dev/start.sh einrichten
 *
 * Zeigt alle Schlösser des Nuki-Kontos, lässt eines auswählen, prüft den Token
 * und speichert beides in dev/nuki.local.php. Das Schloss wird dabei nicht bewegt.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function setting($name, $default) {
    return defined($name) ? constant($name) : $default;
}

require __DIR__ . '/../lib/nuki.php';

function stop($message) {
    echo "\nABBRUCH: $message\n";
    exit(1);
}

function ask($question) {
    echo $question;
    $answer = fgets(STDIN);
    if ($answer === false) {
        stop('Keine Eingabe. Es wurde nichts gespeichert.');
    }
    return trim($answer);
}

/** Zustand in Worten, z. B. "geschlossen, Batterie 82 %" */
function describeLock(array $lock) {
    if ($lock['connection'] !== 'ok') {
        return $lock['connection'] === 'offline' ? 'offline' : 'nicht mit Nuki Web verbunden';
    }

    $states = [
        'locked' => 'geschlossen', 'unlocked' => 'offen', 'locking' => 'schliesst', 'unlocking' => 'öffnet',
        'blocked' => 'blockiert', 'uncalibrated' => 'nicht kalibriert',
    ];
    $percent = $lock['battery']['percent'];
    return ($states[$lock['state']] ?? 'Zustand unbekannt') . ($percent === null ? '' : ', Batterie ' . $percent . ' %');
}

// --- Token -----------------------------------------------------------------

$token = preg_replace('/^Bearer\s+/i', '', trim((string)getenv('NUKI_SETUP_TOKEN')));
if (!preg_match('#^[A-Za-z0-9._~+/=-]{4,}$#D', $token)) {
    stop('Das sieht nicht wie ein Token aus. Kopiere ihn auf web.nuki.io nochmals vollständig.');
}

define('NUKI_API_TOKEN', $token);
if (getenv('NUKI_SETUP_API')) {
    define('NUKI_API_BASE_URL', getenv('NUKI_SETUP_API'));
}

// --- Schloss auswählen -------------------------------------------------------

$response = nukiRequest('GET', '/smartlock');

if ($response['error'] === 'forbidden') {
    stop('Nuki lehnt den Token ab (HTTP ' . $response['http'] . ").\n"
        . "Hast du ihn vollständig kopiert, und hat er das Recht, Geräte anzusehen (smartlock.readOnly)?\n"
        . 'Nach einer Passwortänderung bei Nuki Web braucht es einen neuen Token.');
}
if (!$response['ok'] || !is_array($response['data'])) {
    stop('Nuki antwortet nicht wie erwartet (HTTP ' . $response['http'] . '). Hast du Internet? Versuche es in ein paar Minuten nochmals.');
}

$devices = array_values(array_filter($response['data'], function ($device) {
    return is_array($device) && isset($device['smartlockId']);
}));

if ($devices === []) {
    stop("In diesem Nuki-Web-Konto ist noch kein Schloss.\n"
        . 'Aktiviere in der Nuki-App beim Schloss „Nuki Web“, mit dem gleichen Konto, in dem du den Token erstellt hast.');
}

echo "\nDiese Schlösser sieht der Token:\n\n";
foreach ($devices as $index => $device) {
    $lock = normalizeNukiLock($device);
    echo '  ' . ($index + 1) . ')  ' . ($lock['name'] !== '' ? $lock['name'] : 'ohne Namen') . '  (Nummer ' . $device['smartlockId'] . ', ' . describeLock($lock) . ")\n";
}
if (count($devices) > 1) {
    echo "\nAchtung: Wähle das TEST-Schloss. Die App bedient danach genau dieses Schloss.\n";
}

$choice = ask("\nWelches Schloss möchtest du testen? Ziffer vor der Klammer: ");
if (!ctype_digit($choice) || !isset($devices[(int)$choice - 1])) {
    stop('Diese Nummer gibt es nicht. Es wurde nichts gespeichert.');
}

$device = $devices[(int)$choice - 1];
$lock = normalizeNukiLock($device);
$lockId = (string)$device['smartlockId'];

if ((int)($device['type'] ?? 0) === 2) {
    stop('Das ist ein Nuki Opener für die Gegensprechanlage. Die App kann nur Smart Locks bedienen.');
}

// --- Prüfen --------------------------------------------------------------------

echo "\nGewählt: " . $lock['name'] . "\n\n";
echo "  [ok]  Zustand und Batterie lesen\n";

$log = nukiRequest('GET', '/smartlock/' . rawurlencode($lockId) . '/log', ['limit' => 1]);
if ($log['ok']) {
    echo "  [ok]  Protokoll des Schlosses lesen\n";
} elseif ($log['error'] === 'forbidden') {
    echo "  [!!]  Protokoll lesen geht nicht: Dem Token fehlt das Recht smartlock.log.\n"
        . "        Die App läuft trotzdem, zeigt aber keine Bedienung von Hand oder am Keypad.\n";
} else {
    echo '  [!!]  Protokoll konnte gerade nicht geprüft werden (HTTP ' . $log['http'] . ").\n";
}

if ($lock['connection'] !== 'ok') {
    echo "  [!!]  Das Schloss ist nicht online. Prüfe in der Nuki-App den Fernzugriff (WLAN, Thread oder Bridge).\n";
}
if ($lock['state'] === 'uncalibrated') {
    echo "  [!!]  Das Schloss ist nicht kalibriert. Ohne Kalibrierung lässt es sich nicht bedienen.\n"
        . "        Nuki-App: Einstellungen des Schlosses, Kalibrieren.\n";
}
echo "  [--]  Ob der Token auch öffnen und schliessen darf (smartlock.action), zeigt sich beim ersten Tipp in der App.\n";

$state = is_array($device['state'] ?? null) ? $device['state'] : [];
$details = ['type' => $device['type'] ?? '?', 'serverState' => $device['serverState'] ?? '?'];
foreach (['state', 'doorState', 'batteryCharge', 'batteryCritical'] as $key) {
    $details[$key] = $state[$key] ?? '?';
}
echo "\n  Technische Angaben, falls etwas nicht stimmt (ohne Geheimnisse): " . json_encode($details) . "\n\n";

// --- Speichern -------------------------------------------------------------------

$file = __DIR__ . '/nuki.local.php';
if (is_file($file) && strtolower(ask('dev/nuki.local.php gibt es schon. Ersetzen? (j/n) ')) !== 'j') {
    stop('Es wurde nichts gespeichert.');
}

$name = preg_replace('/[^\p{L}\p{N} ._-]/u', '', $lock['name']);
$content = "<?php\n// Erstellt mit ./dev/start.sh einrichten. Enthält Zugangsdaten: nicht weitergeben.\n"
    . '// Schloss: ' . $name . "\n"
    . "define('NUKI_API_TOKEN', " . var_export($token, true) . ");\n"
    . "define('NUKI_LOCK_ID', " . var_export($lockId, true) . ");\n";

umask(0077);
@unlink($file);
if (file_put_contents($file, $content) === false) {
    stop('dev/nuki.local.php konnte nicht gespeichert werden.');
}

echo "Gespeichert in dev/nuki.local.php. Weiter mit:\n\n"
    . "  ./dev/start.sh echtes-schloss          am Computer testen\n"
    . "  ./dev/start.sh echtes-schloss handy    auf dem Handy im gleichen WLAN testen\n\n"
    . "Soll später auch die Website dieses Schloss bedienen: ./deploy.sh config, und dort eintragen:\n"
    . "  NUKI_LOCK_ID    $lockId\n"
    . "  NUKI_API_TOKEN  der Token von vorhin\n";
