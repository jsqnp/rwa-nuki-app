/*
 * Service Worker: zeigt eine eigene Seite, wenn das Handy kein Internet hat.
 *
 * Absichtlich wird sonst nichts gespeichert: Ein alter Zustand des Schlosses wäre schlimmer als keiner.
 * Nach einer Änderung an offline.html die Nummer in CACHE erhöhen.
 */
const CACHE = 'nuki-offline-2';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE)
        .then((cache) => cache.add(new Request('offline.html', { cache: 'reload' })))
        .then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(caches.keys()
        .then((names) => Promise.all(names.filter((name) => name !== CACHE).map((name) => caches.delete(name))))
        .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);
    const isStartPage = event.request.mode === 'navigate'
        && url.origin === self.location.origin
        && /\/(index\.php)?$/.test(url.pathname)
        && !url.pathname.includes('/auth/');

    if (isStartPage) {
        event.respondWith(fetch(event.request).catch(() => caches.match('offline.html')));
    }
});
