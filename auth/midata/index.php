<?php
/*
 * Hierhin schickt MiData die Person nach dem Login zurück (REDIRECT_URI).
 */
require_once __DIR__ . '/../../app.php';

/** Zurück zur Startseite mit einer Meldung. In der installierten App gibt es keinen Zurück-Knopf. */
function loginFailed($reason) {
    redirect(appUrl('index.php') . '?login=' . $reason);
}

$code = (string)($_GET['code'] ?? '');
$state = (string)($_GET['state'] ?? '');
$expectedState = (string)($_SESSION['oauth_state'] ?? '');
unset($_SESSION['oauth_state']);

if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
    loginFailed('abgelaufen');
}

if ($code === '') {
    loginFailed('abgebrochen');
}

// Neue Person, neue Session: Nichts von einer früheren Anmeldung behalten.
$_SESSION = [];
session_regenerate_id(true);

$result = requestMidataToken([
    'grant_type' => 'authorization_code',
    'code' => $code,
    'redirect_uri' => REDIRECT_URI,
]);

if ($result === 'ok') {
    $result = loadMidataProfile();
}

if ($result !== 'ok') {
    endLogin();
    loginFailed('fehler');
}

$_SESSION['last_seen_at'] = time();
$_SESSION['cookie_renewed_at'] = time();
currentAccess();

redirect(appUrl('index.php'));
