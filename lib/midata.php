<?php
/*
 * MiData (Hitobito): Anmeldung, Rollen und die Frage, wer was darf.
 *
 * - Beim Login holt die App die Rollen der Person.
 * - Wer angemeldet bleibt, dessen Rollen werden regelmässig neu geladen (ROLE_CHECK_MINUTES).
 *   Verliert jemand die Rolle, ist der Zugriff also spätestens dann weg.
 */

// So lange gelten die zuletzt geladenen Rollen weiter, wenn MiData gerade nicht antwortet.
define('MIDATA_GRACE_SECONDS', 4 * 60 * 60);

// ---------------------------------------------------------------------
// Anfragen an MiData
// ---------------------------------------------------------------------

function midataUrl($path) {
    return rtrim((string)setting('HITOBITO_BASE_URL', 'https://db.scout.ch'), '/') . $path;
}

/** Schickt eine Anfrage und gibt ['http' => Statuscode, 'data' => Antwort als Liste oder null] zurück. */
function midataRequest($url, array $headers, ?array $postFields = null) {
    $options = [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'RWA-Nuki-App/2.0',
    ];

    if ($postFields !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($postFields);
    }

    $curl = curl_init();
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($body === false) {
        error_log('MiData nicht erreichbar: ' . curl_error($curl));
        return ['http' => 0, 'data' => null];
    }

    $data = json_decode($body, true);
    return ['http' => $http, 'data' => is_array($data) ? $data : null];
}

/** Holt Zugangs-Token, entweder mit dem Code vom Login oder mit dem Erneuerungs-Token. */
function requestMidataToken(array $fields) {
    $response = midataRequest(
        midataUrl('/oauth/token'),
        ['Content-Type: application/x-www-form-urlencoded'],
        $fields + [
            'client_id' => setting('HITOBITO_CLIENT_ID', ''),
            'client_secret' => setting('HITOBITO_CLIENT_SECRET', ''),
        ]
    );

    if (!empty($response['data']['access_token'])) {
        $_SESSION['access_token'] = (string)$response['data']['access_token'];
        $_SESSION['access_token_until'] = time() + (int)($response['data']['expires_in'] ?? 7200);
        if (!empty($response['data']['refresh_token'])) {
            $_SESSION['refresh_token'] = (string)$response['data']['refresh_token'];
        }
        return 'ok';
    }

    $detail = $response['data']['error'] ?? 'keine lesbare Antwort';
    error_log('MiData gibt kein Token (HTTP ' . $response['http'] . '): ' . (is_string($detail) ? $detail : 'Fehler'));
    return in_array($response['http'], [400, 401, 403], true) ? 'denied' : 'unavailable';
}

/** Erneuert ein abgelaufenes Zugangs-Token. Gibt 'ok', 'denied' oder 'unavailable' zurück. */
function refreshMidataToken($force = false) {
    if (!$force && time() < (int)($_SESSION['access_token_until'] ?? 0) - 60) {
        return 'ok';
    }

    if (empty($_SESSION['refresh_token'])) {
        return 'denied';
    }

    return requestMidataToken([
        'grant_type' => 'refresh_token',
        'refresh_token' => $_SESSION['refresh_token'],
    ]);
}

