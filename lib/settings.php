<?php
/*
 * Einstellungen, die Admins in der App ändern: wer das Schloss bedient, wer Admin ist, Schloss und Name.
 *
 * Sie liegen in privat/data/settings.php und gehen vor die Werte in der config.php:
 *   version  zählt jede Änderung, damit sich zwei Admins nicht gegenseitig überschreiben
 *   values   gleiche Namen wie in der config.php
 *   history  wer wann was geändert hat
 */

// Nur diese Werte dürfen aus der gespeicherten Datei kommen.
define('SAVED_SETTINGS', [
    'APP_NAME', 'HITOBITO_BASE_URL', 'HITOBITO_CLIENT_ID', 'HITOBITO_CLIENT_SECRET', 'REDIRECT_URI',
    'NUKI_API_TOKEN', 'NUKI_LOCK_ID', 'NUKI_LOCK_NAME', 'ACCESS_RULES', 'ADMIN_RULES', 'SETUP_OPEN',
]);

define('SETTINGS_CONFLICT', 'Jemand anders hat die Einstellungen eben geändert. Prüfe den neuen Stand und versuche es nochmals.');

function storedSettings($reload = false) {
    static $stored = null;

    if ($stored === null || $reload) {
        $data = readStore('settings');
        if ($data === null && storeExists('settings')) {
            // Lieber anhalten als auf alte Regeln in der config.php zurückfallen, die mehr erlauben könnten.
            stopApp(
                'Die Einstellungen der App lassen sich nicht lesen. Bitte melde es der Person, die die App betreut.',
                'privat/data/settings.php ist beschädigt oder nicht lesbar. Der vorherige Stand liegt daneben in settings-vorher.php.'
            );
        }
        $stored = [
            'version' => (int)($data['version'] ?? 0),
            'values' => is_array($data['values'] ?? null) ? $data['values'] : [],
            'history' => is_array($data['history'] ?? null) ? $data['history'] : [],
        ];
    }

    return $stored;
}

/** Eine Einstellung: zuerst aus dem Admin-Bereich, dann aus der config.php, sonst der Standardwert. */
function setting($name, $default) {
    if (in_array($name, SAVED_SETTINGS, true)) {
        $values = storedSettings()['values'];
        if (isset($values[$name])) {
            return $values[$name];
        }
    }

    $value = defined($name) ? constant($name) : $default;
    // "YOUR_..." sind Platzhalter aus der Vorlage.
    return is_string($value) && strncmp($value, 'YOUR_', 5) === 0 ? $default : $value;
}

/**
 * Speichert Änderungen: ['APP_NAME' => 'Neu'], null entfernt einen Wert.
 * $version ist der Stand, den die Person gesehen hat. $text steht danach in den letzten Änderungen.
 * Gibt null zurück, wenn es geklappt hat, sonst eine Fehlermeldung.
 */
function saveSettings($version, array $changes, $text) {
    return withStoreLock('settings', function () use ($version, $changes, $text) {
        $isFirstSetup = !isSetUp();
        $stored = storedSettings(true);
        if ($stored['version'] !== $version) {
            return SETTINGS_CONFLICT;
        }

        $values = $stored['values'];
        if (isset($changes['ACCESS_RULES']) && !isset($values['ADMIN_RULES']) && !defined('ADMIN_RULES')) {
            // Ohne eigene Regel richten sich die Admins nach dem Zugriff. Eine neue Gruppe soll
            // aber nicht nebenbei neue Admins bringen: den jetzigen Stand festhalten.
            $changes += ['ADMIN_RULES' => getAdminRules() ?: null];
        }
        if ($isFirstSetup) {
            $changes += ['SETUP_OPEN' => true];
        }
        foreach ($changes as $name => $value) {
            $values[$name] = $value;
        }

        $oldest = time() - logRetentionDays() * 86400;
        $history = array_filter($stored['history'], function ($entry) use ($oldest) {
            return ($entry['time'] ?? 0) >= $oldest;
        });
        array_unshift($history, ['time' => time(), 'text' => $text] + currentPerson());

        // Den vorherigen Stand behalten, falls die neue Datei einmal beschädigt wird.
        if ($stored['version'] > 0) {
            writeStore('settings-vorher', $stored);
        }
        $isSaved = writeStore('settings', [
            'version' => $stored['version'] + 1,
            'values' => array_filter($values, function ($value) {
                return $value !== null;
            }),
            'history' => array_slice(array_values($history), 0, 200),
        ]);
        storedSettings(true);

        return $isSaved ? null : 'Die Einstellungen liessen sich nicht speichern. Ist der Ordner privat auf dem Webserver beschreibbar?';
    });
}

