<?php
// =====================================================================
// RWA NUKI CONTROL - FREIWILLIGE EINSTELLUNGEN
//
// Diese Datei braucht es nicht: Alles Nötige richtet man im Browser ein (siehe README).
// Wer lieber mit einer Datei arbeitet oder Texte anpassen möchte:
// nach privat/config.php kopieren und bei den gewünschten Zeilen // entfernen.
//
// Was Admins in der App ändern (Zugriff, Admins, Schloss, Name), geht vor diese Datei.
// =====================================================================

// ---------------------------------------------------------------------
// MiData
// ---------------------------------------------------------------------
// define('HITOBITO_BASE_URL', 'https://db.scout.ch');   // Testumgebung: https://pbs.puzzle.ch
// define('HITOBITO_CLIENT_ID', 'YOUR_HITOBITO_CLIENT_ID');
// define('HITOBITO_CLIENT_SECRET', 'YOUR_HITOBITO_CLIENT_SECRET');
// define('REDIRECT_URI', 'https://example.org/auth/midata/index.php');   // genau wie in der MiData eingetragen

// ---------------------------------------------------------------------
// Nuki Web API
// Der Token braucht diese Rechte: Geräte anzeigen, Geräte bedienen, Protokoll ansehen und Benachrichtigungen erhalten.
// ---------------------------------------------------------------------
// define('NUKI_API_TOKEN', 'YOUR_NUKI_API_TOKEN');
// define('NUKI_LOCK_ID', 'YOUR_NUKI_LOCK_ID');

// ---------------------------------------------------------------------
// Wer darf das Schloss bedienen, und wer ist Admin?
// layer_group_id: Nummer der Gruppe in der MiData, dort in der Adresszeile, z. B. .../groups/4711
// include_subgroups: true, wenn auch Rollen in Untergruppen zählen
// allowed_roles: deutsche Rollennamen; eine leere Liste erlaubt alle, ausser selbst Registrierte
//
// Ohne ADMIN_RULES sind es Abteilungsleiter*in, Abteilungsleiter*in Stv, Heimverwalter*in
// und Materialwart*in der Gruppen aus ACCESS_RULES.
// ---------------------------------------------------------------------
// define('ACCESS_RULES', [
//     [
//         'name' => 'Meine Pfadi-Abteilung',
//         'layer_group_id' => 4711,
//         'include_subgroups' => true,
//         'allowed_roles' => ['Abteilungsleiter*in', 'Abteilungsleiter*in Stv', 'Einheitsleiter*in', 'Mitleiter*in'],
//     ],
// ]);
// define('ADMIN_RULES', [
//     [
//         'name' => 'Hausgruppe',
//         'layer_group_id' => 4712,
//         'include_subgroups' => false,
//         'allowed_roles' => ['Leitung'],
//     ],
// ]);

// ---------------------------------------------------------------------
// Anmeldung und Log
// ---------------------------------------------------------------------
// define('SESSION_DAYS', 7);          // So viele Tage ohne Benutzung bleibt man angemeldet (MiData erlaubt normalerweise höchstens 7).
// define('ROLE_CHECK_MINUTES', 30);   // So oft lädt die App die Rollen neu aus der MiData.
// define('LOG_RETENTION_DAYS', 365);  // Ältere Einträge im Log werden gelöscht.

// ---------------------------------------------------------------------
// Texte
// ---------------------------------------------------------------------
// define('APP_NAME', 'Schloss');
// define('APP_SUBTITLE', 'Schloss öffnen und schliessen');
// define('APP_LOGIN_TEXT', 'Bitte melde dich mit deinem MiData-Account an.');
// define('APP_LOGIN_BUTTON_TEXT', 'Mit MiData anmelden');
// define('APP_WARNING_TEXT', 'Hinweis: Verwende die App nur, wenn du persönlich vor Ort bist.');
// define('APP_NO_ACCESS_TEXT', 'Keine passende Rolle für die konfigurierte Abteilung gefunden.');
// define('APP_UNLOCK_BUTTON_TEXT', 'Öffnen');
// define('APP_LOCK_BUTTON_TEXT', 'Schliessen');
// define('APP_LOGOUT_BUTTON_TEXT', 'Logout');
// define('APP_USERNAME_LABEL', 'Benutzername');
// define('APP_EMAIL_LABEL', 'E-Mail');

// ---------------------------------------------------------------------
// Fehlersuche: zeigt angemeldeten Personen auf debug-roles.php ihre MiData-Rollen und die Regeln.
// Danach wieder auf false stellen.
// ---------------------------------------------------------------------
// define('DEBUG_ROLES_ENABLED', false);