/** Lädt Name und Rollen der angemeldeten Person. Gibt 'ok', 'denied' oder 'unavailable' zurück. */
function loadMidataProfile() {
    $token = refreshMidataToken();
    if ($token !== 'ok') {
        return $token;
    }

    for ($attempt = 1; ; $attempt++) {
        $response = midataRequest(midataUrl('/oauth/profile'), [
            'Authorization: Bearer ' . $_SESSION['access_token'],
            'Accept: application/json',
            'X-Scope: with_roles',
        ]);

        if ($response['http'] !== 401 || $attempt > 1) {
            break;
        }

        // Das Token gilt nicht mehr, obwohl es noch nicht abgelaufen sein sollte: einmal erneuern.
        $token = refreshMidataToken(true);
        if ($token !== 'ok') {
            return $token;
        }
    }

    $profile = $response['data'];
    if (!is_array($profile) || !isset($profile['id'])) {
        error_log('MiData-Profil konnte nicht geladen werden (HTTP ' . $response['http'] . ')');
        return in_array($response['http'], [401, 403], true) ? 'denied' : 'unavailable';
    }

    // Eine Anmeldung gehört immer zur gleichen Person.
    if (isset($_SESSION['user_id']) && (string)$_SESSION['user_id'] !== (string)$profile['id']) {
        return 'denied';
    }

    // Nur behalten, was die App braucht (keine Adresse, kein Geburtstag).
    $_SESSION['user_id'] = $profile['id'];
    $_SESSION['user_name'] = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
    $_SESSION['user_email'] = (string)($profile['email'] ?? '');
    $_SESSION['user_info'] = [
        'nickname' => (string)($profile['nickname'] ?? ''),
        'roles' => array_map(function ($role) {
            $delivered = is_string($role['role_name'] ?? null) ? $role['role_name'] : '';
            $class = is_string($role['role_class'] ?? null) ? $role['role_class'] : '';
            return [
                'group_id' => (int)($role['group_id'] ?? 0),
                'group_name' => (string)($role['group_name'] ?? ''),
                'role_name' => germanRoleName($class) ?? $delivered,
                'role_name_midata' => $delivered,
                'role_class' => $class,
            ];
        }, array_values(array_filter(is_array($profile['roles'] ?? null) ? $profile['roles'] : [], 'is_array'))),
    ];
    $_SESSION['roles_checked_at'] = time();
    unset($_SESSION['roles_retry_at'], $_SESSION['access']);

    return 'ok';
}

/**
 * Prüft Client ID und Secret mit einem erfundenen Code: Stimmt beides, lehnt MiData nur den Code ab.
 * Gibt 'ok', 'denied' oder 'unavailable' zurück.
 */
function checkMidataClient($site, $clientId, $clientSecret, $redirectUri) {
    $response = midataRequest($site . '/oauth/token', ['Content-Type: application/x-www-form-urlencoded'], [
        'grant_type' => 'authorization_code',
        'code' => 'pruefung',
        'redirect_uri' => $redirectUri,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
    ]);

    if (($response['data']['error'] ?? '') === 'invalid_client') {
        return 'denied';
    }
    return $response['http'] === 0 || $response['http'] >= 500 ? 'unavailable' : 'ok';
}

/**
 * Prüft, ob die Anmeldung noch gilt, und lädt die Rollen neu, wenn es Zeit dafür ist.
 * Gibt false zurück, wenn sich die Person neu anmelden muss.
 */
function keepLoginFresh($force = false) {
    if (!isLoggedIn()) {
        return false;
    }

    $now = time();
    $checkedAt = (int)($_SESSION['roles_checked_at'] ?? 0);
    $interval = 60 * max(1, (int)setting('ROLE_CHECK_MINUTES', 30));

    if (!$force && ($now - $checkedAt < $interval || $now < (int)($_SESSION['roles_retry_at'] ?? 0))) {
        return true;
    }

    $result = loadMidataProfile();

    if ($result === 'unavailable' && $now - $checkedAt < MIDATA_GRACE_SECONDS) {
        // MiData hat eine Störung: Die bekannten Rollen gelten vorerst weiter, in einer Minute neu versuchen.
        $_SESSION['roles_retry_at'] = $now + 60;
        return true;
    }

    if ($result !== 'ok') {
        endLogin();
        return false;
    }

    return true;
}

// ---------------------------------------------------------------------
// Gruppen
// ---------------------------------------------------------------------

/** Holt eine Gruppe aus der MiData. /de/ in der Adresse sorgt für deutsche Namen. */
function requestMidataGroup($groupId) {
    if (refreshMidataToken() !== 'ok') {
        return ['http' => 0, 'data' => null];
    }

    return midataRequest(midataUrl('/de/groups/' . (int)$groupId . '.json'), [
        'Authorization: Bearer ' . $_SESSION['access_token'],
        'Accept: application/json',
        'X-Scope: groups',
    ]);
}

