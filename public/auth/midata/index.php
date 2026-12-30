<?php
/*
 * Hierhin schickt MiData die Person nach dem Login zurück (REDIRECT_URI).
 */
require_once __DIR__ . '/../../../lib/app.php';

// Während der Einrichtung geht es danach dort weiter.
$isSetupPerson = isSetupPerson();
$nextPage = appUrl($isSetupPerson ? 'setup.php' : 'index.php');

/** Zurück mit einer Meldung. In der installierten App gibt es keinen Zurück-Knopf. */
function loginFailed($reason) {
    global $nextPage;
    redirect($nextPage . '?login=' . $reason);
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
$_SESSION = $isSetupPerson ? ['setup' => $_SESSION['setup']] : [];
session_regenerate_id(true);

$result = requestMidataToken([
    'grant_type' => 'authorization_code',
    'code' => $code,
    'redirect_uri' => setting('REDIRECT_URI', ''),
]);

if ($result === 'ok') {
    $result = loadMidataProfile();
}

if ($result !== 'ok') {
    $_SESSION = $isSetupPerson ? ['setup' => $_SESSION['setup']] : [];
    loginFailed('fehler');
}

$_SESSION['last_seen_at'] = time();
$_SESSION['cookie_renewed_at'] = time();
currentAccess();

redirect($nextPage);
