<?php
/*
 * Nuki Web API: Zustand, Batterie, letzte Bedienung, Öffnen und Schliessen.
 * Beschreibung der Schnittstelle: https://api.nuki.io
 *
 * Nuki bittet darum, nicht öfter als alle 30 Sekunden nachzufragen. Darum gilt:
 *  - Alle Personen teilen sich die gleiche, kurz gespeicherte Antwort (privat/data/nuki-status.php).
 *  - Nur direkt nach dem Öffnen oder Schliessen wird einige Male schneller gefragt.
 *  - Meldet Nuki "zu viele Anfragen", macht die App eine immer längere Pause.
 *  - Der Befehl "sync" wird nie benutzt, weil er die Batterie des Schlosses leert.
 */

define('NUKI_STATUS_SECONDS', 30);
define('NUKI_LOG_SECONDS', 120);
define('NUKI_OPERATION_TIMEOUT', 40);

// ---------------------------------------------------------------------
// Anfragen
// ---------------------------------------------------------------------

function nukiToken() {
    return (string)setting('NUKI_API_TOKEN', '');
}

function nukiLockId() {
    return (string)setting('NUKI_LOCK_ID', '');
}

/**
 * Gibt ['ok' => bool, 'http' => Statuscode, 'data' => Antwort, 'error' => Kürzel oder null, 'retry_after' => Sekunden] zurück.
 * $token: ein anderer als der gespeicherte, um ihn zu prüfen.
 */
function nukiRequest($method, $path, array $query = [], $token = null) {
    $retryAfter = 0;
    $url = rtrim((string)setting('NUKI_API_BASE_URL', 'https://api.nuki.io'), '/') . $path;
    if ($query !== []) {
        $url .= '?' . http_build_query($query);
    }

    $options = [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . ($token ?? nukiToken())],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'RWA-Nuki-App/2.0',
        CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$retryAfter) {
            if (preg_match('/^retry-after:\s*(\d+)/i', $line, $match)) {
                $retryAfter = (int)$match[1];
            }
            return strlen($line);
        },
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = '';
    }

    $curl = curl_init();
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $timedOut = curl_errno($curl) === 28; // 28 = Zeit abgelaufen

    if ($body === false) {
        error_log('Nuki nicht erreichbar: ' . curl_error($curl));
        $http = 0;
    }

    $ok = $http >= 200 && $http < 300;
    return [
        'ok' => $ok,
        'http' => $http,
        'data' => $ok ? json_decode($body, true) : null,
        'error' => $ok ? null : nukiErrorCode($http, $timedOut),
        'retry_after' => $retryAfter,
    ];
}

function nukiErrorCode($http, $timedOut) {
    $codes = [
        401 => 'forbidden',
        402 => 'unpaid',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'not_allowed',
        409 => 'busy',
        423 => 'busy',
        429 => 'rate_limited',
        502 => 'timeout', // Der Befehl kann trotzdem beim Schloss angekommen sein.
        504 => 'timeout',
    ];

    if ($http === 0) {
        return $timedOut ? 'timeout' : 'unreachable';
    }

    return $codes[$http] ?? ($http >= 500 ? 'unreachable' : 'rejected');
}

/** Fehler in Worten für alle, die das Schloss bedienen. */
function describeNukiError($code) {
    $texts = [
        'forbidden' => 'Nuki lehnt den Zugang der App ab. Bitte melde es der Person, die die App betreut.',
        'unpaid' => 'Das Nuki-Konto ist gesperrt. Bitte melde es der Person, die die App betreut.',
        'not_found' => 'Nuki kennt dieses Schloss nicht. Bitte melde es der Person, die die App betreut.',
        'not_allowed' => 'Nuki erlaubt diese Bedienung nicht. Bitte melde es der Person, die die App betreut.',
        'busy' => 'Das Schloss ist gerade beschäftigt. Versuche es in ein paar Sekunden nochmals.',
        'rate_limited' => 'Nuki hat gerade zu viele Anfragen. Versuche es in einer Minute nochmals.',
        'timeout' => 'Nuki antwortet nicht. Prüfe vor Ort, ob sich das Schloss bewegt hat.',
        'unreachable' => 'Nuki ist gerade nicht erreichbar. Versuche es in ein paar Minuten nochmals.',
    ];

    return $texts[$code] ?? 'Nuki hat die Anfrage abgelehnt. Versuche es nochmals.';
}

