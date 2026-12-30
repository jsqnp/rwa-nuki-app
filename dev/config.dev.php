<?php
// Konfiguration NUR für lokale Tests. Wird von dev/start.sh geladen.
$realLock = getenv('NUKI_DEV_REAL') === '1';
$host = getenv('NUKI_DEV_HOST') ?: 'localhost';

if ($realLock) {
    require __DIR__ . '/nuki.local.php';
} else {
    define('NUKI_API_BASE_URL', 'http://' . $host . ':8001');
    define('NUKI_API_TOKEN', 'test');
    define('NUKI_LOCK_ID', '1');
}

define('APP_SUBTITLE', $realLock ? 'LOKALER TEST MIT ECHTEM SCHLOSS' : 'Lokaler Test mit simuliertem Schloss');
define('DATA_DIR', __DIR__ . ($realLock ? '/data-echt' : '/data-test'));
define('HITOBITO_CLIENT_ID', 'test');
define('HITOBITO_CLIENT_SECRET', 'test');
define('HITOBITO_BASE_URL', 'http://' . $host . ':8001');
define('HITOBITO_DEFAULT_LANGUAGE', 'de');
define('REDIRECT_URI', 'http://' . $host . ':8000/auth/midata/index.php');
define('DEBUG_ROLES_ENABLED', true);
define('ACCESS_RULES', [[
    'name' => 'Test-Abteilung',
    'layer_group_id' => 12345,
    'include_subgroups' => true,
    'allowed_roles' => ['Einheitsleiter*in', 'Abteilungsleiter*in'],
]]);
// ADMIN_RULES fehlt hier absichtlich: So gilt der Standard (AL, AL Stv, Heimverwalter, Materialwart).
