<?php
/*
 * Die Seite der App. Je nach Person sind drei Ansichten möglich:
 *  1. nicht angemeldet, 2. angemeldet ohne Zugriff, 3. die App selbst.
 * Aussehen: assets/app.css, Verhalten: assets/app.js, Daten: api.php
 */
require_once __DIR__ . '/app.php';

header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; "
    . "connect-src 'self'; manifest-src 'self'; worker-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
if (sessionCookieOptions()['secure']) {
    header('Strict-Transport-Security: max-age=31536000'); // Browser benutzen ein Jahr lang nur noch HTTPS.
}

$appName = setting('APP_NAME', 'Chutze RWA');
$person = currentPerson();
$displayName = $person['scout_name'] !== '' ? $person['scout_name'] : $person['user_name'];
$access = currentAccess();
$canOperate = $access['lock'] !== null;
$isAdmin = $access['admin'] !== null;
$view = !isLoggedIn() ? 'login' : ($canOperate || $isAdmin ? 'app' : 'no-access');

$loginMessages = [
    'abgelaufen' => 'Deine Anmeldung ist abgelaufen. Melde dich nochmals an.',
    'abgebrochen' => 'Die Anmeldung wurde abgebrochen.',
    'fehler' => 'Die Anmeldung bei MiData hat nicht geklappt. Versuche es in ein paar Minuten nochmals.',
];
$loginMessage = $loginMessages[(string)($_GET['login'] ?? '')] ?? '';

/** Datei mit Versionsnummer, damit das Handy nach einem Update nicht die alte Datei zeigt. */
function asset($path) {
    return e($path . '?v=' . substr(md5((string)@filemtime(__DIR__ . '/' . $path)), 0, 8));
}

function icon($name) {
    return '<svg class="icon" aria-hidden="true"><use href="#icon-' . $name . '"></use></svg>';
}

if ($view === 'app') {
    $stored = storedNukiStatus();
    $isCurrent = $stored['error'] === null && time() - $stored['fetched_at'] <= 60
        && !isOutdatedByOperation($stored['fetched_at']);
    $boot = [
        'csrf' => csrfToken(),
        'can_operate' => $canOperate,
        'is_admin' => $isAdmin,
        'status' => $isCurrent ? statusForDisplay($stored, storedNukiLog()['entries'], $isAdmin) : null,
        'labels' => [
            'unlock' => setting('APP_UNLOCK_BUTTON_TEXT', 'Öffnen'),
            'lock' => setting('APP_LOCK_BUTTON_TEXT', 'Schliessen'),
        ],
    ];
}
?>
<!DOCTYPE html>
<html lang="de-CH">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= e($appName) ?></title>
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#3d2f22">
    <meta name="color-scheme" content="light dark">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= e($appName) ?>">
    <link rel="manifest" href="manifest.php">
    <link rel="icon" href="<?= asset('assets/icons/favicon.svg') ?>" type="image/svg+xml">
    <link rel="icon" href="<?= asset('assets/icons/icon-192.png') ?>" type="image/png" sizes="192x192">
    <link rel="apple-touch-icon" href="<?= asset('assets/icons/apple-touch-icon.png') ?>">
    <link rel="preload" href="assets/fonts/signika.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= asset('assets/app.css') ?>">
</head>
<body class="view-<?= e($view) ?>">

<svg class="icon-library" aria-hidden="true">
    <symbol id="keyhole" viewBox="0 0 100 140"><path d="M35 72.6a34 34 0 1 1 30 0l13 57.2q1.3 6.2-5 6.2H27q-6.3 0-5-6.2z"/></symbol>
    <symbol id="icon-lock" viewBox="0 0 24 24"><path d="M9.2 13.1a5 5 0 1 1 5.6 0l1.9 7.4H7.3z"/></symbol>
    <symbol id="icon-history" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M12 7v5.2l3.4 2"/></symbol>
    <symbol id="icon-admin" viewBox="0 0 24 24"><path d="M5 6.5h1M5 12h1M5 17.5h1M10 6.5h9M10 12h9M10 17.5h9"/></symbol>
    <symbol id="icon-person" viewBox="0 0 24 24"><circle cx="12" cy="8.2" r="3.9"/><path d="M4.6 20.3c.9-3.8 3.8-5.8 7.4-5.8s6.5 2 7.4 5.8"/></symbol>
    <symbol id="icon-refresh" viewBox="0 0 24 24"><path d="M19.5 12a7.5 7.5 0 1 1-2.2-5.3M19.5 3.5v4h-4"/></symbol>
