/**
 * Keeps the Travel page on this device so it opens without signal.
 * Its scope is /trips only. The network always wins; the saved copy is used
 * when the network fails. Signing out, or a signed-out answer, deletes the copy.
 */
'use strict';

const CACHE = 'lifedash-travel-v1';
const API = '/api/v1/trips/travel';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });

self.addEventListener('fetch', function (event) {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin) return;
    const page = request.mode === 'navigate' && url.pathname === '/trips';
    const asset = url.pathname.indexOf('/assets/') === 0;
    if (!page && !asset && url.pathname !== API) return;
    event.respondWith(answer(request, page ? '/trips' : request));
});

async function answer(request, key) {
    const cache = await caches.open(CACHE);
    try {
        const response = await fetch(request);
        if (response.status === 401 || (response.redirected && new URL(response.url).pathname === '/login')) {
            await caches.delete(CACHE);
            return response;
        }
        if (response.ok && !response.redirected && response.status === 200) await cache.put(key, response.clone());
        return response;
    } catch (error) {
        const saved = await cache.match(key);
        if (saved) return saved;
        throw error;
    }
}
