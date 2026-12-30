<?php
/*
 * Ersteinrichtung im Browser. Schritte:
 *  1. Code aus dem Ordner privat eingeben, 2. MiData verbinden, 3. anmelden, 4. Gruppen und Schloss wählen.
 * Danach ist diese Seite geschlossen. Mehr dazu in lib/setup.php.
 */
define('PUBLIC_DIRECTORY', __DIR__);
require_once __DIR__ . '/../lib/app.php';
require_once __DIR__ . '/../lib/page.php';

sendPageHeaders();
header('Cache-Control: no-store');

$problems = setupProblems();
$isOpen = $problems === [] && openSetupCode() !== null;
$error = '';
$form = is_string($_POST['form'] ?? null) ? $_POST['form'] : '';

if ($isOpen && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!isCsrfValid($_POST['csrf'] ?? '')) {
        $error = 'Die Seite war zu lange offen. Versuche es nochmals.';
    } elseif ($form === 'code') {
        if (enterSetupCode($_POST['code'] ?? '')) {
            redirect(appUrl('setup.php'));
        }
        $error = 'Dieser Code stimmt nicht. Schau nochmals in der Datei nach.';
    } elseif ($form === 'midata' && isSetupPerson()) {
        $error = (string)saveMidataAccess($_POST);
        if ($error === '') {
            redirect(appUrl('setup.php'));
        }
    } elseif ($form === 'redirect' && isSetupPerson() && isMidataSetUp()) {
        $error = (string)saveRedirectUri($_POST['redirect'] ?? null);
        if ($error === '') {
            redirect(appUrl('setup.php?adresse=gespeichert'));
        }
    }
}

if ($problems !== []) {
    $step = 'problems';
} elseif (!$isOpen) {
    $step = 'closed';
    http_response_code(404);
} elseif (!isSetupPerson()) {
    $step = 'code';
} elseif (!isMidataSetUp() || ($error !== '' && $form !== 'redirect') || ($_GET['schritt'] ?? '') === 'midata') {
    $step = 'midata';
} elseif (!isLoggedIn()) {
    $step = 'login';
} else {
    $step = 'settings';
}

$loginMessages = [
    'abgelaufen' => 'Die Anmeldung ist abgelaufen. Melde dich nochmals an.',
    'abgebrochen' => 'Die Anmeldung wurde abgebrochen.',
    'fehler' => 'Die Anmeldung bei der MiData hat nicht geklappt. Prüfe die MiData-Angaben und versuche es nochmals.',
];
$loginMessage = $loginMessages[(string)($_GET['login'] ?? '')] ?? '';
$csrfField = '<input type="hidden" name="csrf" value="' . e(csrfToken()) . '">';

/** Was die Person eingegeben hat, sonst der gespeicherte Wert. */
function formValue($name, $saved) {
    return e(is_string($_POST[$name] ?? null) ? $_POST[$name] : $saved);
}

/** Lange Adressen brechen so nach einem Schrägstrich um, nicht mitten im Wort. */
function addressHtml($address) {
    return preg_replace('#(?<=[^/:])/(?=[^/])#', '/<wbr>', e($address));
}

renderPageStart('App einrichten', 'view-setup');
?>
<main class="page setup">

<?php if ($step === 'problems'): ?>
    <h1>App einrichten</h1>
    <p class="intro">Zuerst braucht es noch etwas auf dem Webserver. Lade die Seite danach neu.</p>
    <?php foreach ($problems as $problem): ?>
        <p class="notice notice-error"><?= e($problem) ?></p>
    <?php endforeach; ?>

<?php elseif ($step === 'closed'): ?>
    <h1>Die App ist eingerichtet</h1>
    <p class="intro">Einstellungen ändern Admins direkt in der App.</p>
    <a class="button button-main" href="index.php">Zur App</a>
    <h2>Kein Admin kommt mehr hinein?</h2>
    <p>Lege auf dem Webserver im Ordner „privat“ eine leere Datei mit dem Namen „neu-einrichten.txt“ an und lade diese Seite neu.</p>

<?php elseif ($step === 'code'): ?>
    <h1>App einrichten</h1>
    <p class="intro">Schritt 1 von 4</p>
    <p>Zeige zuerst, dass der Webserver dir gehört: Öffne im Datei-Manager deines Hostings oder mit deinem FTP-Programm den Ordner „privat“. Darin liegt die Datei <strong class="nowrap"><?= e(SETUP_CODE_FILE) ?></strong>. Öffne sie zum Bearbeiten. Dort steht ein Code.</p>
    <form method="post">
        <?= $csrfField ?>
        <input type="hidden" name="form" value="code">
        <label class="field">Code
            <input type="text" name="code" required autofocus autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="30" placeholder="XXXX-XXXX-XXXX">
        </label>
        <?php if ($error !== ''): ?><p class="notice notice-error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <button type="submit" class="button button-main">Weiter</button>
    </form>

