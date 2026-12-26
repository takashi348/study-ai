/**
 * StudyMate Service Worker
 * - Pre-caches static assets and offline fallback page.
 * - Static assets: cache-first with network fallback.
 * - Main GET pages: network-first (keeps PHP pages & CSRF tokens fresh),
 *   falling back to cache or offline.html when offline.
 * - Never caches POST requests or API/mutation endpoints.
 */

const CACHE_VERSION = 'studymate-v4';
const BASE_PATH = '/study-ai';
const OFFLINE_URL = `${BASE_PATH}/offline.html`;

const STATIC_ASSETS = [
    OFFLINE_URL,
    `${BASE_PATH}/manifest.json`,
    `${BASE_PATH}/assets/css/style.css`,
    `${BASE_PATH}/assets/js/app.js`,
    `${BASE_PATH}/assets/icons/icon-192.png`,
    `${BASE_PATH}/assets/icons/icon-512.png`,
];

const NO_CACHE_PATHS = [
    `${BASE_PATH}/logout.php`,
    `${BASE_PATH}/note_delete.php`,
    `${BASE_PATH}/note_extract.php`,
    `${BASE_PATH}/note_explain.php`,
    `${BASE_PATH}/note_chat.php`,
    `${BASE_PATH}/quiz_generate.php`,
    `${BASE_PATH}/flashcards_generate.php`,
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(CACHE_VERSION)
            .then((cache) => cache.addAll(STATIC_ASSETS))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter((key) => key !== CACHE_VERSION)
                        .map((key) => caches.delete(key))
                )
            )
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    // Only handle GET requests within our origin and app scope.
    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);
    if (url.origin !== self.location.origin || !url.pathname.startsWith(`${BASE_PATH}/`)) {
        return;
    }

    if (NO_CACHE_PATHS.some((path) => url.pathname === path)) {
        return;
    }

    // Navigation / PHP pages: network-first, fallback to cache, then offline page.
    if (request.mode === 'navigate' || url.pathname.endsWith('.php')) {
        event.respondWith(
            fetch(request)
                .then((response) => {
                    if (response && response.ok && response.type === 'basic') {
                        const copy = response.clone();
                        caches.open(CACHE_VERSION).then((cache) => cache.put(request, copy));
                    }
                    return response;
                })
                .catch(() =>
                    caches.match(request).then((cached) => cached || caches.match(OFFLINE_URL))
                )
        );
        return;
    }

    // Static assets (CSS, JS, icons, manifest): cache-first with network fallback.
    event.respondWith(
        caches.match(request).then((cached) => {
            if (cached) {
                return cached;
            }
            return fetch(request)
                .then((response) => {
                    if (response && response.ok && response.type === 'basic') {
                        const copy = response.clone();
                        caches.open(CACHE_VERSION).then((cache) => cache.put(request, copy));
                    }
                    return response;
                })
                .catch(() => caches.match(OFFLINE_URL));
        })
    );
});