</svg>

<?php if ($view !== 'app'): ?>
<main class="gate">
    <svg class="gate-keyhole" aria-hidden="true"><use href="#keyhole"></use></svg>

    <?php if ($view === 'login'): ?>
        <div class="gate-text">
            <h1><?= e($appName) ?></h1>
            <p class="gate-subtitle"><?= e(setting('APP_SUBTITLE', 'MiData Nuki Smart Lock Control')) ?></p>
            <?php if ($loginMessage !== ''): ?>
                <p class="gate-message" role="alert"><?= e($loginMessage) ?></p>
            <?php else: ?>
                <p><?= e(setting('APP_LOGIN_TEXT', 'Bitte melde dich mit deinem MiData-Account an.')) ?></p>
            <?php endif; ?>
            <a class="button button-main" href="auth.php?action=login"><?= e(setting('APP_LOGIN_BUTTON_TEXT', 'Mit MiData anmelden')) ?></a>
        </div>
    <?php else: ?>
        <div class="gate-text">
            <h1>Kein Zugriff</h1>
            <p><?= e(setting('APP_NO_ACCESS_TEXT', 'Keine passende Rolle für die konfigurierte Abteilung gefunden.')) ?></p>
            <p>Du bist angemeldet als <?= e($displayName) ?>. Brauchst du Zugriff, melde dich bei der Abteilungsleitung.</p>
            <a class="button button-main" href="auth.php?action=recheck">Nochmals prüfen</a>
            <a class="button button-quiet" href="auth.php?action=logout"><?= e(setting('APP_LOGOUT_BUTTON_TEXT', 'Logout')) ?></a>
            <?php if (isDebugRolesEnabled()): ?>
                <p><a href="debug-roles.php"><?= e(setting('APP_DEBUG_LINK_TEXT', 'Rollen-Debug öffnen')) ?></a></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <p class="credits">Erstellt durch <?= e(setting('APP_AUTHOR', 'Woody')) ?> – <?= e(setting('APP_VERSION', '2026')) ?></p>
</main>