<?php elseif ($step === 'midata'): ?>
    <h1>MiData verbinden</h1>
    <p class="intro">Schritt 2 von 4</p>
    <p>Alle melden sich mit ihrem MiData-Login an. Dafür muss die PBS deine App in der MiData eintragen.</p>
    <ol class="steps">
        <li>Fülle den OAuth-Antrag aus. Den Link dazu findest du bei der <a href="https://docu.scout.ch/de/documentation/article-15" target="_blank" rel="noopener">MiData-Dokumentation</a>.</li>
        <li>Gib im Antrag diese Angaben an:
            <dl class="facts">
                <div><dt>Redirect URI</dt><dd class="address"><?= addressHtml(setupRedirectUri()) ?></dd></div>
                <div><dt>Scopes</dt><dd class="address">with_roles, groups</dd></div>
            </dl>
            Hast du schon einen Zugang mit einer anderen Redirect URI? Die kannst du im nächsten Schritt auswählen.
        </li>
        <li>Du bekommst eine Client ID und ein Client Secret. Trage beides unten ein.</li>
    </ol>
    <p>Dauert der Antrag ein paar Tage, komm einfach später mit dem gleichen Code zurück.</p>
    <form method="post" action="setup.php?schritt=midata">
        <?= $csrfField ?>
        <input type="hidden" name="form" value="midata">
        <label class="field">Name der App
            <input type="text" name="name" required maxlength="40" autocomplete="off" placeholder="zum Beispiel Pfadihus" value="<?= formValue('name', setting('APP_NAME', '')) ?>">
        </label>
        <label class="field">MiData
            <select name="site">
                <?php foreach (midataSites() as $host => $site): ?>
                    <option value="<?= e($host) ?>"<?= $host === ($_POST['site'] ?? null) || (!isset($_POST['site']) && $site['address'] === midataUrl('')) ? ' selected' : '' ?>><?= e($site['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">Client ID
            <input type="text" name="client_id" required autocomplete="off" autocapitalize="off" spellcheck="false" value="<?= formValue('client_id', setting('HITOBITO_CLIENT_ID', '')) ?>">
        </label>
        <?php $hasSecret = (string)setting('HITOBITO_CLIENT_SECRET', '') !== ''; ?>
        <label class="field">Client Secret
            <input type="password" name="client_secret" autocomplete="off"<?= $hasSecret ? ' placeholder="gespeichert, leer lassen"' : ' required' ?>>
        </label>
        <?php if ($error !== ''): ?><p class="notice notice-error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <button type="submit" class="button button-main">Prüfen und speichern</button>
        <?php if (isMidataSetUp()): ?><a class="button button-quiet" href="setup.php">Abbrechen</a><?php endif; ?>
    </form>

<?php elseif ($step === 'login'): ?>
    <h1>Jetzt anmelden</h1>
    <p class="intro">Schritt 3 von 4</p>
    <?php if ($loginMessage !== ''): ?><p class="notice notice-error" role="alert"><?= e($loginMessage) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="notice notice-error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <?php if (isset($_GET['adresse'])): ?><p class="notice" role="status">Adresse übernommen. Melde dich jetzt nochmals an.</p><?php endif; ?>
    <p>Melde dich mit deinem eigenen MiData-Login an. Danach kannst du deine Gruppen auswählen.</p>
    <a class="button button-main" href="auth.php?action=login">Mit MiData anmelden</a>

    <h2>„Weiterleitungs-URI ungültig“?</h2>
    <p>Meldet die MiData das, ist dort eine andere Redirect URI eingetragen. Wähle hier die, die in der MiData steht:</p>
    <form method="post" action="setup.php">
        <?= $csrfField ?>
        <input type="hidden" name="form" value="redirect">
        <div class="choices" role="radiogroup" aria-label="Redirect URI in der MiData">
            <?php foreach (redirectUris() as $number => $uri): ?>
                <label class="choice"><input type="radio" name="redirect" value="<?= $number ?>"<?= $uri === setupRedirectUri() ? ' checked' : '' ?>><span><?= addressHtml($uri) ?></span></label>
            <?php endforeach; ?>
        </div>
        <button type="submit" class="button button-quiet">Adresse übernehmen</button>
    </form>
    <p>Steht dort eine ganz andere, bitte die PBS, die erste einzutragen.</p>
    <p><a href="setup.php?schritt=midata">MiData-Angaben ändern</a></p>

<?php else: ?>
    <div id="setup-list">
        <h1>Gruppen und Schloss</h1>
        <p class="intro">Schritt 4 von 4. Angemeldet als <?= e(personName(currentPerson())) ?>.</p>
        <div id="settings"></div>
        <div id="setup-notice" role="alert"></div>
        <button type="button" class="button button-main" id="finish-setup">Einrichtung abschliessen</button>
        <p>Danach gilt nur noch das MiData-Login, und der Code wird gelöscht.</p>
        <p><a href="setup.php?schritt=midata">MiData-Angaben ändern</a></p>
    </div>
    <div id="view-einstellung" hidden></div>

    <?= bootData(['csrf' => csrfToken(), 'login_url' => 'setup.php?login=abgelaufen', 'is_setup' => true]) ?>

    <script src="<?= asset('assets/base.js') ?>" defer></script>
    <script src="<?= asset('assets/settings.js') ?>" defer></script>
    <script src="<?= asset('assets/setup.js') ?>" defer></script>
<?php endif; ?>

</main>
<?php renderPageEnd();
