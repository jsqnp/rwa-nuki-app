<?php
/*
 * Simuliert MiData und Nuki für lokale Tests. Nie auf den Webserver laden!
 *
 * http://localhost:8001 zeigt das Test-Pult: Störungen ein- und ausschalten,
 * das Schloss von Hand bedienen, jemandem die Rolle wegnehmen.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Europe/Zurich');

$people = [
    1 => ['Anna', 'Muster', 'Akela', 'Abteilungsleiter*in', 12345, 'Test-Abteilung', 'AL: Schloss und Admin-Bereich'],
    2 => ['Beat', 'Beispiel', 'Balu', 'Einheitsleiter*in', 200, 'Wolfsmeute', 'Leitung in Untergruppe: Schloss, kein Admin-Bereich'],
    3 => ['Carla', 'Test', 'Chip', 'Pfadi', 200, 'Wolfsmeute', 'falsche Rolle: kein Zugriff'],
    4 => ['Dario', 'Fremd', 'Dachs', 'Abteilungsleiter*in', 999, 'Andere Abteilung', 'andere Abteilung: kein Zugriff'],
    5 => ['Eva', 'Panne', 'Elster', 'Einheitsleiter*in', 300, 'Pfaditrupp', 'Störung beim Login: zuerst kein Zugriff, nach 10 Sekunden schon'],
    6 => ['Fritz', 'Haus', 'Fuchs', 'Heimverwalter*in', 12345, 'Test-Abteilung', 'Heimverwalter: nur Admin-Bereich, kein Schloss'],
    7 => ['Gabi', 'Gast', 'Gecko', 'Leitung', 400, 'Hausgruppe', 'Leitung der Hausgruppe: kein Zugriff, bis man die Gruppe hinzufügt'],
    8 => ['Hans', 'Heimlich', 'Hase', 'Selbstregistriert', 12345, 'Test-Abteilung', 'hat sich selbst eingetragen: nie Zugriff'],
];

// Feste Kennung und italienischer Name, wie im echten MiData
$roleClasses = [
    'Abteilungsleiter*in' => ['Group::Abteilung::Abteilungsleitung', 'Capo sezione'],
    'Einheitsleiter*in' => ['Group::Woelfe::Einheitsleitung', 'Capo muta'],
    'Heimverwalter*in' => ['Group::Abteilung::Heimverwaltung', 'Amministratore di casa'],
    'Pfadi' => ['Group::Pfadi::Pfadi', 'Esploratore'],
    'Leitung' => ['Group::InternesAbteilungsGremium::Leitung', 'Direzione'],
    'Selbstregistriert' => ['Group::Abteilung::Selbstregistriert', 'Autoregistrato'],
];

// Gruppen: Name, Art, Kennung, übergeordnete Gruppe
$groups = [
    1 => ['Pfadibewegung Test', 'Bund', 'Bund', null],
    12345 => ['Test-Abteilung', 'Abteilung', 'Abteilung', 1],
    999 => ['Andere Abteilung', 'Abteilung', 'Abteilung', 1],
    200 => ['Wolfsmeute', 'Wölfe', 'Woelfe', 12345],
    300 => ['Pfaditrupp', 'Pfadi', 'Pfadi', 12345],
    400 => ['Hausgruppe', 'Internes Gremium', 'InternesAbteilungsGremium', 12345],
    500 => ['<b>Vorstand</b> & Co.', 'Gremium', 'AbteilungsGremium', 12345],
];
$groupRoles = [
    'Bund' => ['MitarbeiterGs' => 'Mitarbeiter*in GS'],
    'Abteilung' => [
        'Abteilungsleitung' => 'Abteilungsleiter*in', 'AbteilungsleitungStv' => 'Abteilungsleiter*in Stv', 'Adressverwaltung' => 'Adressverwalter*in',
        'Heimverwaltung' => 'Heimverwalter*in', 'Kassier' => 'Kassier*in', 'Materialwart' => 'Materialwart*in', 'Passivmitglied' => 'Passivmitglied',
        'StufenleitungWoelfe' => 'Stufenleiter*in Wölfe', 'Selbstregistriert' => 'Selbstregistriert', 'NeueRolle' => 'Ganz neue Rolle',
    ],
    'Woelfe' => ['Einheitsleitung' => 'Einheitsleiter*in', 'Mitleitung' => 'Mitleiter*in', 'Leitwolf' => 'Leitwolf', 'Wolf' => 'Wolf'],
    'Pfadi' => ['Einheitsleitung' => 'Einheitsleiter*in', 'Mitleitung' => 'Mitleiter*in', 'Leitpfadi' => 'Leitpfadi', 'Pfadi' => 'Pfadi'],
    'InternesAbteilungsGremium' => ['Leitung' => 'Leitung', 'Mitglied' => 'Mitglied'],
    'AbteilungsGremium' => ['Leitung' => 'Leiter*in', 'Mitglied' => 'Mitglied', 'Selbstregistriert' => 'Selbstregistriert'],
];

$switches = [
    'motor' => 'Motor blockiert',
    'offline' => 'Schloss offline',
    'langsam' => 'Schloss antwortet sehr langsam (30 Sekunden)',
    'batterie' => 'Batterie fast leer',
    'sensor' => 'Türsensor vorhanden',
    'tuer' => 'Tür steht offen (braucht den Türsensor)',
    'ohne_status' => 'Token darf den Zustand nicht lesen',
    'ohne_log' => 'Token darf das Protokoll nicht lesen',
    'token' => 'Token ist ungültig',
    'viele' => 'Nuki meldet „zu viele Anfragen“',
    'weg' => 'Nuki ist gestört',
    'abbruch' => 'Befehl kommt an, aber Nuki meldet eine Zeitüberschreitung',
    'midata' => 'MiData ist gestört',
    'sprache' => 'MiData liefert die Rollennamen auf Italienisch',
    'adresse' => 'In der MiData ist die Redirect URI ohne „/index.php“ eingetragen',
    'rolle' => 'Allen die Rollen wegnehmen',
];

// ---------------------------------------------------------------------
// Zustand des Test-Schlosses
// ---------------------------------------------------------------------

$stateFile = sys_get_temp_dir() . '/nuki-dev-state.json';

function newWorld() {
    $log = [];
    $time = time() - 1800;
    $past = [
        [1, 0, 0, 'Nuki Web', 0], [2, 1, 0, '', 0], [1, 255, 0, 'Putzteam', 1], [2, 6, 0, '', 0], [1, 0, 0, 'Woody', 0],
        [2, 0, 1, 'Nuki Web', 0], [1, 1, 0, '', 0], [2, 2, 0, '', 0],
    ];
    for ($i = 0; $i < 75; $i++) {
        $p = $past[$i % count($past)];
        $log[] = ['time' => $time, 'action' => $p[0], 'trigger' => $p[1], 'state' => $p[2], 'name' => $p[3], 'source' => $p[4]];
        $time -= 3600 * (3 + $i % 7);
    }
    return ['switches' => [], 'state' => 1, 'pending' => null, 'log' => $log, 'requests' => 0, 'outage' => 0];
}

function loadWorld() {
    global $stateFile;
    $world = json_decode((string)@file_get_contents($stateFile), true);
    $world = is_array($world) ? $world : newWorld();

    // Läuft gerade eine Bedienung, ist sie nach ein paar Sekunden fertig.
    $pending = $world['pending'];
    $duration = !empty($world['switches']['langsam']) ? 30 : 3;
    if ($pending && time() - $pending['time'] >= $duration) {
        $blocked = !empty($world['switches']['motor']);
        $world['state'] = $blocked ? 254 : ($pending['action'] === 1 ? 3 : 1);
        array_unshift($world['log'], [
            'time' => $pending['time'] + $duration, 'action' => $pending['action'], 'trigger' => $pending['trigger'],
            'state' => $blocked ? 1 : 0, 'name' => $pending['name'], 'source' => 0,
        ]);
        $world['pending'] = null;
        saveWorld($world);
    }

    return $world;
}

function saveWorld($world) {
    global $stateFile;
    file_put_contents($stateFile, json_encode($world), LOCK_EX);
}

function sendJson($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Mit echtem Schloss im WLAN: Anmelden kann sich nur, wer den Code aus dem Terminal kennt.
$loginCode = (string)getenv('NUKI_DEV_CODE');
$host = getenv('NUKI_DEV_HOST') ?: 'localhost';
if (getenv('NUKI_DEV_REAL') === '1' && $host !== 'localhost' && strlen($loginCode) < 8) {
    http_response_code(500);
    exit('Der Code fehlt. Starte die App mit ./dev/start.sh');
}

/** Einmaliger Wert, mit dem das simulierte MiData eine Person an die App übergibt. */
function loginTicket($id) {
    global $loginCode;
    return 'code-' . $id . ($loginCode === '' ? '' : '-' . hash_hmac('sha256', 'person-' . $id, $loginCode));
}