// ---------------------------------------------------------------------
// Anzeige im Admin-Bereich
// ---------------------------------------------------------------------

/** Alles für die Anzeige. Token und Secret verlassen den Server nie. */
function settingsForDisplay() {
    $stored = storedSettings();
    $token = nukiToken();
    $lockName = (string)(storedNukiStatus()['lock']['name'] ?? '');

    $ownRole = function (array $rules) {
        $match = findMatchingRole($rules);
        return $match === null ? null : $match['role_name'] . ', ' . $match['group_name'];
    };

    return [
        'version' => $stored['version'],
        'name' => setting('APP_NAME', DEFAULT_APP_NAME),
        'access' => array_map('ruleForDisplay', array_values(getAccessRules())),
        'admin' => array_map('ruleForDisplay', array_values(getAdminRules())),
        'own_access' => $ownRole(getAccessRules()),
        'own_admin' => $ownRole(getAdminRules()),
        'lock' => nukiLockId() === '' || $token === '' ? null : [
            'id' => nukiLockId(),
            'name' => $lockName !== '' ? $lockName : (string)setting('NUKI_LOCK_NAME', ''),
        ],
        'token_end' => strlen($token) >= 20 ? substr($token, -4) : '',
        'has_token' => $token !== '',
        'history' => array_map(function ($entry) {
            return ['time' => (int)$entry['time'], 'who' => personName($entry), 'text' => (string)$entry['text']];
        }, array_slice($stored['history'], 0, 20)),
    ];
}

function ruleForDisplay(array $rule) {
    $roles = is_array($rule['allowed_roles'] ?? null) ? array_values($rule['allowed_roles']) : [];
    return [
        'group_id' => (int)($rule['layer_group_id'] ?? 0),
        'name' => (string)($rule['name'] ?? ''),
        'include_subgroups' => !empty($rule['include_subgroups']),
        'all_roles' => $roles === [],
        'roles' => $roles,
    ];
}

// ---------------------------------------------------------------------
// Ändern
// ---------------------------------------------------------------------
// Alle Funktionen geben null zurück, wenn es geklappt hat, sonst eine Fehlermeldung.

/**
 * Prüft eine Regel aus der App und gibt [Regel, Fehlermeldung] zurück.
 * Name und mögliche Rollen kommen immer frisch von MiData, nie vom Handy.
 */
function checkedRule(array $input, ?array $previous) {
    $group = loadMidataGroup($input['group_id'] ?? 0);
    if (isset($group['error'])) {
        return [null, $group['error']];
    }

    $roles = [];
    if (empty($input['all_roles'])) {
        $known = array_merge(array_column($group['roles'], 'name'), $previous['allowed_roles'] ?? []);
        $roles = is_array($input['roles'] ?? null) ? array_values(array_unique($input['roles'], SORT_REGULAR)) : [];
        foreach ($roles as $role) {
            if (!is_string($role) || !in_array($role, $known, true)) {
                return [null, 'Eine dieser Rollen gibt es in der Gruppe nicht mehr. Öffne die Gruppe nochmals.'];
            }
        }
        if ($roles === []) {
            return [null, 'Wähle mindestens eine Rolle aus.']; // Leer hiesse sonst: alle.
        }
    }

    return [[
        'name' => $group['name'],
        'layer_group_id' => $group['id'],
        'include_subgroups' => !empty($input['include_subgroups']),
        'allowed_roles' => $roles,
    ], null];
}

