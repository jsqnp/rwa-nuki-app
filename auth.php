<?php
/*
 * Anmelden, abmelden und Rollen neu prüfen.
 */
require_once __DIR__ . '/app.php';

$action = $_GET['action'] ?? '';

if ($action === 'login') {
    $state = bin2hex(random_bytes(16));
    $_SESSION['oauth_state'] = $state;

    $params = [
        'client_id' => HITOBITO_CLIENT_ID,
        'redirect_uri' => REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'with_roles groups',
        'state' => $state,
    ];

    redirect(HITOBITO_BASE_URL . '/oauth/authorize?' . http_build_query($params));
}

if ($action === 'logout') {
    endLogin();
    setcookie(session_name(), '', ['expires' => 1] + sessionCookieOptions());
    session_destroy();
    redirect(appUrl('index.php'));
}

// Für Personen ohne Zugriff, die eben erst eine Rolle bekommen haben. Höchstens alle 10 Sekunden.
if ($action === 'recheck') {
    if (time() - (int)($_SESSION['roles_checked_at'] ?? 0) >= 10) {
        keepLoginFresh(true);
    }
    redirect(appUrl('index.php'));
}

http_response_code(400);
echo 'Unbekannte Action';