$world = loadWorld();
$on = $world['switches'];

// ---------------------------------------------------------------------
// Test-Pult
// ---------------------------------------------------------------------

if ($path === '/') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $do = $_POST['do'] ?? '';
        if (isset($switches[$do])) {
            $world['switches'][$do] = empty($on[$do]);
            if ($do === 'motor' && $world['state'] === 254) {
                $world['state'] = 1;
            }
        } elseif ($do === 'hand') {
            $world['state'] = $world['state'] === 1 ? 3 : 1;
            array_unshift($world['log'], ['time' => time(), 'action' => $world['state'] === 1 ? 2 : 1, 'trigger' => 1, 'state' => 0, 'name' => '', 'source' => 0]);
        } elseif ($do === 'neu') {
            $world = newWorld();
        }
        saveWorld($world);
        header('Location: /');
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="icon" href="data:,"><title>Test-Pult</title>';
    echo '<body style="font-family:sans-serif;max-width:560px;margin:32px auto;padding:0 16px"><h1>Test-Pult</h1>';
    echo '<p>Schloss: <b>' . ($world['pending'] ? 'bewegt sich' : ([1 => 'geschlossen', 3 => 'offen', 254 => 'blockiert'][$world['state']] ?? '?')) . '</b>, Anfragen an Nuki: ' . (int)$world['requests'] . '</p>';
    echo '<form method="post"><p><button name="do" value="hand">Schloss von Hand drehen</button> <button name="do" value="neu">Alles zurücksetzen</button></p>';
    foreach ($switches as $key => $label) {
        echo '<p><button name="do" value="' . $key . '" style="min-width:5em">' . (empty($on[$key]) ? 'aus' : 'EIN') . '</button> ' . htmlspecialchars($label) . '</p>';
    }
    echo '</form><p><a href="http://' . htmlspecialchars($host) . ':8000/">Zur App</a></p>';
    exit;
}

