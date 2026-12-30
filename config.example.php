<?php
// =====================================================================
// RWA NUKI CONTROL - KONFIGURATION
//
// Diese Vorlage nach config.php kopieren und ausfüllen.
// Einstellungen mit // am Anfang sind freiwillig. Es gilt der Wert, der dort steht.
// =====================================================================

// ---------------------------------------------------------------------
// MiData / Hitobito OAuth2
// ---------------------------------------------------------------------
define('HITOBITO_CLIENT_ID', 'YOUR_HITOBITO_CLIENT_ID');
define('HITOBITO_CLIENT_SECRET', 'YOUR_HITOBITO_CLIENT_SECRET');
define('HITOBITO_BASE_URL', 'https://pbs.puzzle.ch');
define('REDIRECT_URI', 'https://example.org/auth/midata');
define('HITOBITO_DEFAULT_LANGUAGE', 'de');

// ---------------------------------------------------------------------
// Nuki Web API
// Der Token braucht diese Rechte: Geräte ansehen, Geräte bedienen,
// Aktivitätsprotokolle ansehen.
// ---------------------------------------------------------------------
define('NUKI_API_TOKEN', 'YOUR_NUKI_API_TOKEN');
define('NUKI_LOCK_ID', 'YOUR_NUKI_LOCK_ID');

// ---------------------------------------------------------------------
// Wer darf das Schloss bedienen?
// Eine leere Liste bei allowed_roles erlaubt alle Rollen der Gruppe.
// ---------------------------------------------------------------------
define('ACCESS_RULES', [
    [
        'name' => 'Example Pfadi Abteilung',
        'layer_group_id' => 12345,
        'include_subgroups' => true,
        'allowed_roles' => [
            'Einheitsleiter*in',
            'Mitleiter*in',
            'Adressverwalter*in',
            'Abteilungsleiter*in',
            'Abteilungsleiter*in Stv',
            'Sekretariat',
            'PowerUser',
            'Präsident*in',
            'Vize Präsident*in',
            'Präsident*in APV',
            'Präsident*in Elternrat',
            'Materialwart*in',
            'Heimverwalter*in',
            'Stufenleiter*in Biber',
            'Stufenleiter*in Wölfe',
            'Stufenleiter*in Pfadi',
            'Stufenleiter*in Pio',
            'Stufenleiter*in Rover',
            'Stufenleiter*in PTA',
            'Kassier*in',
            'Rechnungen',
        ],
    ],
]);

// ---------------------------------------------------------------------
// Wer sieht den Admin-Bereich mit dem Log aller Personen?
// Ohne diese Einstellung: Abteilungsleiter*in, Abteilungsleiter*in Stv,
// Heimverwalter*in und Materialwart*in der Abteilungen von oben.
// Mit dieser Einstellung gilt nur noch, was hier steht.
//
// Beispiel: alle Mitglieder einer bestimmten MiData-Gruppe. Die Nummer der
// Gruppe steht in MiData in der Adresszeile, z. B. .../groups/4711
// ---------------------------------------------------------------------
// define('ADMIN_RULES', [
//     [
//         'name' => 'Log-Verantwortliche',
//         'layer_group_id' => 4711,
//         'include_subgroups' => false,
//         'allowed_roles' => [],
//     ],
// ]);

// ---------------------------------------------------------------------
// Anmeldung und Log
// ---------------------------------------------------------------------
// define('SESSION_DAYS', 7);          // So viele Tage ohne Benutzung bleibt man angemeldet (MiData erlaubt normalerweise höchstens 7).
// define('ROLE_CHECK_MINUTES', 30);   // So oft lädt die App die Rollen neu aus MiData.
// define('LOG_RETENTION_DAYS', 365);  // Ältere Einträge im Log werden gelöscht.
// define('DATA_DIR', __DIR__ . '/data');  // Ordner für Log und Anmeldungen, am besten ausserhalb des Webroots.

// ---------------------------------------------------------------------
// Texte
// ---------------------------------------------------------------------
define('APP_NAME', 'Chutze RWA');
define('APP_SUBTITLE', 'MiData Nuki Smart Lock Control');
define('APP_VERSION', '2026');
define('APP_AUTHOR', 'Woody');
define('APP_LOGIN_TEXT', 'Bitte melde dich mit deinem MiData-Account an.');
define('APP_LOGIN_BUTTON_TEXT', 'Mit MiData anmelden');
define('APP_WARNING_TEXT', 'Hinweis: Verwende die App nur, wenn du persönlich vor Ort bist.');
define('APP_NO_ACCESS_TEXT', 'Keine passende Rolle für die konfigurierte Abteilung gefunden.');
define('APP_UNLOCK_BUTTON_TEXT', 'Öffnen');
define('APP_LOCK_BUTTON_TEXT', 'Schliessen');
define('APP_LOGOUT_BUTTON_TEXT', 'Logout');
define('APP_USERNAME_LABEL', 'Benutzername');
define('APP_EMAIL_LABEL', 'E-Mail');

// ---------------------------------------------------------------------
// Debug: zeigt die geladenen MiData-Rollen auf debug-roles.php.
// Für den Normalbetrieb auf false lassen.
// ---------------------------------------------------------------------
define('DEBUG_ROLES_ENABLED', false);