// ---------------------------------------------------------------------
// Schloss auswählen
// ---------------------------------------------------------------------

/** Entfernt, was beim Kopieren gern mitkommt. Gibt '' zurück, wenn es kein Token sein kann. */
function cleanNukiToken($token) {
    $token = is_string($token) ? preg_replace('/^Bearer\s+/i', '', trim($token)) : '';
    return preg_match('#^[A-Za-z0-9._~+/=-]{4,2000}$#D', $token) ? $token : '';
}

/**
 * Alle Schlösser, die ein Token sieht. Bewegt nichts.
 * Gibt ['locks' => [...], 'can_read_log' => bool] oder ['error' => Meldung] zurück.
 */
function listNukiLocks($token) {
    if ($token === '') {
        return ['error' => 'Das sieht nicht wie ein Token aus. Kopiere ihn auf web.nuki.io nochmals vollständig.'];
    }

    $response = nukiRequest('GET', '/smartlock', [], $token);
    if ($response['error'] === 'forbidden') {
        return ['error' => 'Nuki lehnt den Token ab. Hast du ihn vollständig kopiert, und hat er das Recht, Geräte anzusehen? '
            . 'Nach einer Passwortänderung bei Nuki Web braucht es einen neuen Token.'];
    }
    if (!$response['ok'] || !is_array($response['data'])) {
        return ['error' => describeNukiError($response['error'])];
    }

    $locks = [];
    foreach ($response['data'] as $device) {
        if (is_array($device) && isset($device['smartlockId'])) {
            $lock = normalizeNukiLock($device);
            $isOpener = (int)($device['type'] ?? 0) === 2;
            $locks[] = [
                'id' => (string)$device['smartlockId'],
                'name' => $lock['name'] !== '' ? $lock['name'] : 'Schloss ohne Namen',
                'text' => $isOpener ? 'Nuki Opener: geht mit dieser App nicht' : describeNukiLock($lock),
                'usable' => !$isOpener,
            ];
        }
    }

    $usable = array_filter($locks, function ($lock) {
        return $lock['usable'];
    });
    if ($usable === []) {
        return ['error' => 'In diesem Nuki-Web-Konto ist kein Schloss, das die App bedienen kann. '
            . 'Aktiviere in der Nuki-App beim Schloss „Nuki Web“, mit dem gleichen Konto, in dem du den Token erstellt hast.'];
    }

    $log = nukiRequest('GET', '/smartlock/' . rawurlencode(reset($usable)['id']) . '/log', ['limit' => 1], $token);
    return ['locks' => $locks, 'can_read_log' => $log['error'] !== 'forbidden'];
}