// ---------------------------------------------------------------------
// MiData
// ---------------------------------------------------------------------

// Wie die echte MiData: Es geht nur mit genau der eingetragenen Adresse.
$registeredUri = empty($on['adresse']) ? '#/auth/midata(/|/index\.php)?$#D' : '#/auth/midata$#D';

if ($path === '/oauth/authorize') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="icon" href="data:,"><title>Test-MiData</title>';
    echo '<body style="font-family:sans-serif;max-width:560px;margin:32px auto;padding:0 16px"><h1>Test-MiData</h1>';
    if (!isset($_GET['pin']) && !preg_match($registeredUri, (string)($_GET['redirect_uri'] ?? ''))) {
        echo '<p>Der Weiterleitungs-URI in der Anfrage ist ungültig.</p>';
        exit;
    }
    if ($loginCode !== '') {
        $given = preg_replace('/\D/', '', (string)($_GET['pin'] ?? ''));
        if (!hash_equals($loginCode, $given)) {
            if ($given !== '') {
                sleep(1);
                echo '<p><b>Dieser Code stimmt nicht.</b></p>';
            }
            echo '<form><input type="hidden" name="state" value="' . htmlspecialchars((string)($_GET['state'] ?? '')) . '">'
                . '<p><label>Code aus dem Terminal<br><input name="pin" inputmode="numeric" autocomplete="off" autofocus style="font-size:1.5em;width:9em"></label></p>'
                . '<p><button style="font-size:1.2em">Weiter</button></p></form>';
            exit;
        }
    }
    echo '<p>Als wer möchtest du dich anmelden?</p>';
    // Feste Zieladresse, damit hier nichts anderes als die lokale App angesteuert wird.
    $callback = 'http://' . $host . ':8000/auth/midata/index.php?';
    foreach ($people as $id => $p) {
        $url = $callback . http_build_query(['code' => loginTicket($id), 'state' => $_GET['state'] ?? '']);
        echo '<p><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars("$p[0] $p[1] v/o $p[2]") . '</a><br>' . htmlspecialchars("$p[3], $p[5]. $p[6]") . '</p>';
    }
    echo '<p><a href="' . htmlspecialchars($callback . http_build_query(['error' => 'access_denied', 'state' => $_GET['state'] ?? ''])) . '">Abbrechen</a></p>';
    exit;
}

$isMidata = strncmp($path, '/oauth/', 7) === 0 || preg_match('#^/de/groups/#', $path);
if ($isMidata && !empty($on['midata'])) {
    sendJson(['error' => 'Simulierte Störung'], 503);
}

