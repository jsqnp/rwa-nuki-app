<?php
/*
 * Die Seite der App. Je nach Person sind drei Ansichten möglich:
 *  1. nicht angemeldet, 2. angemeldet ohne Zugriff, 3. die App selbst.
 * Aussehen: assets/app.css, Verhalten: assets/app.js, Daten: api.php
 */
define('PUBLIC_DIRECTORY', __DIR__);
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/page.php';

if (!isSetUp()) {
    redirect(appUrl('setup.php'));
}

sendPageHeaders();

$appName = setting('APP_NAME', DEFAULT_APP_NAME);
$person = currentPerson();
$displayName = personName($person);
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

if ($view === 'app') {
    $stored = storedNukiStatus();
    $isCurrent = $stored['error'] === null && time() - $stored['fetched_at'] <= 60
        && !isOutdatedByOperation($stored['fetched_at']);
    $boot = [
        'csrf' => csrfToken(),
        'login_url' => 'index.php?login=abgelaufen',
        'can_operate' => $canOperate,
        'is_admin' => $isAdmin,
        'status' => $isCurrent ? statusForDisplay($stored, storedNukiLog()['entries'], $isAdmin) : null,
        'labels' => [
            'unlock' => setting('APP_UNLOCK_BUTTON_TEXT', 'Öffnen'),
            'lock' => setting('APP_LOCK_BUTTON_TEXT', 'Schliessen'),
        ],
    ];
}

renderPageStart($appName, 'view-' . $view);
?>
<?php if ($view !== 'app'): ?>
<main class="gate">
    <svg class="gate-keyhole" aria-hidden="true"><use href="#keyhole"></use></svg>

    <?php if ($view === 'login'): ?>
        <div class="gate-text">
            <h1><?= e($appName) ?></h1>
            <p class="gate-subtitle"><?= e(setting('APP_SUBTITLE', 'Schloss öffnen und schliessen')) ?></p>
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
            <button type="button" data-panel="settings" aria-pressed="false">Einstellungen</button>
        </div>
        <div id="panel-all">
            <p class="intro">Wer hat was über die App bedient?</p>
            <div class="log" id="log-all"></div>
        </div>
        <div id="panel-device" hidden>
            <p class="intro">Alles, was das Schloss selbst meldet: auch von Hand, am Keypad und durch Auto-Lock.</p>
            <div class="log" id="log-device"></div>
        </div>
        <div id="panel-settings" hidden>
            <div id="settings"></div>
            <h2>Funktioniert alles?</h2>
            <div id="system"></div>
        </div>
    </section>

    <section class="view page" id="view-einstellung" hidden></section>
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

<?= bootData($boot) ?>

<script src="<?= asset('assets/base.js') ?>" defer></script>
<?php if ($isAdmin): ?><script src="<?= asset('assets/settings.js') ?>" defer></script><?php endif; ?>

<script src="<?= asset('assets/app.js') ?>" defer></script>
<?php endif; ?>

<?php renderPageEnd();
