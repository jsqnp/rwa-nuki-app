/*
 * Gemeinsame Hilfen für app.js, settings.js und setup.js. Alles hängt an window.App.
 */
window.App = (function () {
    'use strict';

    const boot = JSON.parse(document.getElementById('boot').textContent);
    const byId = (id) => document.getElementById(id);

    /**
     * Baut ein Element. Texte werden immer als Text eingesetzt, nie als HTML.
     * Funktionen in attributes reagieren auf Ereignisse, z. B. { click: () => ... }
     */
    function element(tag, attributes, ...children) {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(attributes || {})) {
            if (typeof value === 'function') {
                node.addEventListener(name, value);
            } else if (value !== null && value !== undefined && value !== false) {
                node.setAttribute(name, value === true ? '' : value);
            }
        }
        node.append(...children.filter((child) => child !== null && child !== undefined && child !== '' && child !== false));
        return node;
    }

    function svg(attributes, childTag, childAttributes) {
        const namespace = 'http://www.w3.org/2000/svg';
        const node = document.createElementNS(namespace, 'svg');
        const child = document.createElementNS(namespace, childTag);
        Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, value));
        Object.entries(childAttributes).forEach(([name, value]) => child.setAttribute(name, value));
        node.append(child);
        return node;
    }

    /** Symbol aus der Sammlung in lib/page.php */
    const icon = (name) => svg({ class: 'icon', 'aria-hidden': 'true' }, 'use', { href: '#icon-' + name });

    /** Grüner Haken oder rotes Kreuz */
    const checkIcon = (isOk) => svg({ viewBox: '0 0 24 24', role: 'img', 'aria-label': isOk ? 'In Ordnung' : 'Problem' },
        'path', { d: isOk ? 'M4.5 12.5l5 5 10-11' : 'M6 6l12 12M18 6L6 18' });

    async function request(parameters, options) {
        let response;
        try {
            response = await fetch('api.php?' + new URLSearchParams(parameters), { cache: 'no-store', credentials: 'same-origin', ...options });
        } catch (error) {
            throw Object.assign(new Error('Keine Verbindung. Prüfe, ob du Internet hast.'), { isConnection: true });
        }

        if (response.status === 401) {
            location.replace(boot.login_url);
            return new Promise(() => {}); // Die Seite wird gleich verlassen.
        }

        const data = await response.json().catch(() => null);
        if (!response.ok || data === null) {
            if (data && (data.error === 'csrf' || data.error === 'access')) {
                location.reload();
                return new Promise(() => {});
            }
            const text = (data && data.message) || 'Der Server antwortet nicht richtig (HTTP ' + response.status + '). Versuche es in einer Minute nochmals.';
            throw Object.assign(new Error(text), { code: data && data.error });
        }
        return data;
    }

    /** Fragt den Server. Bei einem Fehler enthält error.message einen Satz für die Anzeige. */
    const api = (parameters) => request(parameters, { headers: { Accept: 'application/json' } });

    /** Löst etwas aus oder ändert etwas. data braucht es nur für Einstellungen. */
    const send = (parameters, data) => request(parameters, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-CSRF-Token': boot.csrf, ...(data ? { 'Content-Type': 'application/json' } : {}) },
        body: data ? JSON.stringify(data) : undefined,
    });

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

    return { boot, byId, element, icon, checkIcon, api, send, clock, clockWithSeconds, toDate, dayName, moment };
}());