/** Zustand in Worten, z. B. "geschlossen, Batterie 82 %" */
function describeNukiLock(array $lock) {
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

// ---------------------------------------------------------------------
// Zustand und Batterie
// ---------------------------------------------------------------------

/** Übersetzt die Antwort von Nuki in das, was die App braucht. */
function normalizeNukiLock(array $raw) {
    $state = is_array($raw['state'] ?? null) ? $raw['state'] : [];
    $isOpener = (int)($raw['type'] ?? 0) === 2; // Der Nuki Opener kennt andere Zustände.
    $states = [
        0 => 'uncalibrated',
        1 => 'locked',
        2 => 'unlocking',
        3 => 'unlocked',
        4 => 'locking',
        5 => 'unlocked', // Falle gezogen
        6 => 'unlocked', // Lock 'n' Go: schliesst danach selbst
        7 => 'unlocking',
        254 => 'blocked',
    ];
    $connections = [0 => 'ok', 4 => 'offline'];
    $doors = [2 => 'closed', 3 => 'open'];
    $charge = isset($state['batteryCharge']) ? (int)$state['batteryCharge'] : null;
    $critical = !empty($state['batteryCritical']);

    return [
        'name' => trim((string)($raw['name'] ?? '')),
        'state' => $isOpener ? 'unknown' : ($states[(int)($state['state'] ?? 255)] ?? 'unknown'),
        'connection' => $connections[(int)($raw['serverState'] ?? 0)] ?? 'unlinked',
        'door' => $doors[(int)($state['doorState'] ?? 0)] ?? null,
        'battery' => [
            // 0 % ohne Warnung heisst: Dieses Modell meldet keinen Wert.
            'percent' => $charge === null || ($charge === 0 && !$critical) ? null : max(0, min(100, $charge)),
            'critical' => $critical,
            'charging' => !empty($state['batteryCharging']),
            'keypad_critical' => !empty($state['keypadBatteryCritical']),
            'doorsensor_critical' => !empty($state['doorsensorBatteryCritical']),
        ],
    ];
}

/**
 * Kennzeichen für gespeicherte Antworten. Wählt jemand ein anderes Schloss oder
 * einen neuen Token, gelten die alten Antworten nicht mehr.
 */
function nukiCacheKey() {
    return substr(hash('sha256', nukiLockId() . '|' . nukiToken()), 0, 16);
}

function readNukiStore($name) {
    $store = readStore($name);
    return ($store['key'] ?? '') === nukiCacheKey() ? $store : [];
}

/**
 * Hat jemand über die App geöffnet oder geschlossen, nachdem (oder kurz bevor) die Antwort geholt wurde?
 * Dann stimmt die gespeicherte Antwort wahrscheinlich nicht mehr.
 */
function isOutdatedByOperation($fetchedAt) {
    $operation = readNukiStore('last-operation');
    return $fetchedAt < (int)($operation['time'] ?? 0) + 10;
}

/** Zuletzt gespeicherter Stand, ohne bei Nuki nachzufragen. */
function storedNukiStatus() {
    return readNukiStore('nuki-status') + [
        'fetched_at' => 0,   // letzte erfolgreiche Antwort
        'changed_at' => 0,   // letzte Änderung des Zustands
        'lock' => null,
        'error' => null,
        'http' => 0,
        'failures' => 0,
        'retry_at' => 0,
    ];
}

/**
 * Zustand des Schlosses, weniger als $maxAge Sekunden alt (wenn Nuki antwortet).
 * $force: auch nach einem Fehler sofort neu fragen, ausser bei "zu viele Anfragen".
 */
function nukiStatus($maxAge = NUKI_STATUS_SECONDS, $force = false) {
    $isUsable = function ($status) use ($maxAge, $force) {
        if (time() < $status['retry_at'] && (!$force || $status['error'] === 'rate_limited')) {
            return true;
        }
        $limit = isOutdatedByOperation($status['fetched_at']) ? min(3, $maxAge) : $maxAge;
        return $status['error'] === null && time() - $status['fetched_at'] < $limit;
    };

    $status = storedNukiStatus();
    if ($isUsable($status)) {
        return $status;
    }

    $refresh = function () use ($isUsable) {
        $previous = storedNukiStatus();
        if ($isUsable($previous)) {
            return $previous; // Jemand anderes hat gerade eben nachgefragt.
        }

        $response = nukiRequest('GET', '/smartlock/' . rawurlencode(nukiLockId()));
        $now = time();

        if ($response['ok'] && is_array($response['data'])) {
            $lock = normalizeNukiLock($response['data']);
            $changed = !is_array($previous['lock']) || $previous['lock']['state'] !== $lock['state'];
            $status = [
                'fetched_at' => $now,
                'changed_at' => $changed ? $now : $previous['changed_at'],
                'lock' => $lock,
                'error' => null,
                'http' => $response['http'],
                'failures' => 0,
                'retry_at' => 0,
            ] + $previous;
        } else {
            $failures = min(8, $previous['failures'] + 1);
            $status = [
                'error' => $response['error'] ?? 'rejected',
                'http' => $response['http'],
                'failures' => $failures,
                'retry_at' => $now + nukiPause($response, $failures),
            ] + $previous;
        }

        writeStore('nuki-status', ['key' => nukiCacheKey()] + $status);
        return $status;
    };

    // Fragt gerade schon jemand anderes, reicht der gespeicherte Stand, ausser er stimmt sicher nicht mehr.
    $isRecent = time() - $status['fetched_at'] < 120 && $maxAge >= NUKI_STATUS_SECONDS
        && !isOutdatedByOperation($status['fetched_at']);
    return withStoreLock('nuki-status', $refresh, $isRecent ? function () use ($status) {
        return $status;
    } : null);
}

/** Wie viele Sekunden nach einem Fehler nicht mehr gefragt wird. Wird mit jedem Fehler länger. */
function nukiPause(array $response, $failures) {
    if ($response['error'] === 'rate_limited') {
        return max($response['retry_after'], min(900, 60 * 2 ** ($failures - 1)));
    }

    if (in_array($response['error'], ['forbidden', 'unpaid', 'not_found', 'not_allowed'], true)) {
        return 60;
    }

    return min(120, 5 * 2 ** ($failures - 1));
}

// ---------------------------------------------------------------------
// Protokoll des Schlosses (enthält auch Bedienung von Hand, Keypad, Nuki-App)
// ---------------------------------------------------------------------

function normalizeNukiLogEntry(array $raw) {
    return [
        'id' => (string)($raw['id'] ?? ''),
        'time' => (int)strtotime((string)($raw['date'] ?? '')),
        'action' => (int)($raw['action'] ?? 0),
        'trigger' => (int)($raw['trigger'] ?? 0),
        'state' => (int)($raw['state'] ?? 0),
        'source' => (int)($raw['source'] ?? 0),
        'name' => trim((string)($raw['name'] ?? '')),
    ];
}

function normalizeNukiLogEntries($data) {
    $entries = array_map('normalizeNukiLogEntry', array_values(array_filter(is_array($data) ? $data : [], 'is_array')));
    usort($entries, function ($a, $b) {
        return $b['time'] <=> $a['time'];
    });
    return $entries;
}

/** Zuletzt gespeicherte Einträge, ohne bei Nuki nachzufragen. */
function storedNukiLog() {
    return readNukiStore('nuki-log') + [
        'fetched_at' => 0,
        'entries' => [],
        'error' => null,
        'http' => 0,
        'failures' => 0,
        'retry_at' => 0,
    ];
}

/** Die neuesten Einträge. $newerThan: Einträge, die vor diesem Zeitpunkt geladen wurden, gelten als veraltet. */
function nukiLog($newerThan = 0, $force = false) {
    $isUsable = function ($log) use ($newerThan, $force) {
        if (time() < $log['retry_at'] && (!$force || $log['error'] === 'rate_limited')) {
            return true;
        }
        $limit = isOutdatedByOperation($log['fetched_at']) ? 3 : NUKI_LOG_SECONDS;
        return $log['error'] === null && time() - $log['fetched_at'] < $limit && $log['fetched_at'] >= $newerThan;
    };

    $log = storedNukiLog();
    if ($isUsable($log)) {
        return $log;
    }

    return withStoreLock('nuki-log', function () use ($isUsable) {
        $previous = storedNukiLog();
        if ($isUsable($previous)) {
            return $previous;
        }

        $response = nukiRequest('GET', '/smartlock/' . rawurlencode(nukiLockId()) . '/log', ['limit' => 30]);
        $now = time();

        if ($response['ok'] && is_array($response['data'])) {
            $log = [
                'fetched_at' => $now,
                'entries' => normalizeNukiLogEntries($response['data']),
                'error' => null,
                'http' => $response['http'],
                'failures' => 0,
                'retry_at' => 0,
            ];
        } else {
            $failures = min(8, $previous['failures'] + 1);
            // Fehlt dem Token das Recht, ändert sich das nicht von selbst: nur alle 10 Minuten fragen.
            $pause = $response['error'] === 'forbidden' ? 600 : nukiPause($response, $failures);
            $log = [
                'error' => $response['error'] ?? 'rejected',
                'http' => $response['http'],
                'failures' => $failures,
                'retry_at' => $now + $pause,
            ] + $previous;
        }

        writeStore('nuki-log', ['key' => nukiCacheKey()] + $log);
        if ($log['error'] === null) {
            completeOpenLogEntries($log['entries']);
        }
        return $log;
    });
}

/** Ältere Einträge für den Admin-Bereich, bis und mit dem Zeitpunkt $time. */
function nukiLogUntil($time, $limit) {
    $response = nukiRequest('GET', '/smartlock/' . rawurlencode(nukiLockId()) . '/log', [
        'limit' => $limit,
        'toDate' => gmdate('Y-m-d\TH:i:s\Z', $time + 1), // Nuki rechnet mit Millisekunden
    ]);

    return [
        'entries' => $response['ok'] ? normalizeNukiLogEntries($response['data']) : [],
        'error' => $response['error'],
        'http' => $response['http'],
    ];
}

/** Bedienungen aus der Ferne: 0 = System (Nuki Web und Nuki-App), 4 = Web, 5 = App */
function isRemoteNukiEntry(array $entry) {
    return in_array($entry['trigger'], [0, 4, 5], true);
}

function nukiActionName($action) {
    $names = [1 => 'unlock', 2 => 'lock', 3 => 'unlock', 4 => 'unlock', 5 => 'unlock'];
    return $names[$action] ?? null;
}

/**
 * Findet zu den Einträgen im Protokoll des Schlosses die passenden Einträge im App-Log.
 * Nuki kennt nur das Nuki-Konto der App, nicht die Person. Darum wird über Zeit und Bedienung
 * zugeordnet: gleiche Bedienung, höchstens 90 Sekunden vorher ausgelöst, die nächstgelegene gewinnt.
 * Gibt [id im Nuki-Protokoll => Eintrag im App-Log] zurück.
 */
function matchNukiEntries(array $nukiEntries, array $appEntries) {
    $matches = [];
    usort($nukiEntries, function ($a, $b) {
        return $a['time'] <=> $b['time'];
    });

    foreach ($nukiEntries as $nukiEntry) {
        if (!isRemoteNukiEntry($nukiEntry) || !in_array($nukiEntry['action'], [1, 2], true)) {
            continue;
        }

        $bestKey = null;
        $bestDelay = 91;
        foreach ($appEntries as $key => $appEntry) {
            $delay = $nukiEntry['time'] - $appEntry['time'];
            $wasSent = ($appEntry['sent'] ?? true) !== false; // von Nuki abgelehnte Befehle nie zuordnen
            if ($wasSent && $delay >= -5 && abs($delay) < $bestDelay
                && nukiActionName($nukiEntry['action']) === $appEntry['action']) {
                $bestKey = $key;
                $bestDelay = abs($delay);
            }
        }

        if ($bestKey !== null) {
            $matches[$nukiEntry['id']] = $appEntries[$bestKey];
            unset($appEntries[$bestKey]);
        }
    }

    return $matches;
}

/** Trägt Resultate nach, wenn jemand die App geschlossen hat, bevor das Resultat da war. */
function completeOpenLogEntries(array $nukiEntries) {
    $now = time();
    $open = array_filter(readLogBetween($now - 86400, $now - 15), function ($entry) {
        return !isset($entry['result']);
    });

    if ($open === []) {
        return;
    }

    $states = array_column($nukiEntries, 'state', 'id');
    foreach (matchNukiEntries($nukiEntries, readLogBetween($now - 86400, $now)) as $nukiId => $entry) {
        if (!isset($entry['result']) && $entry['time'] <= $now - 15) {
            $failure = describeNukiLogState($states[$nukiId]);
            logResult($entry, $failure === null ? 'ok' : 'failed', (string)$failure);
        }
    }
}

/** Warum eine Bedienung nicht geklappt hat, oder null, wenn sie geklappt hat. */
function describeNukiLogState($state) {
    $texts = [
        1 => 'Der Motor ist blockiert',
        2 => 'Die Bedienung wurde abgebrochen',
        3 => 'Zu kurz nach der letzten Bedienung',
        4 => 'Das Schloss war beschäftigt',
        5 => 'Die Batterie ist zu schwach',
        6 => 'Die Kupplung hat versagt',
        7 => 'Der Motor hat keinen Strom',
        8 => 'Die Bedienung wurde nicht fertig ausgeführt',
        9 => 'Das Schloss hat die Bedienung abgelehnt',
        10 => 'Wegen des Nachtmodus abgelehnt',
        224 => 'Falscher Code',
        225 => 'Unbekannter Fingerabdruck',
        226 => 'Ungültiger NFC-Tag',
    ];

    return (int)$state === 0 ? null : ($texts[(int)$state] ?? 'Unbekannter Fehler am Schloss');
}

function describeNukiLogAction($action, $failed = false) {
    if ($failed && nukiActionName((int)$action) !== null) {
        return nukiActionName((int)$action) === 'lock' ? 'Schliessen fehlgeschlagen' : 'Öffnen fehlgeschlagen';
    }

    $texts = [
        1 => 'Geöffnet',
        2 => 'Geschlossen',
        3 => 'Geöffnet, Falle gezogen',
        4 => 'Geöffnet mit Lock ’n’ Go',
        5 => 'Geöffnet mit Lock ’n’ Go, Falle gezogen',
        208 => 'Warnung: Tür steht offen',
        209 => 'Warnung: Türsensor meldet etwas anderes als das Schloss',
        224 => 'Klingeln erkannt',
        240 => 'Tür aufgemacht',
        241 => 'Tür zugemacht',
        242 => 'Türsensor gestört',
        243 => 'Firmware aktualisiert',
        250 => 'Tür-Protokoll eingeschaltet',
        251 => 'Tür-Protokoll ausgeschaltet',
        252 => 'Schloss eingerichtet',
        253 => 'Schloss kalibriert',
        254 => 'Protokoll eingeschaltet',
        255 => 'Protokoll ausgeschaltet',
    ];

    return $texts[(int)$action] ?? 'Ereignis ' . (int)$action;
}

/** Womit bedient wurde, z. B. "von Hand". Leer, wenn Nuki es nicht genauer weiss. */
function describeNukiLogTrigger(array $entry) {
    if (in_array($entry['trigger'], [253, 255], true)) {
        return $entry['source'] === 2 ? 'mit Fingerabdruck' : 'am Keypad';
    }

    $texts = [
        1 => 'von Hand',
        2 => 'mit der Taste am Schloss',
        3 => 'automatisch',
        4 => 'über Nuki Web',
        5 => 'mit der Nuki-App',
        6 => 'durch Auto-Lock',
        7 => 'über ein Zusatzgerät',
    ];

    return $texts[$entry['trigger']] ?? '';
}

// ---------------------------------------------------------------------
// Letzte Bedienung
// ---------------------------------------------------------------------

/**
 * Die letzte erfolgreiche Bedienung, egal ob über diese App, von Hand oder am Keypad.
 * Namen anderer Personen gibt es nur für den Admin-Bereich.
 */
function lastOperation(array $nukiEntries, $userId, $showNames) {
    $last = null;
    $nukiEntry = null;

    foreach ($nukiEntries as $entry) {
        if (nukiActionName($entry['action']) !== null && $entry['state'] === 0) {
            $nukiEntry = $entry;
            break;
        }
    }

    $appEntry = null;
    foreach (readLog(null, 10)['entries'] as $entry) {
        if (($entry['result'] ?? 'ok') === 'ok') { // ohne Resultat: ausgelöst, aber nicht bestätigt
            $appEntry = $entry;
            break;
        }
    }

    if ($nukiEntry !== null) {
        $match = matchNukiEntries([$nukiEntry], $appEntry === null ? [] : [$appEntry]);
        if ($match === [] && ($appEntry === null || $nukiEntry['time'] >= $appEntry['time'])) {
            $last = [
                'action' => nukiActionName($nukiEntry['action']),
                'time' => $nukiEntry['time'],
                'how' => describeNukiLogTrigger($nukiEntry),
                'confirmed' => true,
            ];
            if ($showNames && $nukiEntry['name'] !== '') {
                $last['who'] = $nukiEntry['name'];
            }
        }
    }

    if ($last === null && $appEntry !== null) {
        $last = [
            'action' => $appEntry['action'],
            'time' => $appEntry['time'],
            'how' => 'über die App',
            'confirmed' => isset($appEntry['result']),
        ];
        if ((string)$appEntry['user_id'] === (string)$userId) {
            $last['mine'] = true;
        } elseif ($showNames) {
            $last['who'] = personName($appEntry);
        }
    }

    return $last;
}

/** Zustand für die Anzeige im Handy. Technische Einzelheiten stehen nur im Admin-Bereich. */
function statusForDisplay(array $status, array $nukiEntries, $isAdmin) {
    // Vorübergehend: Der letzte bekannte Zustand bleibt sichtbar. Sonst muss jemand etwas richten.
    $isTemporary = in_array($status['error'], ['rate_limited', 'timeout', 'unreachable', 'busy'], true);

    return [
        'now' => time(),
        'fetched_at' => $status['fetched_at'],
        'lock' => $status['lock'],
        'problem' => $status['error'] === null ? null : ($isTemporary ? 'temporary' : 'setup'),
        'last' => lastOperation($nukiEntries, $_SESSION['user_id'], $isAdmin),
    ];
}

// ---------------------------------------------------------------------
// Öffnen und Schliessen
// ---------------------------------------------------------------------

/**
 * Löst 'unlock' oder 'lock' aus und schreibt es ins Log.
 * Das Resultat steht noch nicht fest: Nuki nimmt den Befehl nur an, der Motor läuft danach.
 */
function startOperation($action, array $person) {
    $stored = storedNukiStatus();
    $isCurrent = is_array($stored['lock']) && time() - $stored['fetched_at'] <= 90;
    $operation = [
        'id' => bin2hex(random_bytes(8)),
        'time' => time(),
        'action' => $action,
        'lock_id' => nukiLockId(),
        'state_before' => $isCurrent ? $stored['lock']['state'] : 'unknown',
    ] + $person;

    // Eigene Datei: So muss das Öffnen nie auf eine laufende Abfrage warten.
    writeStore('last-operation', ['key' => nukiCacheKey(), 'time' => $operation['time']]);

    if (!appendLogEvent($operation['time'], $operation)) {
        error_log('Das Log konnte nicht geschrieben werden. Ist der Ordner privat/data beschreibbar?');
    }

    $response = nukiRequest('POST', '/smartlock/' . rawurlencode(nukiLockId()) . '/action/' . $action);

    // Bei "timeout" kann der Befehl trotzdem angekommen sein. Dann zeigt der Zustand, was passiert ist.
    if (!$response['ok'] && $response['error'] !== 'timeout') {
        error_log('Nuki lehnt "' . $action . '" ab (HTTP ' . $response['http'] . ')');
        $message = describeNukiError($response['error']);
        logResult($operation, 'failed', $message, ['sent' => false]);
        return ['result' => 'failed', 'message' => $message] + $operation;
    }

    return $operation;
}

/** 'ok' und 'failed' kommen ins Log. Bei 'unknown' trägt completeOpenLogEntries() das Resultat später nach. */
function finishOperation(array $operation, $result, $message = '') {
    if ($result !== 'unknown') {
        logResult($operation, $result, $message);
    }

    return ['result' => $result, 'message' => $message] + $operation;
}

/** Schaut nach, ob das Schloss fertig ist. Ohne 'result' läuft die Bedienung noch. */
function checkOperation(array $operation) {
    if (isset($operation['result'])) {
        return $operation;
    }

    $age = time() - $operation['time'];
    $wanted = $operation['action'] === 'unlock' ? 'unlocked' : 'locked';
    $wasAlready = $operation['state_before'] === $wanted;
    $status = nukiStatus(1, true); // Nuki hat den Befehl eben angenommen, ist also wieder erreichbar.

    if (in_array($status['error'], ['forbidden', 'unpaid', 'not_found', 'not_allowed'], true)) {
        return finishOperation($operation, 'unknown', 'Ob es geklappt hat, kann die App nicht prüfen.');
    }

    $lock = $status['error'] === null && $status['fetched_at'] > $operation['time'] ? $status['lock'] : null;

    if ($lock !== null && $lock['connection'] !== 'ok' && $age >= 12) {
        return finishOperation($operation, 'unknown', 'Das Schloss ist offline. Prüfe vor Ort, ob es sich bewegt hat.');
    }

    if ($lock !== null && $lock['connection'] === 'ok') {
        // War das Schloss schon im gewünschten Zustand, kurz warten: Der Motor könnte erst noch anlaufen.
        if ($lock['state'] === $wanted && (!$wasAlready || $age >= 5)) {
            $note = $wanted === 'unlocked' ? 'War bereits offen' : 'War bereits geschlossen';
            return finishOperation($operation, 'ok', $wasAlready ? $note : '');
        }
        // War der Motor schon vorher blockiert, dem neuen Versuch etwas Zeit geben.
        if ($lock['state'] === 'blocked' && ($operation['state_before'] !== 'blocked' || $age >= 8)) {
            return finishOperation($operation, 'failed', 'Der Motor ist blockiert');
        }
    }

    // Dauert es länger, steht der Grund vielleicht im Protokoll des Schlosses.
    if ($age >= 9) {
        $log = nukiLog(time() - 6);
        $appEntries = array_filter(readLogBetween($operation['time'] - 90, time()), function ($entry) use ($operation) {
            return $entry['id'] !== $operation['id'];
        });
        $appEntries[] = $operation;
        $states = array_column($log['entries'], 'state', 'id');

        foreach (matchNukiEntries($log['entries'], $appEntries) as $nukiId => $entry) {
            if ($entry['id'] === $operation['id']) {
                $failure = describeNukiLogState($states[$nukiId]);
                return finishOperation($operation, $failure === null ? 'ok' : 'failed', (string)$failure);
            }
        }
    }

    if ($age >= NUKI_OPERATION_TIMEOUT) {
        return finishOperation($operation, 'unknown', 'Das Schloss hat sich nicht zurückgemeldet. Prüfe vor Ort, ob es sich bewegt hat.');
    }

    return $operation;
}