/** Übergeordnete Gruppen einer Gruppe. Erfolgreiche Antworten merkt sich die App 7 Tage. */
function getGroupHierarchyData($groupId) {
    $groupId = (int)$groupId;
    if ($groupId <= 0) {
        return ['success' => false, 'group_id' => $groupId, 'error' => 'Ungültige Gruppen-ID'];
    }

    $cache = readStore('group-hierarchy') ?: [];
    $entry = $cache[(string)$groupId] ?? null;
    if (is_array($entry) && !empty($entry['hierarchy_ids']) && time() - (int)$entry['cached_at'] < 7 * 86400) {
        return ['success' => true] + $entry;
    }

    $response = requestMidataGroup($groupId);
    $groups = $response['data']['groups'] ?? null;
    $links = is_array($groups) && count($groups) === 1 ? ($groups[0]['links']['hierarchies'] ?? null) : null;
    $hierarchyIds = array_values(array_unique(array_filter(array_map('intval', is_array($links) ? $links : []))));

    if ($hierarchyIds === []) {
        // Nicht merken: Sonst würde eine kurze Störung berechtigte Personen tagelang aussperren.
        return [
            'success' => false,
            'group_id' => $groupId,
            'http_code' => $response['http'],
            'error' => 'Hierarchie konnte nicht geladen werden',
        ];
    }

    $entry = ['group_id' => $groupId, 'hierarchy_ids' => $hierarchyIds, 'cached_at' => time()];
    withStoreLock('group-hierarchy', function () use ($groupId, $entry) {
        $cache = readStore('group-hierarchy') ?: [];
        $cache[(string)$groupId] = $entry;
        writeStore('group-hierarchy', $cache);
    });

    return ['success' => true] + $entry;
}

