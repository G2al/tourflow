/*
 * Service worker del pannello Queen Travel (scope /admin).
 * Pagine: sempre dalla rete (dati sempre aggiornati), pagina offline se manca la connessione.
 * File statici (css, js, font, icone): dalla cache, aggiornati in background.
 * Le richieste non GET (Livewire, salvataggi) non passano mai dalla cache.
 */
const VERSION = 'qt-admin-v4';
const STATIC_CACHE = `${VERSION}-static`;
const OFFLINE_URL = '/pwa/offline.html';
const PRECACHE = [OFFLINE_URL, '/pwa/icon-192.png', '/images/logo-queen-travel-white.png'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(STATIC_CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => !key.startsWith(VERSION)).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

const isStatic = (url) =>
    url.origin === self.location.origin &&
    /^\/(css|js|fonts|pwa|images)\//.test(url.pathname) &&
    !url.pathname.endsWith('.webmanifest');

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);

    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
        return;
    }

    if (isStatic(url)) {
        event.respondWith(
            caches.open(STATIC_CACHE).then(async (cache) => {
                const cached = await cache.match(request);
                const network = fetch(request)
                    .then((response) => {
                        if (response.ok) cache.put(request, response.clone());
                        return response;
                    })
                    .catch(() => cached);
                return cached || network;
            }),
        );
    }
});