<?php else: ?>
<main class="screen">

    <section class="view lock-view" id="view-schloss">
        <div class="hero" id="hero" data-state="loading">
            <div class="hero-light"></div>
            <svg class="hero-keyhole" aria-hidden="true"><use href="#keyhole"></use></svg>

            <header class="hero-top">
                <div>
                    <h1 id="lock-name"><?= e($appName) ?></h1>
                    <button type="button" class="stand" id="refresh"><span id="stand">Zustand wird geladen</span><?= icon('refresh') ?></button>
                </div>
                <p class="battery" id="battery" hidden>
                    <span class="only-for-screenreaders">Batterie</span>
                    <span id="battery-text"></span>
                    <svg class="battery-icon" viewBox="0 0 28 14" aria-hidden="true">
                        <rect class="battery-case" x="1" y="1" width="23" height="12" rx="3"/>
                        <rect class="battery-level" id="battery-level" x="3.5" y="3.5" width="0" height="7" rx="1"/>
                        <path class="battery-tip" d="M26.2 5v4"/>
                    </svg>
                </p>
            </header>

            <div class="hero-bottom">
                <p class="state" id="state" role="status">&nbsp;</p>
                <p class="last" id="last">&nbsp;</p>
            </div>
        </div>

        <div class="controls">
            <div id="notices" role="alert"></div>
            <?php if ($canOperate): ?>
                <div class="buttons">
                    <button type="button" class="button button-open" id="unlock"><?= e(setting('APP_UNLOCK_BUTTON_TEXT', 'Öffnen')) ?></button>
                    <button type="button" class="button button-close" id="lock"><?= e(setting('APP_LOCK_BUTTON_TEXT', 'Schliessen')) ?></button>
                </div>
                <p class="hint"><?= e(setting('APP_WARNING_TEXT', 'Hinweis: Verwende die App nur, wenn du persönlich vor Ort bist.')) ?></p>
            <?php else: ?>
                <p class="hint">Du siehst den Zustand und das Log. Bedienen darfst du das Schloss nicht.</p>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($canOperate): ?>
    <section class="view page" id="view-verlauf" hidden>
        <h1>Dein Verlauf</h1>
        <p class="intro">Was du über die App bedient hast. Das sehen nur du und die Admins.</p>
        <div class="log" id="log-mine"></div>
    </section>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
    <section class="view page" id="view-admin" hidden>
        <h1>Admin</h1>
        <div class="segments" role="group" aria-label="Was möchtest du sehen?">
            <button type="button" data-panel="all" aria-pressed="true">Personen</button>
            <button type="button" data-panel="device" aria-pressed="false">Schloss</button>
            <button type="button" data-panel="system" aria-pressed="false">System</button>
        </div>
        <div id="panel-all">
            <p class="intro">Wer hat was über die App bedient?</p>
            <div class="log" id="log-all"></div>
        </div>
        <div id="panel-device" hidden>
            <p class="intro">Alles, was das Schloss selbst meldet: auch von Hand, am Keypad und durch Auto-Lock.</p>
            <div class="log" id="log-device"></div>
        </div>
        <div id="panel-system" hidden>
            <p class="intro">Funktioniert alles? Wenn nicht, steht hier, was zu tun ist.</p>
            <div id="system"></div>
        </div>
    </section>
    <?php endif; ?>

    <section class="view page" id="view-profil" hidden>
        <h1><?= e($displayName) ?></h1>
        <dl class="facts">
            <?php if ($person['scout_name'] !== ''): ?>
                <div><dt><?= e(setting('APP_USERNAME_LABEL', 'Benutzername')) ?></dt><dd><?= e($person['user_name']) ?></dd></div>
            <?php endif; ?>
            <div><dt><?= e(setting('APP_EMAIL_LABEL', 'E-Mail')) ?></dt><dd><?= e($_SESSION['user_email'] ?? '') ?></dd></div>
            <?php foreach (['lock' => 'Schloss bedienen als', 'admin' => 'Admin-Bereich als'] as $kind => $label): ?>
                <?php if ($access[$kind] !== null): ?>
                    <div><dt><?= e($label) ?></dt><dd><?= e($access[$kind]['role_name']) ?>, <?= e($access[$kind]['group_name']) ?></dd></div>
                <?php endif; ?>
            <?php endforeach; ?>
        </dl>

        <div class="install" id="install" hidden>
            <h2>Als App aufs Handy</h2>
            <p id="install-text"></p>
            <button type="button" class="button button-main" id="install-button" hidden>App installieren</button>
        </div>

        <h2>Was gespeichert wird</h2>
        <p>Jede Bedienung mit deinem Namen, Datum und Uhrzeit. Du siehst deine eigenen Einträge, Admins sehen alle. Nach etwa <?= e(logRetentionText()) ?> werden sie gelöscht.</p>

        <a class="button button-quiet" href="auth.php?action=logout"><?= e(setting('APP_LOGOUT_BUTTON_TEXT', 'Logout')) ?></a>

        <?php if (isDebugRolesEnabled()): ?>
            <p><a href="debug-roles.php"><?= e(setting('APP_DEBUG_LINK_TEXT', 'Rollen-Debug öffnen')) ?></a></p>
        <?php endif; ?>
        <p class="credits">Erstellt durch <?= e(setting('APP_AUTHOR', 'Woody')) ?> – <?= e(setting('APP_VERSION', '2026')) ?></p>
    </section>
</main>

<nav class="tabs" aria-label="Hauptmenü">
    <a href="#schloss" aria-current="page"><?= icon('lock') ?><span>Schloss</span></a>
    <?php if ($canOperate): ?><a href="#verlauf"><?= icon('history') ?><span>Verlauf</span></a><?php endif; ?>
    <?php if ($isAdmin): ?><a href="#admin"><?= icon('admin') ?><span>Admin</span></a><?php endif; ?>
    <a href="#profil"><?= icon('person') ?><span>Profil</span></a>
</nav>

<script type="application/json" id="boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= asset('assets/app.js') ?>" defer></script>
<?php endif; ?>

<noscript><p class="noscript">Diese App braucht JavaScript. Schalte es in den Einstellungen deines Browsers ein.</p></noscript>
</body>
</html>