if ($path === '/oauth/token') {
    if (($_POST['client_id'] ?? '') !== 'test' || ($_POST['client_secret'] ?? '') !== 'test') {
        sendJson(['error' => 'invalid_client'], 401);
    }
    $isRefresh = ($_POST['grant_type'] ?? '') === 'refresh_token';
    $given = (string)($isRefresh ? $_POST['refresh_token'] ?? '' : $_POST['code'] ?? '');
    $isValid = preg_match($isRefresh ? '/^refresh-(\d+)$/D' : '/^code-(\d+)/', $given, $m) && isset($people[(int)$m[1]])
        && ($isRefresh || preg_match($registeredUri, (string)($_POST['redirect_uri'] ?? '')));
    if (!$isValid || (!$isRefresh && !hash_equals(loginTicket((int)$m[1]), $given))) {
        sleep(1); // Raten lohnt sich nicht.
        sendJson(['error' => 'invalid_grant'], 400);
    }
    if ((int)$m[1] === 5 && !$isRefresh) {
        $world['outage'] = time();
        saveWorld($world);
    }
    sendJson(['access_token' => 'access-' . $m[1], 'token_type' => 'Bearer', 'expires_in' => 7200, 'refresh_token' => 'refresh-' . $m[1], 'scope' => 'with_roles groups', 'created_at' => time()]);
}

if ($path === '/oauth/profile' || $isMidata) {
    $id = preg_match('/^Bearer access-(\d+)$/', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m) ? (int)$m[1] : 0;
    if (!isset($people[$id])) {
        sendJson(['error' => 'unauthorized'], 401);
    }
}

if ($path === '/oauth/profile') {
    $p = $people[$id];
    sendJson([
        'id' => $id, 'email' => strtolower($p[0]) . '@example.org', 'first_name' => $p[0], 'last_name' => $p[1], 'nickname' => $p[2],
        'address' => 'Testweg 1', 'birthday' => '1990-01-01', 'language' => 'de',
        'roles' => empty($on['rolle']) ? [['group_id' => $p[4], 'group_name' => $p[5], 'role_class' => $roleClasses[$p[3]][0], 'role_name' => empty($on['sprache']) ? $p[3] : $roleClasses[$p[3]][1], 'permissions' => []]] : [],
    ]);
}

if (preg_match('#^/de/groups/(\d+)\.json$#', $path, $m)) {
    $groupId = (int)$m[1];
    if ($groupId === 300 && time() - $world['outage'] < 10) {
        sendJson(['error' => 'Simulierte Störung'], 500);
    }
    if (!isset($groups[$groupId])) {
        sendJson(['error' => 'not found'], 404);
    }
    $describe = function ($id) use ($groups) {
        return ['id' => (string)$id, 'name' => $groups[$id][0], 'group_type' => $groups[$id][1]];
    };
    $hierarchy = [];
    for ($id = $groupId; $id !== null; $id = $groups[$id][3]) {
        array_unshift($hierarchy, $id);
    }
    $children = array_keys(array_filter($groups, function ($group) use ($groupId) {
        return $group[3] === $groupId;
    }));
    [$name, $type, $class, $parent] = $groups[$groupId];
    $roles = [];
    foreach ($groupRoles[$class] as $role => $label) {
        $roles[] = ['name' => $label, 'role_class' => 'Group::' . $class . '::' . $role];
    }
    $links = ['layer_group' => '12345', 'hierarchies' => array_map('strval', $hierarchy)];
    if ($parent !== null) {
        $links['parent'] = (string)$parent;
    }
    if ($children !== []) {
        $links['children'] = array_map('strval', $children);
    }
    sendJson([
        'groups' => [[
            'id' => (string)$groupId, 'type' => 'groups', 'group_type' => $type, 'layer' => in_array($class, ['Abteilung', 'Bund'], true),
            'name' => $name, 'available_roles' => $roles, 'links' => $links,
        ]],
        'linked' => [
            'people' => [['id' => '77', 'first_name' => 'Kontakt', 'last_name' => 'Person', 'address' => 'Privatweg 7']],
            'groups' => array_map($describe, array_values(array_unique(array_merge($hierarchy, $children)))),
        ],
    ]);
}

// ---------------------------------------------------------------------
// Nuki
// ---------------------------------------------------------------------

$lockNames = [1 => 'Leitenden-Raum', 2 => 'Test-Schloss', 3 => 'Klingel', 5 => 'Materialraum'];

