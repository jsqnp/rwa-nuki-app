/*
 * Einstellungen: wer das Schloss bedient, wer Admin ist, welches Schloss, wie die App heisst.
 * Läuft im Admin-Bereich (index.php) und in der Ersteinrichtung (setup.php).
 *
 * Übersicht in #settings, Unterseiten in #view-einstellung. Jede Unterseite kommt auf einen Stapel
 * und in den Verlauf des Browsers. So funktioniert auch die Zurück-Taste vom Handy.
 */
(function () {
    'use strict';

    const { boot, byId, element, icon, checkIcon, api, send, moment } = window.App;

    const overview = byId('settings');
    const detail = byId('view-einstellung');
    const pages = []; // offene Unterseiten: Funktionen, die den Inhalt bauen
    const groups = new Map(); // geladene MiData-Gruppen
    let settings = null; // Antwort von api.php?action=settings
    let note = { text: '', isError: false, at: 0 }; // Rückmeldung nach dem Speichern, bleibt kurz stehen
    let isLoading = false;
    let shown = null; // merkt sich, welche Seite zuletzt aufgebaut wurde

    // -----------------------------------------------------------------
    // Seiten öffnen und schliessen
    // -----------------------------------------------------------------

    function openPage(build) {
        pages.push(build);
        history.pushState({ depth: pages.length }, '', '#einstellung');
        showPage();
    }

    const closePages = (count) => history.go(-count);

    window.addEventListener('popstate', (event) => {
        const depth = (event.state && event.state.depth) || 0;
        if (depth > pages.length) {
            history.back(); // Diese Seite gibt es nicht mehr, z. B. nach dem Speichern.
            return;
        }
        if (depth !== pages.length) {
            pages.length = depth;
            showPage();
        }
    });

    async function showPage() {
        window.dispatchEvent(new Event('settings-page'));
        const ticket = {};
        shown = ticket;

        if (pages.length === 0) {
            return;
        }

        const back = element('button', { type: 'button', class: 'back', click: () => closePages(1) }, icon('back'), 'Zurück');
        let content = pages[pages.length - 1]();
        if (content instanceof Promise) {
            detail.replaceChildren(back, element('p', { class: 'intro', role: 'status' }, 'Wird geladen …'));
            try {
                content = await content;
            } catch (error) {
                content = [notice(error.message, true)];
            }
            if (shown !== ticket) {
                return; // Die Person ist schon weitergegangen.
            }
        }

        detail.replaceChildren(back, ...content.filter(Boolean));
        detail.scrollTop = 0;
        window.scrollTo(0, 0);
        const heading = detail.querySelector('h1');
        if (heading) {
            heading.tabIndex = -1;
            heading.focus({ preventScroll: true });
        }
    }

    // -----------------------------------------------------------------
    // Bausteine
    // -----------------------------------------------------------------

    const notice = (text, isError) => element('p', { class: 'notice ' + (isError ? 'notice-error' : 'notice-ok'), role: isError ? 'alert' : 'status' }, text);

    const savedNote = () => (Date.now() - note.at < 8000 ? notice(note.text, note.isError) : null);

    /** Eine Zeile zum Antippen. isDone zeigt in der Einrichtung, was noch fehlt. */
    const row = (title, text, onOpen, isDone) => element('li', {},
        element('button', { type: 'button', class: 'row', click: onOpen },
            isDone === undefined ? null : element('span', { class: 'row-mark' + (isDone ? ' is-ok' : '') }, isDone ? checkIcon(true) : null),
            element('span', {}, element('strong', {}, title), text ? element('small', {}, text) : null),
            icon('next')));

    const rows = (...items) => element('ul', { class: 'rows' }, ...items);

    const button = (text, style, onClick) => element('button', { type: 'button', class: 'button button-' + style, click: onClick }, text);

    /** Auswahl zum Ankreuzen. type: checkbox oder radio */
    const choice = (type, name, label, text, isChecked, onChange, isDisabled) => element('label', { class: 'choice' + (isDisabled ? ' is-disabled' : '') },
        element('input', { type, name, checked: isChecked, disabled: isDisabled, change: (event) => onChange(event.target.checked) }),
        element('span', {}, label, text ? element('small', {}, text) : null));

    /** Führt etwas aus, sperrt solange den Knopf und zeigt einen Fehler darüber. */
    async function run(control, messageBox, work) {
        control.disabled = true;
        messageBox.replaceChildren();
        try {
            await work();
        } catch (error) {
            messageBox.replaceChildren(notice(error.message, true));
        } finally {
            control.disabled = false;
        }
    }

    /** Speichert, merkt sich den neuen Stand und geht so viele Seiten zurück. */
    async function save(part, data, pageCount) {
        try {
            settings = await send({ action: 'settings', part }, { version: settings.version, ...data });
            note = { text: boot.is_setup ? 'Gespeichert.' : 'Gespeichert. Das gilt ab sofort für alle.', isError: false, at: Date.now() };
        } catch (error) {
            groups.clear(); // Vielleicht hat sich in der MiData etwas geändert.
            if (error.code !== 'conflict') {
                throw error;
            }
            settings = await api({ action: 'settings' });
            note = { text: error.message, isError: true, at: Date.now() };
        }
        closePages(pageCount);
    }

    async function loadGroup(id) {
        if (!groups.has(id)) {
            groups.set(id, await api({ action: 'group', id }));
        }
        return groups.get(id);
    }

    // -----------------------------------------------------------------
    // Übersicht
    // -----------------------------------------------------------------

    function describeRoles(rule) {
        if (rule.all_roles) {
            return 'alle';
        }
        return rule.roles.length <= 2 ? rule.roles.join(', ') : rule.roles.length + ' Rollen';
    }

    const describeRules = (rules) => rules.map((rule) => rule.name + ' (' + describeRoles(rule) + ')').join(', ') || 'Noch niemand';

    function renderOverview() {
        const isSetup = Boolean(boot.is_setup);
        const mark = (isDone) => (isSetup ? isDone : undefined);
        const lastChange = settings.history[0];

        overview.replaceChildren(...[
            savedNote(),
            rows(
                row('Wer darf das Schloss bedienen?', describeRules(settings.access), () => openPage(() => rulesPage('access')), mark(settings.access.length > 0)),
                row('Wer ist Admin?', describeRules(settings.admin), () => openPage(() => rulesPage('admin')), mark(settings.own_admin !== null)),
                row('Nuki-Schloss', settings.lock ? lockName() : 'Noch keines gewählt', () => openPage(lockPage), mark(settings.lock !== null)),
                ...(isSetup ? [] : [
                    row('Name der App', settings.name, () => openPage(namePage)),
                    lastChange ? row('Letzte Änderungen', moment(lastChange.time) + ' von ' + (lastChange.who || 'unbekannt'), () => openPage(historyPage)) : null,
                ])),
        ].filter(Boolean));
    }

    async function show() {
        if (settings) {
            renderOverview();
        }
        if (isLoading) {
            return;
        }
        isLoading = true;
        try {
            const answer = await api({ action: 'settings' });
            if (!settings || answer.version >= settings.version) {
                settings = answer; // Nie einen älteren Stand übernehmen als den eben gespeicherten.
            }
            if (pages.length === 0) {
                renderOverview();
            }
        } catch (error) {
            if (!settings) {
                overview.replaceChildren(notice(error.message, true));
            }
        } finally {
            isLoading = false;
        }
    }

    const lockName = () => settings.lock.name || 'Schloss ' + settings.lock.id;

    function historyPage() {
        return [
            element('h1', {}, 'Letzte Änderungen'),
            element('ul', { class: 'changes' }, ...settings.history.map((entry) => element('li', {},
                element('small', {}, moment(entry.time) + ' von ' + (entry.who || 'unbekannt')), entry.text))),
        ];
    }

    // -----------------------------------------------------------------
    // Gruppen und Rollen
    // -----------------------------------------------------------------

    /** Die Gruppen, die das Schloss bedienen (access) oder Admin sind (admin). */
    function rulesPage(part) {
        const isAdmin = part === 'admin';
        const own = isAdmin ? settings.own_admin : settings.own_access;
        const describe = (rule) => {
            const names = rule.roles.length > 4 ? rule.roles.slice(0, 3).join(', ') + ' und ' + (rule.roles.length - 3) + ' weitere' : rule.roles.join(', ');
            return (rule.all_roles ? 'Alle Rollen' : names) + (rule.include_subgroups ? ', auch in Untergruppen' : '');
        };

        return [
            element('h1', {}, isAdmin ? 'Wer ist Admin?' : 'Wer darf das Schloss bedienen?'),
            element('p', { class: 'intro' }, isAdmin
                ? 'Admins sehen das ganze Log und ändern diese Einstellungen, auch wer das Schloss bedienen darf.'
                : 'Alle, die in der MiData eine dieser Rollen haben.'),
            savedNote(),
            settings[part].length ? rows(...settings[part].map((rule, index) =>
                row(rule.name, describe(rule), () => openPage(() => rulePage(part, index, rule.group_id))))) : null,
            button('Gruppe hinzufügen', settings[part].length ? 'quiet' : 'main', () => openPage(() => ownGroupsPage(part))),
            settings[part].length ? element('p', { class: 'hint' }, own
                ? 'Du selbst gehörst dazu: ' + own + '.'
                : (isAdmin ? 'Du selbst gehörst noch nicht dazu.' : 'Du selbst gehörst nicht dazu und kannst das Schloss nicht bedienen.')) : null,
        ];
    }

    async function ownGroupsPage(part) {
        const own = (await api({ action: 'group' })).groups;
        const messageBox = element('div', {});
        const field = element('input', { type: 'text', inputmode: 'numeric', autocomplete: 'off' });
        const openButton = element('button', { type: 'submit', class: 'button button-quiet' }, 'Suchen');
        const search = () => run(openButton, messageBox, async () => {
            // Auch eine ganze Adresse aus der MiData ist recht.
            const id = Number((field.value.match(/groups\/(\d+)/) || field.value.match(/\d+/) || []).pop() || 0);
            if (!id) {
                throw new Error('Gib die Nummer der Gruppe ein.');
            }
            await loadGroup(id);
            openPage(() => groupPage(part, id));
        });

        return [
            element('h1', {}, 'Welche Gruppe?'),
            element('p', { class: 'intro' }, 'Deine Gruppen in der MiData. Von dort kommst du auch zu ihren Untergruppen.'),
            rows(...own.map((group) => row(group.name, group.type, () => openPage(() => groupPage(part, group.id))))),
            element('h2', {}, 'Eine andere Gruppe'),
            element('form', { submit: (event) => { event.preventDefault(); search(); } },
                element('label', { class: 'field' }, 'Nummer der Gruppe', field),
                element('p', { class: 'hint' }, 'Sie steht in der MiData in der Adresszeile, zum Beispiel …/groups/4711.'),
                messageBox, openButton),
        ];
    }

    /** Eine Gruppe ansehen: auswählen oder zu den Gruppen darunter und darüber gehen. */
    async function groupPage(part, id) {
        const group = await loadGroup(id);
        const existing = settings[part].findIndex((rule) => rule.group_id === group.id);
        const go = (target) => row(target.name, target.type, () => openPage(() => groupPage(part, target.id)));

        return [
            element('h1', {}, group.name),
            element('p', { class: 'intro' }, (group.type ? group.type + ', ' : '') + 'Nummer ' + group.id),
            button(existing >= 0 ? 'Schon in der Liste: ändern' : 'Diese Gruppe wählen', 'main',
                () => openPage(() => rulePage(part, existing >= 0 ? existing : null, group.id))),
            group.children.length ? element('h2', {}, 'Untergruppen') : null,
            group.children.length ? rows(...group.children.map(go)) : null,
            group.parent ? element('h2', {}, 'Übergeordnet') : null,
            group.parent ? rows(go(group.parent)) : null,
        ];
    }

    /** Vorschlag für eine neue Gruppe: in einer Abteilung die Leitung, in einem Gremium alle. Admin nur, wer die Gruppe leitet. */
    function suggestRule(part, group) {
        const isLeader = part === 'admin' ? /^(Abteilungsleiter|Leit)/ : /^(Abteilungs|Stufen|Einheits|Mit)leiter/;
        const roles = group.roles.filter((role) => isLeader.test(role.name) && role.section === 'leitung' && !(part === 'admin' && role.below));
        const isForAll = part === 'access' && !group.is_layer;
        return { include_subgroups: part === 'access' && group.is_layer, all_roles: isForAll, roles: isForAll ? [] : roles.map((role) => role.name) };
    }

    const SECTIONS = { leitung: 'Leitung', aemter: 'Weitere Aufgaben', mitglieder: 'Mitglieder', andere: 'Andere' };

    async function rulePage(part, index, groupId) {
        const saved = index === null ? null : settings[part][index];
        const pageCount = pages.length - 1; // danach zurück zur Liste der Gruppen
        const messageBox = element('div', {});
        const remove = saved && settings[part].length > 1 ? removeButton(part, index, pageCount) : null;

        let group;
        try {
            group = await loadGroup(groupId);
        } catch (error) {
            // Eine Gruppe, die es nicht mehr gibt, muss sich trotzdem entfernen lassen.
            return [element('h1', {}, saved ? saved.name : 'Gruppe'), notice(error.message, true), remove];
        }

        const start = saved || suggestRule(part, group);
        const rule = { below: start.include_subgroups, all: start.all_roles, roles: new Set(start.roles) };
        const known = new Set(group.roles.map((role) => role.name));
        const roles = group.roles.concat(start.roles.filter((name) => !known.has(name)).map((name) => ({ name, section: 'andere', below: false })));
        const isVisible = (role) => rule.below || !role.below || (saved && saved.roles.includes(role.name) && !saved.include_subgroups);
        const roleBox = element('div', {});

        const renderRoles = () => {
            const visible = roles.filter(isVisible);
            const hasYoung = visible.some((role) => role.young);
            if (rule.all) {
                roleBox.replaceChildren(...(hasYoung ? [notice(part === 'admin'
                    ? 'Achtung: Damit wären auch Kinder und Jugendliche Admins.'
                    : 'Achtung: Damit können auch Kinder und Jugendliche das Schloss öffnen.', true)] : []));
                return;
            }
            roleBox.replaceChildren(...Object.entries(SECTIONS).flatMap(([section, title]) => {
                const list = visible.filter((role) => role.section === section);
                return list.length === 0 ? [] : [
                    element('h2', {}, title),
                    section === 'mitglieder' && hasYoung ? element('p', { class: 'hint' }, 'Darunter sind auch Kinder und Jugendliche.') : '',
                    ...list.map((role) => choice('checkbox', 'role', role.name, '', rule.roles.has(role.name), (isChecked) => {
                        rule.roles[isChecked ? 'add' : 'delete'](role.name);
                    })),
                ];
            }).filter(Boolean));
        };
        renderRoles();

        const saveButton = element('button', { type: 'submit', class: 'button button-main' }, 'Speichern');
        const submit = (event) => {
            event.preventDefault();
            run(saveButton, messageBox, () => save(part, {
                index: index === null ? undefined : index,
                group_id: group.id,
                include_subgroups: rule.below,
                all_roles: rule.all,
                roles: rule.all ? [] : roles.filter((role) => isVisible(role) && rule.roles.has(role.name)).map((role) => role.name),
            }, pageCount));
        };

        const allText = part === 'admin' ? 'Jede Person in dieser Gruppe ist Admin.' : 'Jede Person in dieser Gruppe darf das Schloss bedienen.';
        return [
            element('h1', {}, group.name),
            element('p', { class: 'intro' }, part === 'admin' ? 'Wer aus dieser Gruppe ist Admin?' : 'Wer aus dieser Gruppe darf das Schloss bedienen?'),
            element('form', { submit },
                element('div', { role: 'radiogroup', 'aria-label': 'Wer aus der Gruppe?' },
                    choice('radio', 'who', 'Nur bestimmte Rollen', '', !rule.all, () => { rule.all = false; renderRoles(); }),
                    choice('radio', 'who', 'Alle', allText, rule.all, () => { rule.all = true; renderRoles(); })),
                choice('checkbox', 'below', 'Auch in Untergruppen', 'Gilt für alle Gruppen, die in der MiData darunter liegen.', rule.below, (isChecked) => {
                    rule.below = isChecked;
                    renderRoles();
                }),
                roleBox,
                element('div', { class: 'actions' }, messageBox, saveButton)),
            remove,
        ];
    }

    /** Entfernen braucht zwei Tipps. */
    function removeButton(part, index, pageCount) {
        const messageBox = element('div', {});
        const control = button('Gruppe entfernen', 'quiet', () => {
            if (!control.dataset.sure) {
                control.dataset.sure = 'yes';
                control.textContent = 'Wirklich entfernen?';
                return;
            }
            run(control, messageBox, () => save(part, { index, remove: true }, pageCount));
        });
        return element('div', { class: 'remove' }, messageBox, control);
    }

    // -----------------------------------------------------------------
    // Nuki-Schloss
    // -----------------------------------------------------------------

    function lockPage() {
        if (!settings.has_token) {
            return tokenPage();
        }

        return [
            element('h1', {}, 'Nuki-Schloss'),
            element('p', { class: 'intro' }, settings.lock ? lockName() + ', Nummer ' + settings.lock.id : 'Noch kein Schloss gewählt.'),
            button(settings.lock ? 'Anderes Schloss wählen' : 'Schloss wählen', settings.lock ? 'quiet' : 'main', () => openPage(() => chooseLockPage(''))),
            element('h2', {}, 'Nuki-Token'),
            element('p', {}, 'Mit dem Token bedient die App das Schloss. Er ist hinterlegt'
                + (settings.token_end ? ' und endet auf „' + settings.token_end + '“' : '') + '.'),
            button('Neuen Token hinterlegen', 'quiet', () => openPage(tokenPage)),
        ];
    }

    function tokenPage() {
        const messageBox = element('div', {});
        const field = element('input', { type: 'password', autocomplete: 'off', required: true });
        const checkButton = element('button', { type: 'submit', class: 'button button-main' }, 'Token prüfen');
        const submit = (event) => {
            event.preventDefault();
            run(checkButton, messageBox, async () => {
                const token = field.value;
                const found = await send({ action: 'locks' }, { token });
                openPage(() => chooseLockPage(token, found));
            });
        };

        return [
            element('h1', {}, 'Nuki-Token'),
            element('ol', { class: 'steps' },
                element('li', {}, 'Melde dich auf ', element('a', { href: 'https://web.nuki.io', target: '_blank', rel: 'noopener' }, 'web.nuki.io'), ' an.'),
                element('li', {}, 'Öffne das Menü „API“ und erstelle einen API-Token.'),
                element('li', {}, 'Kreuze nur diese drei Rechte an: „Geräte anzeigen“, „Geräte bedienen“ und „Protokoll ansehen und Benachrichtigungen erhalten“. Entferne alle anderen Häkchen.'),
                element('li', {}, 'Kopiere den Token und füge ihn hier ein.')),
            element('form', { submit },
                element('label', { class: 'field' }, 'Token', field),
                messageBox, checkButton),
            element('p', { class: 'hint' }, 'Der Token ist wie ein Schlüssel: Schicke ihn niemandem.'),
        ];
    }

    /** Ohne token: die Schlösser zum gespeicherten Token. */
    async function chooseLockPage(token, found) {
        const { locks, can_read_log: canReadLog } = found || await send({ action: 'locks' }, {});
        const usable = locks.filter((lock) => lock.usable);
        const current = settings.lock && usable.some((lock) => lock.id === settings.lock.id) ? settings.lock.id : null;
        let selected = usable.length === 1 ? usable[0].id : current;

        const messageBox = element('div', {});
        const saveButton = element('button', { type: 'submit', class: 'button button-main' }, 'Dieses Schloss verwenden');
        const submit = (event) => {
            event.preventDefault();
            run(saveButton, messageBox, async () => {
                if (!selected) {
                    throw new Error('Wähle zuerst ein Schloss.');
                }
                await save('lock', { token, lock_id: selected }, pages.length);
            });
        };

        return [
            element('h1', {}, 'Welches Schloss?'),
            element('p', { class: 'intro' }, 'Danach bedienen alle mit der App dieses Schloss.'),
            canReadLog ? null : notice('Dem Token fehlt das Recht „Protokoll ansehen und Benachrichtigungen erhalten“. Die App läuft trotzdem, zeigt aber nicht, was von Hand oder am Keypad passiert.', true),
            element('form', { submit },
                ...locks.map((lock) => choice('radio', 'lock', lock.name, lock.text + ', Nummer ' + lock.id, lock.id === selected, () => { selected = lock.id; }, !lock.usable)),
                messageBox, saveButton),
        ];
    }

    // -----------------------------------------------------------------
    // Name
    // -----------------------------------------------------------------

    function namePage() {
        const messageBox = element('div', {});
        const field = element('input', { type: 'text', maxlength: '40', autocomplete: 'off', required: true, value: settings.name });
        const saveButton = element('button', { type: 'submit', class: 'button button-main' }, 'Speichern');
        const submit = (event) => {
            event.preventDefault();
            run(saveButton, messageBox, () => save('name', { name: field.value }, 1));
        };

        return [
            element('h1', {}, 'Name der App'),
            element('p', { class: 'intro' }, 'Er steht auf der Login-Seite und unter dem Symbol auf dem Handy.'),
            element('form', { submit }, element('label', { class: 'field' }, 'Name', field), messageBox, saveButton),
        ];
    }

    window.App.settings = {
        show,
        isOpen: () => pages.length > 0,
        leave: () => { pages.length = 0; },
    };
}());
