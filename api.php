<?php
/*
 * Schnittstelle zwischen der Web-App im Handy (assets/app.js) und dem Server.
 *
 * GET  api.php?action=status             Zustand, Batterie, letzte Bedienung
 * POST api.php?action=unlock | lock      Öffnen oder Schliessen auslösen
 * GET  api.php?action=operation&id=...   Ist die ausgelöste Bedienung fertig?
 * GET  api.php?action=log&scope=mine     eigenes Log
 * GET  api.php?action=log&scope=all      Log aller Personen           (nur Admin)
 * GET  api.php?action=log&scope=device   Protokoll des Schlosses      (nur Admin)
 * GET  api.php?action=system             Funktioniert alles?          (nur Admin)
 */
require_once __DIR__ . '/app.php';

define('LOG_PAGE_SIZE', 30);

function respond(array $data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail($status, $code, $message) {
    respond(['error' => $code, 'message' => $message], $status);
}

/** Ein Eintrag aus dem App-Log für die Anzeige. */
function presentLogEntry(array $entry, $showNames) {
    $result = $entry['result'] ?? null;
    $row = [
        'time' => $entry['time'],
        'action' => $entry['action'],
        'result' => $result ?? 'open',
        'message' => $result === null && time() - $entry['time'] > NUKI_OPERATION_TIMEOUT
            ? 'Resultat nicht bestätigt'
            : (string)($entry['message'] ?? ''),
    ];

    if ($showNames) {
        $row['who'] = logPersonName($entry);
        $row['full_name'] = (string)($entry['user_name'] ?? '');
    }

    return $row;
}

/** Eine Seite aus dem Protokoll des Schlosses, mit den Namen aus dem App-Log. */
function deviceLogPage($before) {
    $page = ctype_digit($before) ? nukiLogUntil((int)$before, LOG_PAGE_SIZE) : nukiLog(time() - 15);
    $entries = $page['entries'];
    $times = array_column($entries, 'time');
    $matches = $times === [] ? [] : matchNukiEntries($entries, readLogBetween(min($times) - 90, max($times) + 5));

    $rows = [];
    foreach ($entries as $entry) {
        $person = $matches[$entry['id']] ?? null;
        $failure = describeNukiLogState($entry['state']);
        $rows[] = [
            'id' => $entry['id'], // Die App lässt Einträge weg, die sie schon zeigt.
            'time' => $entry['time'],
            'action' => nukiActionName($entry['action']) ?? 'other',
            'text' => describeNukiLogAction($entry['action'], $failure !== null),
            'result' => $failure === null ? 'ok' : 'failed',
            'message' => (string)$failure,
            'who' => $person !== null ? logPersonName($person) : $entry['name'],
            'how' => $person !== null ? 'über die App' : describeNukiLogTrigger($entry),
        ];
    }

    $last = end($entries);
    return [
        'entries' => $rows,
        'next' => count($entries) >= LOG_PAGE_SIZE && $last !== false ? (string)$last['time'] : null,
        'problem' => $page['error'] === null ? null : describeLogProblem($page['error']),
    ];
}

function describeLogProblem($error) {
    if ($error === 'forbidden') {
        return 'Dem Nuki-API-Token fehlt das Recht, Aktivitätsprotokolle zu lesen. Unter „System“ steht, wie du es ergänzt.';
    }
    return describeNukiError($error);
}

/** Selbsttest für den Admin-Bereich: Was geht, was nicht, und was ist zu tun? */
function systemReport() {
    $status = nukiStatus(5, true);
    $log = nukiLog(time() - 5, true);
    $lock = $status['lock'];
    $newToken = 'Öffne web.nuki.io, Menü „API“, und erstelle einen neuen Token. Trage ihn in der config.php bei NUKI_API_TOKEN ein.';
    $rights = 'Er braucht diese Rechte: Geräte ansehen, Geräte bedienen, Aktivitätsprotokolle ansehen.';
    $checks = [];

    if ($status['error'] === null) {
        $checks[] = ['ok' => true, 'title' => 'Zustand und Batterie werden gelesen', 'text' => ''];
    } elseif ($status['error'] === 'forbidden') {
        $checks[] = ['ok' => false, 'title' => 'Nuki lässt die App den Zustand nicht lesen (HTTP ' . $status['http'] . ')',
            'text' => 'Der Token ist ungültig, oder ihm fehlt ein Recht. ' . $newToken . ' ' . $rights
                . ' Gut zu wissen: Ändert jemand das Passwort bei Nuki Web, werden alle Tokens ungültig.'];
    } elseif ($status['error'] === 'not_found') {
        $checks[] = ['ok' => false, 'title' => 'Nuki kennt dieses Schloss nicht (HTTP 404)',
            'text' => 'Prüfe NUKI_LOCK_ID in der config.php. Du findest die Nummer in Nuki Web in der Adresszeile, wenn du das Schloss öffnest.'];
    } else {
        $checks[] = ['ok' => false, 'title' => 'Zustand kann gerade nicht gelesen werden',
            'text' => describeNukiError($status['error']) . ($status['http'] ? ' (HTTP ' . $status['http'] . ')' : '')];
    }

    if ($status['error'] === null && $lock !== null) {
        $checks[] = [
            'ok' => $lock['connection'] === 'ok',
            'title' => $lock['connection'] === 'ok' ? 'Das Schloss ist mit Nuki verbunden' : 'Das Schloss ist nicht mit Nuki verbunden',
            'text' => $lock['connection'] === 'ok' ? '' : ($lock['connection'] === 'offline'
                ? 'Prüfe vor Ort das WLAN oder die Nuki Bridge und die Batterien.'
                : 'Schalte in der Nuki-App beim Schloss „Nuki Web“ aus und wieder ein.'),
        ];
    }

    if ($log['error'] === null) {
        $checks[] = ['ok' => true, 'title' => 'Das Protokoll des Schlosses wird gelesen', 'text' => ''];
    } elseif ($log['error'] === 'forbidden' && $status['error'] === null) {
        $checks[] = ['ok' => false, 'title' => 'Dem Token fehlt das Recht für das Protokoll (HTTP ' . $log['http'] . ')',
            'text' => 'Ohne dieses Recht siehst du nur, was über die App bedient wurde, aber nichts von Hand oder am Keypad. ' . $newToken . ' ' . $rights];
    } elseif ($log['error'] !== 'forbidden') {
        $checks[] = ['ok' => false, 'title' => 'Protokoll des Schlosses kann gerade nicht gelesen werden', 'text' => describeNukiError($log['error'])];
    }

    $canStore = storageDirectory('log') !== null && writeStore('selftest', ['time' => time()]);
    $checks[] = $canStore
        ? ['ok' => true, 'title' => 'Das Log der App wird gespeichert', 'text' => '']
        : ['ok' => false, 'title' => 'Das Log der App kann nicht gespeichert werden',
            'text' => 'Der Ordner data/ auf dem Webserver ist nicht beschreibbar. Lege ihn mit deinem FTP-Programm an und gib ihm die Rechte 755 oder 775.'];

    $admins = [];
    foreach (getAdminRules() as $rule) {
        $roles = $rule['allowed_roles'] ?? [];
        $admins[] = ($roles ? implode(', ', $roles) : 'Alle Rollen')
            . ' in der MiData-Gruppe ' . (int)($rule['layer_group_id'] ?? 0)
            . (!empty($rule['include_subgroups']) ? ' und ihren Untergruppen' : '');
    }

    return [
        'checks' => $checks,
        'lock' => $lock,
        'fetched_at' => $status['fetched_at'],
        'admins' => $admins,
        'is_private' => strpos((string)@file_get_contents(__DIR__ . '/config.php'), '// PRIVAT: ') !== false,
        'retention' => logRetentionText(),
        'php' => PHP_VERSION,
    ];
}

// ---------------------------------------------------------------------

$action = (string)($_GET['action'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if (!keepLoginFresh()) {
    fail(401, 'login', 'Deine Anmeldung ist abgelaufen.');
}

$access = currentAccess();
if ($access['lock'] === null && $access['admin'] === null) {
    fail(403, 'access', 'Du hast keinen Zugriff auf dieses Schloss.');
}

if ($isPost) {
    if (!hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        fail(403, 'csrf', 'Die Seite ist veraltet. Lade sie neu und versuche es nochmals.');
    }

    if ($action !== 'unlock' && $action !== 'lock') {
        fail(400, 'action', 'Unbekannte Bedienung.');
    }

    if ($access['lock'] === null) {
        fail(403, 'access', 'Du darfst das Schloss nicht bedienen.');
    }

    ignore_user_abort(true);
    $operation = startOperation($action, currentPerson());

    // Die letzten Bedienungen merken, damit nur die gleiche Person das Resultat abfragen kann.
    $_SESSION['operations'] = array_slice([$operation['id'] => $operation] + ($_SESSION['operations'] ?? []), 0, 5, true);

    respond([
        'id' => $operation['id'],
        'result' => $operation['result'] ?? 'open',
        'message' => $operation['message'] ?? '',
    ]);
}

if ($action === 'operation') {
    $id = (string)($_GET['id'] ?? '');
    $operation = $_SESSION['operations'][$id] ?? null;
    if ($operation === null) {
        fail(404, 'operation', 'Diese Bedienung ist nicht bekannt.');
    }

    $operation = checkOperation($operation);
    $_SESSION['operations'][$id] = $operation;

    respond([
        'id' => $id,
        'result' => $operation['result'] ?? 'open',
        'message' => $operation['message'] ?? '',
        'status' => statusForDisplay(storedNukiStatus(), storedNukiLog()['entries'], $access['admin'] !== null),
    ]);
}

// Ab hier wird nur noch gelesen: Session freigeben, damit andere Anfragen nicht warten müssen.
session_write_close();

if ($action === 'status') {
    // Tippt jemand auf "Stand", darf der Zustand höchstens 10 statt 30 Sekunden alt sein.
    $status = nukiStatus(isset($_GET['fresh']) ? 10 : NUKI_STATUS_SECONDS);
    $log = nukiLog($status['changed_at']);
    respond(statusForDisplay($status, $log['entries'], $access['admin'] !== null) + [
        'can_operate' => $access['lock'] !== null,
        'is_admin' => $access['admin'] !== null,
    ]);
}

if ($action === 'log') {
    $scope = (string)($_GET['scope'] ?? 'mine');
    $before = (string)($_GET['before'] ?? '');

    if ($scope === 'mine') {
        $page = readLog($_SESSION['user_id'], LOG_PAGE_SIZE, $before);
        respond([
            'entries' => array_map(function ($entry) {
                return presentLogEntry($entry, false);
            }, $page['entries']),
            'next' => $page['next'],
        ]);
    }

    if ($access['admin'] === null) {
        fail(403, 'access', 'Diesen Bereich sehen nur Admins.');
    }

    if ($scope === 'device') {
        respond(deviceLogPage($before));
    }

    $page = readLog(null, LOG_PAGE_SIZE, $before);
    respond([
        'entries' => array_map(function ($entry) {
            return presentLogEntry($entry, true);
        }, $page['entries']),
        'next' => $page['next'],
    ]);
}

if ($action === 'system') {
    if ($access['admin'] === null) {
        fail(403, 'access', 'Diesen Bereich sehen nur Admins.');
    }
    respond(systemReport());
}

fail(400, 'action', 'Unbekannte Anfrage.');
