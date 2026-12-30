<?php
/*
 * Was die Seiten index.php und setup.php gemeinsam haben: Schutz-Einstellungen, Kopf und Symbole.
 * Vorher PUBLIC_DIRECTORY setzen: der Ordner, in dem assets/ liegt.
 */

function sendPageHeaders() {
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; "
        . "connect-src 'self'; manifest-src 'self'; worker-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if (isHttps()) {
        header('Strict-Transport-Security: max-age=31536000'); // Browser benutzen ein Jahr lang nur noch HTTPS.
    }
}

/** Datei mit Versionsnummer, damit das Handy nach einem Update nicht die alte Datei zeigt. */
function asset($path) {
    return e($path . '?v=' . substr(md5((string)@filemtime(PUBLIC_DIRECTORY . '/' . $path)), 0, 8));
}

function icon($name) {
    return '<svg class="icon" aria-hidden="true"><use href="#icon-' . $name . '"></use></svg>';
}

/** Daten für die Skripte im Browser. */
function bootData(array $data) {
    return '<script type="application/json" id="boot">'
        . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE)
        . '</script>';
}

function renderPageStart($title, $bodyClass) {
?>
<!DOCTYPE html>
<html lang="de-CH">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= e($title) ?></title>
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#3d2f22">
    <meta name="color-scheme" content="light dark">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= e($title) ?>">
    <link rel="manifest" href="manifest.php">
    <link rel="icon" href="<?= asset('assets/icons/favicon.svg') ?>" type="image/svg+xml">
    <link rel="icon" href="<?= asset('assets/icons/icon-192.png') ?>" type="image/png" sizes="192x192">
    <link rel="apple-touch-icon" href="<?= asset('assets/icons/apple-touch-icon.png') ?>">
    <link rel="preload" href="assets/fonts/signika.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body class="<?= e($bodyClass) ?>">

<svg class="icon-library" aria-hidden="true">
    <symbol id="keyhole" viewBox="0 0 100 140"><path d="M35 72.6a34 34 0 1 1 30 0l13 57.2q1.3 6.2-5 6.2H27q-6.3 0-5-6.2z"/></symbol>
    <symbol id="icon-lock" viewBox="0 0 24 24"><path d="M9.2 13.1a5 5 0 1 1 5.6 0l1.9 7.4H7.3z"/></symbol>
    <symbol id="icon-history" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5.2l3.4 2"/></symbol>
    <symbol id="icon-admin" viewBox="0 0 24 24"><path d="M5 6.5h1M5 12h1M5 17.5h1M10 6.5h9M10 12h9M10 17.5h9"/></symbol>
    <symbol id="icon-person" viewBox="0 0 24 24"><circle cx="12" cy="8.2" r="3.9"/><path d="M4.6 20.3c.9-3.8 3.8-5.8 7.4-5.8s6.5 2 7.4 5.8"/></symbol>
    <symbol id="icon-refresh" viewBox="0 0 24 24"><path d="M19.5 12a7.5 7.5 0 1 1-2.2-5.3M19.5 3.5v4h-4"/></symbol>
    <symbol id="icon-next" viewBox="0 0 24 24"><path d="M9.5 5.5l6.5 6.5-6.5 6.5"/></symbol>
    <symbol id="icon-back" viewBox="0 0 24 24"><path d="M14.5 5.5L8 12l6.5 6.5"/></symbol>
</svg>

<?php
}

function renderPageEnd() {
?>
<noscript><p class="noscript">Diese App braucht JavaScript. Schalte es in den Einstellungen deines Browsers ein.</p></noscript>
</body>
</html>
<?php
}
