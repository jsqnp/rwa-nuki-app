/*
 * Verhalten der App im Handy. Alle Daten kommen von api.php.
 */
(function () {
    'use strict';

    const boot = JSON.parse(document.getElementById('boot').textContent);
    const byId = (id) => document.getElementById(id);

    // Nuki bittet um höchstens eine Abfrage pro 30 Sekunden. Der Server hält sich daran.
    const REFRESH_SECONDS = 30;
    // Nach dem Öffnen oder Schliessen: Wartezeiten bis zur nächsten Nachfrage, danach alle 8 Sekunden.
    const OPERATION_DELAYS = [1500, 2000, 2500, 3000, 4000, 5000, 6000, 7000];
    const OPERATION_TIMEOUT = 60 * 1000;

    // -----------------------------------------------------------------
    // Hilfen
    // -----------------------------------------------------------------

    /** Baut ein Element. Texte werden immer als Text eingesetzt, nie als HTML. */
    function element(tag, attributes, ...children) {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(attributes || {})) {
            if (value !== null && value !== undefined) {
                node.setAttribute(name, value);
            }
        }
        node.append(...children.filter((child) => child !== null && child !== undefined && child !== ''));
        return node;
    }

    const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

    /** Fragt den Server. Bei einem Fehler enthält error.message einen Satz für die Anzeige. */
    async function api(parameters, method = 'GET') {
        const headers = { Accept: 'application/json' };
        if (method === 'POST') {
            headers['X-CSRF-Token'] = boot.csrf;
        }

        let response;
        try {
            response = await fetch('api.php?' + new URLSearchParams(parameters), { method, headers, cache: 'no-store', credentials: 'same-origin' });
        } catch (error) {
            throw Object.assign(new Error('Keine Verbindung. Prüfe, ob dein Handy Internet hat.'), { isConnection: true });
        }

        if (response.status === 401) {
            location.replace('index.php?login=abgelaufen');
            return new Promise(() => {}); // Die Seite wird gleich verlassen.
        }

        const data = await response.json().catch(() => null);
        if (!response.ok || data === null) {
            if (data && (data.error === 'csrf' || data.error === 'access')) {
                location.reload();
                return new Promise(() => {});
            }
            throw new Error((data && data.message) || 'Der Server antwortet nicht richtig. Versuche es in einer Minute nochmals.');
        }
        return data;
    }

    // Immer Schweizer Zeit zeigen: Es geht um die Zeit beim Schloss.
    const format = (options) => new Intl.DateTimeFormat('de-CH', { timeZone: 'Europe/Zurich', ...options });
    const clock = format({ hour: '2-digit', minute: '2-digit' });
    const clockWithSeconds = format({ hour: '2-digit', minute: '2-digit', second: '2-digit' });
    const dayNumber = format({ year: 'numeric', month: '2-digit', day: '2-digit' });
    const longDay = format({ weekday: 'long', day: 'numeric', month: 'long' });
    const longDayWithYear = format({ weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    const yearOnly = format({ year: 'numeric' });

    const toDate = (seconds) => new Date(seconds * 1000);

    function dayName(seconds) {
        const date = toDate(seconds);
        const now = new Date();
        if (dayNumber.format(date) === dayNumber.format(now)) {
            return 'Heute';
        }
        if (dayNumber.format(date) === dayNumber.format(new Date(now.getTime() - 86400000))) {
            return 'Gestern';
        }
        return (yearOnly.format(date) === yearOnly.format(now) ? longDay : longDayWithYear).format(date);
    }

    /** "heute um 14:32", "gestern um 09:10", "am Samstag, 20. Dezember, um 18:05" */
    function moment(seconds) {
        const day = dayName(seconds);
        const time = 'um ' + clock.format(toDate(seconds));
        return day === 'Heute' || day === 'Gestern' ? day.toLowerCase() + ' ' + time : 'am ' + day + ', ' + time;
    }

    // -----------------------------------------------------------------
    // Schloss: Zustand anzeigen
    // -----------------------------------------------------------------

    const WORDS = {
        locked: 'Geschlossen',
        unlocked: 'Offen',
        opening: 'Öffnet …',
        closing: 'Schliesst …',
        blocked: 'Blockiert',
        offline: 'Offline',
        unknown: 'Unbekannt',
    };
    const KNOWN_AS = { locked: 'geschlossen', unlocked: 'offen', blocked: 'blockiert' };

    let lastStatus = null;
    let running = null; // 'unlock' oder 'lock', solange eine Bedienung läuft
    let message = null; // Rückmeldung zur letzten Bedienung

    /** Ist der letzte Stand älter als zwei Minuten, zeigt die App ihn nicht mehr als aktuell. */
    function isOutdated(status) {
        return status.problem !== null && status.now - status.fetched_at > 120;
    }

    function visibleState(status) {
        if (running) {
            return running === 'unlock' ? 'opening' : 'closing';
        }
        if (!status) {
            return 'loading';
        }
        if (!status.lock || status.problem === 'setup' || isOutdated(status)) {
            return 'unknown';
        }
        if (status.lock.connection !== 'ok') {
            return 'offline';
        }
        return { locked: 'locked', unlocked: 'unlocked', unlocking: 'opening', locking: 'closing', blocked: 'blocked' }[status.lock.state] || 'unknown';
    }

    function lastOperationText(last) {
        if (!last) {
            return '';
        }
        const verb = last.confirmed
            ? (last.action === 'unlock' ? 'Zuletzt geöffnet ' : 'Zuletzt geschlossen ')
            : (last.action === 'unlock' ? 'Öffnen zuletzt ausgelöst ' : 'Schliessen zuletzt ausgelöst ');
        const person = last.mine ? ' von dir' : (last.who ? ' von ' + last.who : '');
        return verb + moment(last.time) + person + (last.how && !last.mine ? ' ' + last.how : '');
    }

    function noticesFor(status) {
        const notices = [];
        const add = (title, text, isError) => notices.push({ title, text, isError });

        const isBlocked = status && status.lock && status.lock.state === 'blocked' && !running;
        const blockedAdvice = 'Prüfe, ob die Tür richtig zu ist, und versuche es nochmals.';
        if (message) {
            add(message.title, message.isError && isBlocked ? message.text + ' ' + blockedAdvice : message.text, message.isError);
        }
        if (!status) {
            return notices;
        }

        const lock = status.lock;
        const known = lock && KNOWN_AS[lock.state] ? 'Zuletzt war es ' + KNOWN_AS[lock.state] + ' (Stand ' + moment(status.fetched_at) + ').' : '';

        if (status.problem === 'setup') {
            add('Der Zustand kann nicht gelesen werden.', boot.is_admin
                ? 'Was zu tun ist, steht unter Admin, System.'
                : 'Öffnen und Schliessen kannst du trotzdem versuchen.');
        } else if (status.problem === 'temporary' && !running) {
            add('Nuki antwortet gerade nicht.', isOutdated(status) || !lock ? known : 'Der Zustand ist von ' + clock.format(toDate(status.fetched_at)) + '.');
        }

        if (!lock || status.problem === 'setup' || isOutdated(status)) {
            return notices;
        }

        if (lock.connection !== 'ok') {
            add('Das Schloss ist nicht mit dem Internet verbunden.', known);
        }
        if (isBlocked && !(message && message.isError)) {
            add('Der Motor ist blockiert.', blockedAdvice);
        }
        if (lock.state === 'uncalibrated') {
            add('Das Schloss ist nicht kalibriert.', 'Das geht in der Nuki-App.');
        }
        if (lock.door === 'open' && lock.state === 'locked') {
            add('Die Tür steht offen.', 'Das Schloss ist geschlossen, aber die Tür ist nicht zu.');
        }
        if (lock.battery.critical) {
            add('Die Batterie ist fast leer.', 'Bitte bald wechseln, sonst geht das Schloss nur noch mit dem Schlüssel.');
        }
        if (lock.battery.keypad_critical) {
            add('Die Batterie vom Keypad ist fast leer.', '');
        }
        if (lock.battery.doorsensor_critical) {
            add('Die Batterie vom Türsensor ist fast leer.', '');
        }
        return notices;
    }

    function renderStatus() {
        const status = lastStatus;
        const lock = status && status.lock;
        const state = visibleState(status);

        byId('hero').dataset.state = state;
        const word = WORDS[state] || '\u00a0';
        if (byId('state').textContent !== word) {
            byId('state').textContent = word; // Nur bei einer Änderung: Screenreader lesen es sonst jedes Mal vor.
        }

        if (lock && lock.name) {
            byId('lock-name').textContent = lock.name;
        }
        if (status) {
            byId('stand').textContent = status.fetched_at ? 'Stand ' + clockWithSeconds.format(toDate(status.fetched_at)) : 'Noch kein Stand';
            byId('last').textContent = running ? '\u00a0' : lastOperationText(status.last) || '\u00a0';
        }

        const battery = lock && lock.battery;
        byId('battery').hidden = !battery || status.problem === 'setup';
        if (battery) {
            const percent = battery.percent;
            const isLow = battery.critical;
            byId('battery-text').textContent = percent !== null ? percent + ' %' : (isLow ? 'Fast leer' : 'OK');
            byId('battery-level').setAttribute('width', String(Math.max(1.5, 18 * (percent !== null ? percent : (isLow ? 8 : 100)) / 100)));
        }

        const notices = noticesFor(status);
        const key = JSON.stringify(notices);
        if (byId('notices').dataset.key !== key) {
            byId('notices').dataset.key = key;
            byId('notices').replaceChildren(...notices.map((notice) => element('p', { class: 'notice' + (notice.isError ? ' notice-error' : '') },
                element('strong', {}, notice.title), notice.text)));
        }

        for (const action of ['unlock', 'lock']) {
            const button = byId(action);
            if (button) {
                button.disabled = running !== null;
                button.classList.toggle('is-running', running === action);
                button.textContent = running === action ? WORDS[action === 'unlock' ? 'opening' : 'closing'] : boot.labels[action];
            }
        }
    }

    /** Das Licht soll sich genau vom Schlüsselloch aus ausbreiten. */
    function placeLight() {
        const hero = byId('hero').getBoundingClientRect();
        const keyhole = document.querySelector('.hero-keyhole');
        const box = keyhole.getBoundingClientRect();
        const isMoving = getComputedStyle(keyhole).animationName !== 'none';
        if (hero.width > 0 && !isMoving) {
            byId('hero').style.setProperty('--light-x', Math.round(box.left + box.width / 2 - hero.left) + 'px');
            byId('hero').style.setProperty('--light-y', Math.round(box.top + box.height * 0.3 - hero.top) + 'px');
        }
    }

    let isLoading = false;
    let loadedAt = 0;

    async function loadStatus(isManual) {
        if (isLoading || running) {
            return;
        }
        isLoading = true;
        byId('refresh').setAttribute('aria-busy', 'true');

        try {
            const status = await api(isManual ? { action: 'status', fresh: 1 } : { action: 'status' });
            if (status.can_operate !== boot.can_operate || status.is_admin !== boot.is_admin) {
                location.reload(); // Die Rollen haben sich geändert.
                return;
            }
            loadedAt = Date.now();
            if (!running) {
                lastStatus = status;
                if (message && (isManual || message.isConnection || Date.now() - message.at > 40000)) {
                    message = null; // Alte Rückmeldungen nicht stehen lassen.
                }
            }
        } catch (error) {
            if (!running) {
                message = { title: 'Der Zustand kann nicht geladen werden.', text: error.message, isConnection: true };
                if (Date.now() - loadedAt > 120000) {
                    lastStatus = null;
                }
            }
        } finally {
            isLoading = false;
            byId('refresh').removeAttribute('aria-busy');
            renderStatus();
        }
    }

    // -----------------------------------------------------------------
    // Schloss: Öffnen und Schliessen
    // -----------------------------------------------------------------

    async function operate(action) {
        if (running) {
            return;
        }
        running = action;
        message = null;
        renderStatus();

        const label = boot.labels[action];
        let operation;
        try {
            operation = await api({ action }, 'POST');
            const giveUpAt = Date.now() + OPERATION_TIMEOUT;

            for (let round = 0; operation.result === 'open'; round++) {
                await wait(OPERATION_DELAYS[round] || 8000);
                try {
                    operation = await api({ action: 'operation', id: operation.id });
                } catch (error) {
                    // Kurzer Funk-Ausfall: weiter nachfragen, bis die Zeit um ist.
                    if (Date.now() > giveUpAt) {
                        throw error;
                    }
                }
            }
        } catch (error) {
            // Bricht die Verbindung beim Senden ab, kann der Befehl trotzdem angekommen sein.
            const isLost = !operation && error.isConnection && navigator.onLine;
            operation = { result: isLost ? 'lost' : (operation ? 'unknown' : 'failed'), message: error.message };
        }

        if (operation.status) {
            lastStatus = operation.status;
            loadedAt = Date.now();
        }
        if (operation.result === 'lost') {
            message = { title: 'Die Verbindung ist abgebrochen.', text: 'Vielleicht hat das Schloss den Befehl noch erhalten. Prüfe es vor Ort.', isError: true };
        } else if (operation.result === 'failed') {
            message = { title: label + ' hat nicht geklappt.', text: sentence(operation.message), isError: true };
        } else if (operation.result === 'unknown') {
            message = { title: label + ' wurde ausgelöst.', text: sentence(operation.message) };
        } else if (operation.message) {
            message = { title: sentence(operation.message), text: '' };
        }
        if (message) {
            message.at = Date.now();
        }

        running = null;
        renderStatus();
        if (operation.result === 'lost' || operation.result === 'unknown') {
            setTimeout(() => loadStatus(false), 6000);
        }
    }

    function sentence(text) {
        return text && !/[.!?]$/.test(text) ? text + '.' : text;
    }

    // -----------------------------------------------------------------
    // Log
    // -----------------------------------------------------------------

    /** Eine Zeile im Log. Die drei Logs unterscheiden sich nur in Titel und Zusatz. */
    function logEntry(scope, entry) {
        const isUnlock = entry.action === 'unlock';
        const isOpen = entry.result === 'open'; // ausgelöst, aber nicht bestätigt
        const failed = entry.result === 'failed';
        let title;
        let details;

        if (scope === 'device') {
            title = [element('strong', {}, entry.text)];
            details = [entry.who, entry.how].filter(Boolean).join(', ');
        } else if (scope === 'all') {
            title = [element('strong', {}, entry.who || 'Unbekannt'), failed
                ? (isUnlock ? ' wollte öffnen' : ' wollte schliessen')
                : (isOpen
                    ? (isUnlock ? ' hat Öffnen ausgelöst' : ' hat Schliessen ausgelöst')
                    : (isUnlock ? ' hat geöffnet' : ' hat geschlossen'))];
            details = entry.full_name !== entry.who ? entry.full_name : '';
        } else {
            title = [element('strong', {}, failed
                ? (isUnlock ? 'Öffnen fehlgeschlagen' : 'Schliessen fehlgeschlagen')
                : (isOpen
                    ? (isUnlock ? 'Öffnen ausgelöst' : 'Schliessen ausgelöst')
                    : (isUnlock ? 'Geöffnet' : 'Geschlossen')))];
            details = '';
        }

        return element('li', { class: 'entry', 'data-action': entry.action, 'data-result': entry.result },
            element('time', { datetime: toDate(entry.time).toISOString() }, clock.format(toDate(entry.time))),
            element('span', { class: 'mark' }),
            element('div', {}, ...title,
                details ? element('small', {}, details) : null,
                entry.message ? element('small', { class: 'reason' }, sentence(entry.message)) : null));
    }

    const EMPTY_TEXTS = {
        mine: 'Hier steht noch nichts. Sobald du das Schloss über die App öffnest oder schliesst, erscheint es hier.',
        all: 'Noch niemand hat das Schloss über die App bedient.',
        device: 'Das Schloss hat noch nichts gemeldet.',
    };

    async function loadLog(scope) {
        const box = byId('log-' + scope);
        if (!box || box.getAttribute('aria-busy')) {
            return;
        }
        box.setAttribute('aria-busy', 'true');

        const seen = new Set();
        let list = null;
        let day = '';

        const addPage = (page) => {
            for (const entry of page.entries) {
                if (entry.id && seen.has(entry.id)) {
                    continue;
                }
                seen.add(entry.id);
                if (dayName(entry.time) !== day) {
                    day = dayName(entry.time);
                    list = element('ul', {});
                    box.append(element('h2', {}, day), list);
                }
                list.append(logEntry(scope, entry));
            }
            if (page.next) {
                const more = element('button', { type: 'button', class: 'button button-quiet more' }, 'Ältere anzeigen');
                more.addEventListener('click', async () => {
                    more.disabled = true;
                    try {
                        const nextPage = await api({ action: 'log', scope, before: page.next });
                        more.remove();
                        addPage(nextPage);
                    } catch (error) {
                        more.disabled = false;
                        more.textContent = 'Nochmals versuchen';
                    }
                });
                box.append(more);
            }
        };

        try {
            const page = await api({ action: 'log', scope });
            box.replaceChildren();
            if (page.problem) {
                box.append(element('p', { class: 'notice empty' }, page.problem));
            }
            if (page.entries.length === 0 && !page.problem) {
                box.append(element('p', { class: 'empty' }, EMPTY_TEXTS[scope]));
            }
            addPage(page);
        } catch (error) {
            box.replaceChildren(element('p', { class: 'notice notice-error empty' }, error.message));
        } finally {
            box.removeAttribute('aria-busy');
        }
    }

    // -----------------------------------------------------------------
    // Admin: System
    // -----------------------------------------------------------------

    function checkIcon(isOk) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', isOk ? 'In Ordnung' : 'Problem');
        path.setAttribute('d', isOk ? 'M4.5 12.5l5 5 10-11' : 'M6 6l12 12M18 6L6 18');
        svg.append(path);
        return svg;
    }

    async function loadSystem() {
        const box = byId('system');
        if (box.getAttribute('aria-busy')) {
            return;
        }
        box.setAttribute('aria-busy', 'true');

        try {
            const report = await api({ action: 'system' });
            const list = element('ul', { class: 'checks' }, ...report.checks.map((check) =>
                element('li', { class: check.ok ? 'is-ok' : 'is-bad' }, checkIcon(check.ok),
                    element('div', {}, element('strong', {}, check.title), check.text ? element('p', {}, check.text) : null))));

            const facts = [];
            if (report.lock) {
                const battery = report.lock.battery;
                facts.push(['Batterie', (battery.percent !== null ? battery.percent + ' %' : (battery.critical ? '' : 'In Ordnung'))
                    + (battery.critical ? (battery.percent !== null ? ', ' : '') + 'fast leer' : '') + (battery.charging ? ', lädt' : '')]);
                facts.push(['Türsensor', { open: 'Tür ist offen', closed: 'Tür ist zu' }[report.lock.door] || 'Keiner vorhanden']);
            }
            facts.push(['Zugangsdaten', report.is_private ? 'Ausserhalb der Website' : 'Im Ordner der Website. Besser schützen: ./deploy.sh schuetzen']);
            facts.push(['Admin-Bereich sehen', report.admins.join('; ')]);
            facts.push(['Log wird gelöscht nach', 'etwa ' + report.retention]);
            facts.push(['PHP-Version auf dem Server', report.php]);

            box.replaceChildren(list, element('dl', { class: 'facts' }, ...facts.map(([name, value]) =>
                element('div', {}, element('dt', {}, name), element('dd', {}, value)))));
        } catch (error) {
            box.replaceChildren(element('p', { class: 'notice notice-error empty' }, error.message));
        } finally {
            box.removeAttribute('aria-busy');
        }
    }

    // -----------------------------------------------------------------
    // Menü
    // -----------------------------------------------------------------

    let adminPanel = 'all';

    function showAdminPanel(name) {
        adminPanel = name;
        for (const button of document.querySelectorAll('.segments button')) {
            const isActive = button.dataset.panel === name;
            button.setAttribute('aria-pressed', String(isActive));
            byId('panel-' + button.dataset.panel).hidden = !isActive;
        }
        if (name === 'system') {
            loadSystem();
        } else {
            loadLog(name);
        }
    }

    function currentView() {
        const name = location.hash.slice(1);
        return name && byId('view-' + name) ? name : 'schloss';
    }

    function showView() {
        const name = currentView();
        for (const view of document.querySelectorAll('.view')) {
            view.hidden = view.id !== 'view-' + name;
        }
        for (const link of document.querySelectorAll('.tabs a')) {
            if (link.hash === '#' + name) {
                link.setAttribute('aria-current', 'page');
            } else {
                link.removeAttribute('aria-current');
            }
        }

        if (name === 'verlauf') {
            loadLog('mine');
        } else if (name === 'admin') {
            showAdminPanel(adminPanel);
        } else if (name === 'schloss') {
            refreshIfNeeded(5);
        }
    }

    function refreshIfNeeded(seconds) {
        if (document.visibilityState === 'visible' && currentView() === 'schloss' && Date.now() - loadedAt >= seconds * 1000) {
            loadStatus(false);
        }
    }

    // -----------------------------------------------------------------
    // Als App installieren
    // -----------------------------------------------------------------

    function setUpInstall() {
        const isInstalled = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
        if (isInstalled) {
            return;
        }

        const isApple = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        byId('install').hidden = false;
        byId('install-text').textContent = isApple
            ? 'Tippe in Safari auf „Teilen“ und dann auf „Zum Home-Bildschirm“.'
            : 'Öffne das Menü deines Browsers und wähle „App installieren“ oder „Zum Startbildschirm hinzufügen“.';

        // Chrome und Edge bieten einen direkten Knopf an.
        window.addEventListener('beforeinstallprompt', (event) => {
            event.preventDefault();
            byId('install-text').textContent = 'So öffnest du das Schloss mit einem Tipp vom Startbildschirm.';
            byId('install-button').hidden = false;
            byId('install-button').onclick = () => event.prompt();
        });
        window.addEventListener('appinstalled', () => {
            byId('install').hidden = true;
        });
    }

    // -----------------------------------------------------------------
    // Start
    // -----------------------------------------------------------------

    lastStatus = boot.status;
    renderStatus();
    placeLight();
    new ResizeObserver(placeLight).observe(byId('hero'));

    byId('refresh').addEventListener('click', () => loadStatus(true));
    for (const action of ['unlock', 'lock']) {
        if (byId(action)) {
            byId(action).addEventListener('click', () => operate(action));
        }
    }
    for (const button of document.querySelectorAll('.segments button')) {
        button.addEventListener('click', () => showAdminPanel(button.dataset.panel));
    }

    window.addEventListener('hashchange', showView);
    document.addEventListener('visibilitychange', () => refreshIfNeeded(5));
    window.addEventListener('online', () => refreshIfNeeded(0));
    setInterval(() => refreshIfNeeded(REFRESH_SECONDS), 3000);

    setUpInstall();
    showView();

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js').catch(() => {});
    }
}());