// Welcher Token sieht welche Geräte?
$tokens = ['test' => [1, 2, 3], 'zweiter-token' => [5], 'langer-geheimer-token-1234567890-wxyz' => [1, 2], 'nur-klingel' => [3], 'leeres-konto' => []];
$token = preg_replace('/^Bearer /', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');

/** Ein Schloss, so wie es die Nuki Web API liefert. */
function describeSmartlock($id, $world) {
    global $lockNames;
    $on = $world['switches'];
    $pending = $world['pending'];
    $moving = $pending && time() - $pending['time'] >= 1;
    return [
        'smartlockId' => $id, 'accountId' => 1, 'type' => $id === 3 ? 2 : 4, 'authId' => 2, 'name' => $lockNames[$id] ?? 'Schloss', 'favorite' => true,
        'state' => [
            'mode' => 2, 'state' => $moving ? ($pending['action'] === 1 ? 2 : 4) : $world['state'], 'trigger' => 0,
            'lastAction' => $world['log'][0]['action'], 'batteryCritical' => !empty($on['batterie']), 'batteryCharging' => false,
            'batteryCharge' => !empty($on['batterie']) ? 8 : 82, 'keypadBatteryCritical' => false, 'doorsensorBatteryCritical' => false,
            'doorState' => empty($on['sensor']) ? 0 : (empty($on['tuer']) ? 2 : 3), 'ringToOpenTimer' => 0, 'nightMode' => false,
        ],
        'firmwareVersion' => 263680, 'hardwareVersion' => 2818, 'serverState' => empty($on['offline']) ? 0 : 4, 'adminPinState' => 0,
    ];
}

if ($path === '/smartlock') {
    if (!empty($on['weg'])) {
        sendJson(['detailMessage' => 'Simulierte Störung'], 503);
    }
    if (!isset($tokens[$token]) || !empty($on['token']) || !empty($on['ohne_status'])) {
        sendJson(['detailMessage' => 'Your access token is not authorized'], 401);
    }
    sendJson(array_map(function ($id) use ($world) {
        return describeSmartlock($id, $world);
    }, $tokens[$token]));
}

if (preg_match('#^/smartlock/(\d+)(/.*)?$#', $path, $m)) {
    $world['requests']++;
    saveWorld($world);
    $rest = $m[2] ?? '';
    $isAction = $_SERVER['REQUEST_METHOD'] === 'POST';

    if (!empty($on['weg'])) {
        sendJson(['detailMessage' => 'Simulierte Störung'], 503);
    }
    if (!empty($on['viele'])) {
        header('Retry-After: 20');
        sendJson(['detailMessage' => 'Too many requests'], 429);
    }
    if (!isset($tokens[$token]) || !empty($on['token'])) {
        sendJson(['detailMessage' => 'Your access token is not authorized'], 401);
    }
    if (!in_array((int)$m[1], $tokens[$token], true)) {
        sendJson(['detailMessage' => 'Not found'], 404);
    }

    if ($isAction && preg_match('#^/action/(unlock|lock)$#', $rest, $a)) {
        $action = $a[1] === 'unlock' ? 1 : 2;
        error_log('*** SCHLOSS (simuliert): ' . ($action === 1 ? 'ÖFFNEN' : 'SCHLIESSEN') . ' ***');
        if (empty($on['offline'])) {
            $world['pending'] = ['time' => time(), 'action' => $action, 'trigger' => 0, 'name' => 'Nuki Web'];
            saveWorld($world);
        }
        if (!empty($on['abbruch'])) {
            sendJson(['detailMessage' => 'Gateway timeout'], 504);
        }
        http_response_code(204);
        exit;
    }

    if (!$isAction && $rest === '/log') {
        if (!empty($on['ohne_log'])) {
            sendJson(['detailMessage' => 'Insufficient scope'], 403);
        }
        $until = isset($_GET['toDate']) ? strtotime($_GET['toDate']) : PHP_INT_MAX;
        $rows = [];
        foreach ($world['log'] as $i => $entry) {
            if ($entry['time'] <= $until && count($rows) < min(50, (int)($_GET['limit'] ?? 20))) {
                $rows[] = [
                    'id' => substr(md5($entry['time'] . $entry['action'] . $entry['trigger']), 0, 24), 'smartlockId' => (int)$m[1], 'deviceType' => 4,
                    'authId' => 'abc', 'name' => $entry['name'], 'action' => $entry['action'], 'trigger' => $entry['trigger'],
                    'state' => $entry['state'], 'autoUnlock' => false, 'date' => gmdate('Y-m-d\TH:i:s', $entry['time']) . '.250Z', 'source' => $entry['source'],
                ];
            }
        }
        sendJson($rows);
    }

    if (!$isAction && $rest === '') {
        if (!empty($on['ohne_status'])) {
            sendJson(['detailMessage' => 'Insufficient scope'], 403);
        }
        sendJson(describeSmartlock((int)$m[1], $world));
    }
}

sendJson(['error' => 'Unbekannte Adresse'], 404);
