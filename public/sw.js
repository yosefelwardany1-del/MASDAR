// MASDAR's service worker (S5 1.5, 1.8; the 2026-11-23 meeting: computer, Android and iOS). It lets
// the system be installed on a phone's home screen. It keeps only the offline page: every other
// request goes to the network, so nobody sees stale figures or another person's pages.
const CACHE = 'masdar-offline-v1';
const OFFLINE = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.add(OFFLINE)));
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))));
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    if (event.request.mode !== 'navigate') {
        return;
    }
    event.respondWith(fetch(event.request).catch(() => caches.match(OFFLINE)));
});