/** Ändert ACCESS_RULES oder ADMIN_RULES. Ohne 'index' kommt eine Gruppe dazu, mit 'remove' fällt eine weg. */
function changeRules($name, array $input) {
    $label = $name === 'ADMIN_RULES' ? 'Admins' : 'Schloss bedienen';
    $rules = array_values($name === 'ADMIN_RULES' ? getAdminRules() : getAccessRules());
    $version = (int)($input['version'] ?? -1);
    $index = isset($input['index']) ? (int)$input['index'] : null;
    $previous = $index === null ? null : ($rules[$index] ?? null);
    $rule = null;

    if ($version !== storedSettings()['version'] || ($index !== null && $previous === null)) {
        return SETTINGS_CONFLICT;
    }

    if (!empty($input['remove'])) {
        if ($previous === null || count($rules) === 1) {
            return 'Mindestens eine Gruppe muss bleiben. Füge zuerst eine andere hinzu.';
        }
        array_splice($rules, $index, 1);
        $text = $label . ': „' . ($previous['name'] ?? '') . '“ entfernt';
    } else {
        [$rule, $error] = checkedRule($input, $previous);
        if ($error !== null) {
            return $error;
        }
        foreach ($rules as $key => $other) {
            if ($key !== $index && (int)($other['layer_group_id'] ?? 0) === $rule['layer_group_id']) {
                return 'Diese Gruppe ist schon in der Liste. Tippe dort darauf, um sie zu ändern.';
            }
        }
        $rules[$index ?? count($rules)] = $rule;
        $text = $label . ': „' . $rule['name'] . '“ ' . describeRuleChange($previous, $rule);
    }

    if ($name === 'ADMIN_RULES' && findMatchingRole($rules) === null) {
        $own = array_column(array_filter($_SESSION['user_info']['roles'] ?? [], function ($role) use ($rule) {
            return isset($rule) && $role['group_id'] === $rule['layer_group_id'];
        }), 'role_name');
        return 'Damit wärst du selbst kein Admin. ' . ($own === []
            ? 'Füge zuerst eine Gruppe hinzu, in der du eine Rolle hast.'
            : 'Wähle auch deine eigene Rolle aus: ' . implode(' oder ', $own) . '.');
    }

    return saveSettings($version, [$name => $rules], $text);
}

/** Was sich an einer Regel geändert hat, für die Liste der letzten Änderungen. */
function describeRuleChange(?array $old, array $new) {
    $list = function (array $roles) {
        return $roles === [] ? 'alle Rollen' : implode(', ', $roles);
    };
    $below = function (array $rule) {
        return empty($rule['include_subgroups']) ? 'ohne Untergruppen' : 'mit Untergruppen';
    };
    $newRoles = $new['allowed_roles'];

    if ($old === null) {
        return 'hinzugefügt, ' . $below($new) . ': ' . $list($newRoles);
    }

    $oldRoles = $old['allowed_roles'] ?? [];
    $changes = [];
    if (empty($old['include_subgroups']) !== empty($new['include_subgroups'])) {
        $changes[] = 'neu ' . $below($new);
    }
    if (($oldRoles === []) !== ($newRoles === [])) {
        $changes[] = 'neu ' . $list($newRoles);
    } else {
        if ($added = array_diff($newRoles, $oldRoles)) {
            $changes[] = 'dazu ' . implode(', ', $added);
        }
        if ($removed = array_diff($oldRoles, $newRoles)) {
            $changes[] = 'weg ' . implode(', ', $removed);
        }
    }

    return 'geändert' . ($changes ? ': ' . implode('; ', $changes) : '');
}

/** Wählt das Schloss, mit dem gespeicherten oder mit einem neuen Token. */
function changeLock(array $input) {
    $newToken = cleanNukiToken($input['token'] ?? '');
    $found = listNukiLocks($newToken === '' ? nukiToken() : $newToken);
    if (isset($found['error'])) {
        return $found['error'];
    }

    foreach ($found['locks'] as $lock) {
        if ($lock['id'] === (string)($input['lock_id'] ?? '') && $lock['usable']) {
            $changes = ['NUKI_LOCK_ID' => $lock['id'], 'NUKI_LOCK_NAME' => $lock['name']];
            if ($newToken !== '') {
                $changes['NUKI_API_TOKEN'] = $newToken;
            }
            $text = 'Schloss: „' . $lock['name'] . '“ gewählt' . ($newToken === '' ? '' : ', mit neuem Nuki-Token');
            return saveSettings((int)($input['version'] ?? -1), $changes, $text);
        }
    }

    return 'Wähle ein Schloss aus der Liste.';
}

function cleanAppName($name) {
    $name = is_string($name) ? preg_replace('/[\p{C}\s]+/u', ' ', $name) : '';
    return mb_substr(trim((string)$name), 0, 40);
}

function changeAppName(array $input) {
    $name = cleanAppName($input['name'] ?? '');
    if ($name === '') {
        return 'Gib einen Namen ein.';
    }
    return saveSettings((int)($input['version'] ?? -1), ['APP_NAME' => $name], 'Name der App: „' . $name . '“');
}