/** Eine Gruppe mit Untergruppen und Rollen, für die Auswahl im Admin-Bereich. 'error' enthält eine Meldung. */
function loadMidataGroup($groupId) {
    $groupId = filter_var($groupId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $response = $groupId ? requestMidataGroup($groupId) : ['http' => 404, 'data' => null];
    $group = $response['data']['groups'][0] ?? null;

    if (!is_array($group) || !isset($group['id'], $group['name'])) {
        return ['error' => in_array($response['http'], [403, 404], true)
            ? 'Diese Gruppe gibt es in der MiData nicht. Prüfe die Nummer.'
            : 'Die MiData antwortet gerade nicht. Versuche es in ein paar Minuten nochmals.'];
    }

    $names = [];
    foreach (is_array($response['data']['linked']['groups'] ?? null) ? $response['data']['linked']['groups'] : [] as $linked) {
        $names[(string)($linked['id'] ?? '')] = $linked;
    }
    $describe = function ($id) use ($names) {
        return [
            'id' => (int)$id,
            'name' => (string)($names[(string)$id]['name'] ?? 'Gruppe ' . (int)$id),
            'type' => (string)($names[(string)$id]['group_type'] ?? ''),
        ];
    };
    $links = is_array($group['links'] ?? null) ? $group['links'] : [];
    $children = is_array($links['children'] ?? null) ? $links['children'] : [];

    return [
        'id' => (int)$group['id'],
        'name' => (string)$group['name'],
        'type' => (string)($group['group_type'] ?? ''),
        'is_layer' => !empty($group['layer']),
        'parent' => empty($links['parent']) ? null : $describe($links['parent']),
        'children' => array_map($describe, array_values($children)),
        'roles' => rolesForGroup(is_array($group['available_roles'] ?? null) ? $group['available_roles'] : []),
    ];
}

/** Die Gruppen, in denen die angemeldete Person eine Rolle hat. Damit beginnt die Auswahl. */
function ownMidataGroups() {
    $groups = [];
    foreach ($_SESSION['user_info']['roles'] ?? [] as $role) {
        $groups[$role['group_id']]['id'] = $role['group_id'];
        $groups[$role['group_id']]['name'] = $role['group_name'];
        $groups[$role['group_id']]['type'] = implode(', ', array_filter([$groups[$role['group_id']]['type'] ?? '', $role['role_name']]));
    }
    return array_values($groups);
}

// ---------------------------------------------------------------------
// Rollen
// ---------------------------------------------------------------------

/** 'Group::Abteilung::Heimverwaltung' wird zu 'abteilung/heimverwaltung', wie in role-names.php. */
function roleKey($roleClass) {
    return str_replace('::', '/', strtolower(str_replace('_', '', preg_replace('/^Group::/', '', (string)$roleClass))));
}

function roleNames() {
    static $names = null;
    return $names = $names ?? require __DIR__ . '/role-names.php';
}

/** Deutscher Name zur festen Kennung einer Rolle, z. B. Group::Abteilung::Heimverwaltung. Unbekannt: null */
function germanRoleName($roleClass) {
    return roleNames()[roleKey($roleClass)] ?? null;
}

/** Hat sich diese Person selbst in der MiData eingetragen, ohne dass sie schon jemand bestätigt hat? */
function isSelfRegistered($roleKey) {
    return substr($roleKey, -18) === '/selbstregistriert';
}

/**
 * Alle Rollen einer Gruppe und ihrer möglichen Untergruppen, sortiert für die Auswahl.
 * 'below': gibt es nur in Untergruppen, 'young': Kinder und Jugendliche
 */
function rolesForGroup(array $availableRoles) {
    $here = [];
    foreach ($availableRoles as $role) {
        $key = roleKey($role['role_class'] ?? '');
        $here[$key] = roleNames()[$key] ?? (string)($role['name'] ?? '');
    }

    // Vom Typ der Gruppe aus alle Typen darunter sammeln.
    $types = require __DIR__ . '/group-types.php';
    $open = $types[explode('/', (string)key($here))[0]] ?? [];
    $below = [];
    while ($open) {
        $type = array_shift($open);
        if (!isset($below[$type])) {
            $below[$type] = true;
            $open = array_merge($open, $types[$type] ?? []);
        }
    }

    $roles = [];
    $add = function ($key, $name, $isBelow) use (&$roles) {
        // Selbst Registrierte nie anbieten: Das kann irgendjemand aus dem Internet sein.
        if ($name !== '' && !isset($roles[$name]) && !isSelfRegistered($key)) {
            $roles[$name] = ['name' => $name, 'section' => roleSection($key), 'below' => $isBelow, 'young' => isYoungRole($key)];
        }
    };
    foreach ($here as $key => $name) {
        $add($key, $name, false);
    }
    foreach (roleNames() as $key => $name) {
        if (isset($below[explode('/', $key)[0]])) {
            $add($key, $name, true);
        }
    }

    // Leitung zuerst, darin von der Abteilungsleitung abwärts, der Rest nach Alphabet.
    $rank = function ($role) {
        foreach (['Abteilungsleiter', 'Stufenleiter', 'Einheitsleiter', 'Mitleiter'] as $position => $start) {
            if (strpos($role['name'], $start) === 0) {
                return $position;
            }
        }
        return 9;
    };
    usort($roles, function ($a, $b) use ($rank) {
        return [$rank($a), mb_strtolower($a['name'])] <=> [$rank($b), mb_strtolower($b['name'])];
    });
    return $roles;
}

function isYoungRole($key) {
    return in_array($key, ['biber/biber', 'woelfe/wolf', 'woelfe/leitwolf', 'pfadi/pfadi', 'pfadi/leitpfadi', 'pio/pio', 'pta/mitglied'], true);
}

/** 'leitung', 'aemter' oder 'mitglieder' */
function roleSection($key) {
    $role = substr((string)strrchr($key, '/'), 1);
    if (isYoungRole($key) || in_array($role, ['rover', 'mitglied', 'ehrenmitglied', 'passivmitglied'], true)) {
        return 'mitglieder';
    }
    return strpos($role, 'leitung') !== false ? 'leitung' : 'aemter';
}

// ---------------------------------------------------------------------
// Regeln: Wer darf das Schloss bedienen, wer sieht das Log?
// ---------------------------------------------------------------------

function getAccessRules() {
    $rules = setting('ACCESS_RULES', []);
    return is_array($rules) ? $rules : [];
}

/**
 * Regeln für den Admin-Bereich. Ist nichts eingestellt, sind es
 * Abteilungsleitung, Heim- und Materialverwaltung der gleichen Abteilungen.
 */
function getAdminRules() {
    $rules = setting('ADMIN_RULES', null);
    if (is_array($rules)) {
        return $rules;
    }
    if (setting('SETUP_OPEN', false)) {
        return []; // In der Ersteinrichtung wählt man die Admins bewusst aus.
    }

    $rules = [];
    foreach (getAccessRules() as $rule) {
        $rules[] = [
            'name' => $rule['name'] ?? '',
            'layer_group_id' => $rule['layer_group_id'] ?? 0,
            'include_subgroups' => false,
            'allowed_roles' => [
                'Abteilungsleiter*in',
                'Abteilungsleiter*in Stv',
                'Heimverwalter*in',
                'Materialwart*in',
            ],
        ];
    }

    return $rules;
}

function normalizeRoleName($roleName) {
    return mb_strtolower(trim((string)$roleName));
}

/**
 * Eine leere Liste erlaubt alle Rollen der Gruppe, ausser selbst Registrierte. Es zählt der deutsche Name
 * oder der Name, wie MiData ihn liefert (falls MiData eine Rolle später umbenennt).
 */
function isRoleNameAllowed(array $role, $allowedRoles) {
    if (empty($allowedRoles) || !is_array($allowedRoles)) {
        return !isSelfRegistered(roleKey($role['role_class'] ?? ''));
    }

    $allowed = array_map('normalizeRoleName', $allowedRoles);
    return in_array(normalizeRoleName($role['role_name'] ?? ''), $allowed, true)
        || in_array(normalizeRoleName($role['role_name_midata'] ?? ''), $allowed, true);
}

function roleMatchesGroupRule($role, $rule) {
    $targetGroupId = (int)($rule['layer_group_id'] ?? 0);
    $roleGroupId = (int)($role['group_id'] ?? 0);

    if ($targetGroupId <= 0 || $roleGroupId <= 0) {
        return false;
    }

    if ($roleGroupId === $targetGroupId) {
        return true;
    }

    if (empty($rule['include_subgroups'])) {
        return false;
    }

    $hierarchy = getGroupHierarchyData($roleGroupId);
    return $hierarchy['success'] && in_array($targetGroupId, $hierarchy['hierarchy_ids'], true);
}

/** Die erste Rolle der Person, die eine der Regeln erfüllt, oder null. */
function findMatchingRole(array $rules) {
    $roles = $_SESSION['user_info']['roles'] ?? [];

    foreach (is_array($roles) ? $roles : [] as $role) {
        foreach ($rules as $rule) {
            // Zuerst den Rollennamen prüfen: Das braucht keine Anfrage an MiData.
            if (is_array($role) && is_array($rule)
                && isRoleNameAllowed($role, $rule['allowed_roles'] ?? [])
                && roleMatchesGroupRule($role, $rule)) {
                return [
                    'role_name' => (string)($role['role_name'] ?? 'Mitglied'),
                    'group_name' => (string)($role['group_name'] ?? 'Gruppe'),
                    'rule_name' => (string)($rule['name'] ?? ''),
                ];
            }
        }
    }

    return null;
}

/**
 * Was darf die angemeldete Person?
 *  'lock'  = Schloss bedienen, 'admin' = ganzes Log sehen (je die passende Rolle oder null)
 */
function currentAccess() {
    if (!isLoggedIn() || !isSetUp()) {
        return ['lock' => null, 'admin' => null];
    }

    // Ändert jemand die Einstellungen, gelten sie sofort für alle.
    $version = storedSettings()['version'];
    $cached = $_SESSION['access'] ?? null;
    if (is_array($cached) && time() < $cached['until'] && ($cached['version'] ?? null) === $version) {
        return $cached;
    }

    $access = [
        'version' => $version,
        'lock' => findMatchingRole(getAccessRules()),
        'admin' => findMatchingRole(getAdminRules()),
        'until' => time() + 300,
    ];

    // Ein Nein nicht merken: Nach einer kurzen MiData-Störung reicht dann neu laden.
    if ($access['lock'] !== null) {
        $_SESSION['access'] = $access;
    }

    return $access;
}

function hasPermission() {
    return currentAccess()['lock'] !== null;
}

function isAdmin() {
    return currentAccess()['admin'] !== null;
}

// ---------------------------------------------------------------------
// Debug-Seite
// ---------------------------------------------------------------------

function isDebugRolesEnabled() {
    return (bool)setting('DEBUG_ROLES_ENABLED', false);
}

function getRoleDebugData() {
    $roles = $_SESSION['user_info']['roles'] ?? [];
    $hierarchyChecks = [];

    foreach ($roles as $role) {
        $groupId = (int)($role['group_id'] ?? 0);
        if ($groupId > 0) {
            $hierarchyChecks[(string)$groupId] = getGroupHierarchyData($groupId);
        }
    }

    return [
        'darf_schloss_bedienen' => currentAccess()['lock'] ?? false,
        'darf_admin_bereich_sehen' => currentAccess()['admin'] ?? false,
        'rollen_geladen_um' => date('d.m.Y H:i:s', (int)($_SESSION['roles_checked_at'] ?? 0)),
        'access_rules' => getAccessRules(),
        'admin_rules' => getAdminRules(),
        'roles' => $roles,
        'hierarchy_checks' => $hierarchyChecks,
    ];
}
