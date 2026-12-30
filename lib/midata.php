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
        HITOBITO_BASE_URL . '/oauth/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        $fields + [
            'client_id' => HITOBITO_CLIENT_ID,
            'client_secret' => HITOBITO_CLIENT_SECRET,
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
        $response = midataRequest(HITOBITO_BASE_URL . '/oauth/profile', [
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
        'correspondence_language' => (string)($profile['correspondence_language'] ?? $profile['language'] ?? ''),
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
    removeOldCache();

    return 'ok';
}

/** Frühere Versionen haben hier ganze Gruppen-Daten abgelegt, die der Browser abrufen konnte. */
function removeOldCache() {
    $directory = dirname(__DIR__) . '/cache';
    if (@is_file($directory . '/group-hierarchy-cache.json')) {
        @unlink($directory . '/group-hierarchy-cache.json');
        @rmdir($directory); // klappt nur, wenn der Ordner leer ist
    }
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
// Gruppen-Hierarchie: Gehört eine Untergruppe zur Abteilung?
// ---------------------------------------------------------------------

function getGroupHierarchyCacheTtlSeconds() {
    return 7 * 24 * 60 * 60;
}

function getHitobitoLanguage() {
    $language = mb_strtolower(trim((string)($_SESSION['user_info']['correspondence_language'] ?? '')));
    return in_array($language, ['de', 'fr', 'it'], true) ? $language : HITOBITO_DEFAULT_LANGUAGE;
}

/** Übergeordnete Gruppen einer Gruppe. Erfolgreiche Antworten merkt sich die App 7 Tage. */
function getGroupHierarchyData($groupId) {
    $groupId = (int)$groupId;
    if ($groupId <= 0) {
        return ['success' => false, 'group_id' => $groupId, 'error' => 'Ungültige Gruppen-ID'];
    }

    $cache = readStore('group-hierarchy') ?: [];
    $entry = $cache[(string)$groupId] ?? null;
    if (is_array($entry) && !empty($entry['hierarchy_ids']) && time() - (int)$entry['cached_at'] < getGroupHierarchyCacheTtlSeconds()) {
        return ['success' => true] + $entry;
    }

    if (refreshMidataToken() !== 'ok') {
        return ['success' => false, 'group_id' => $groupId, 'error' => 'Kein gültiges Zugangs-Token vorhanden'];
    }

    $response = midataRequest(HITOBITO_BASE_URL . '/' . getHitobitoLanguage() . '/groups/' . $groupId . '.json', [
        'Authorization: Bearer ' . $_SESSION['access_token'],
        'Accept: application/json',
        'X-Scope: groups',
    ]);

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

// ---------------------------------------------------------------------
// Regeln: Wer darf das Schloss bedienen, wer sieht das Log?
// ---------------------------------------------------------------------

function getAccessRules() {
    return defined('ACCESS_RULES') && is_array(ACCESS_RULES) ? ACCESS_RULES : [];
}

/**
 * Regeln für den Admin-Bereich. Ohne ADMIN_RULES in der config.php sind es
 * Abteilungsleitung, Heim- und Materialverwaltung der gleichen Abteilungen.
 */
function getAdminRules() {
    if (defined('ADMIN_RULES') && is_array(ADMIN_RULES)) {
        return ADMIN_RULES;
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

/** Deutscher Name zur festen Kennung einer Rolle, z. B. Group::Abteilung::Heimverwaltung. Unbekannt: null */
function germanRoleName($roleClass) {
    static $names = null;
    $names = $names ?? require __DIR__ . '/role-names.php';
    $key = strtolower(str_replace('_', '', preg_replace('/^Group::/', '', (string)$roleClass)));
    return $names[str_replace('::', '/', $key)] ?? null;
}

function normalizeRoleName($roleName) {
    return mb_strtolower(trim((string)$roleName));
}

/**
 * Eine leere Liste erlaubt alle Rollen der Gruppe. Es zählt der deutsche Name oder der Name,
 * wie MiData ihn liefert (falls MiData eine Rolle später umbenennt).
 */
function isRoleNameAllowed(array $role, $allowedRoles) {
    if (empty($allowedRoles) || !is_array($allowedRoles)) {
        return true;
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
    if (!isLoggedIn()) {
        return ['lock' => null, 'admin' => null];
    }

    $cached = $_SESSION['access'] ?? null;
    if (is_array($cached) && time() < $cached['until']) {
        return $cached;
    }

    $access = [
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
