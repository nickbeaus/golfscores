// Service worker: keeps the offline scoring page (and the files it needs) on the phone,
// so it opens even with no signal. Scores themselves live in the page's localStorage, not here.
// Bump CACHE_VERSION whenever play_offline.php or its assets change.
const CACHE_VERSION = 'golf-offline-v5';
const OFFLINE_PAGE = 'play_offline.php';

// Our own files: install fails (and retries next visit) if any of these can't be stored
const LOCAL_FILES = [OFFLINE_PAGE, 'manifest.json', 'icon-192.png', 'icon-180.png'];
// CDN files: best effort, so a CDN hiccup can't block the install; stored on first use otherwise
const CDN_FILES = [
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css',
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js'
];
const PRECACHE = LOCAL_FILES.concat(CDN_FILES);

self.addEventListener('install', event => {
    event.waitUntil(
        caches.open(CACHE_VERSION)
            .then(cache => cache.addAll(LOCAL_FILES)
                .then(() => Promise.all(CDN_FILES.map(url => cache.add(url).catch(() => {})))))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', event => {
    // Drop caches from older versions
    event.waitUntil(
        caches.keys()
            .then(keys => Promise.all(keys.filter(k => k !== CACHE_VERSION).map(k => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

// Network request that gives up after `ms`, so one bar of signal doesn't leave the page hanging
function fetchWithTimeout(request, ms) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('timeout')), ms);
        fetch(request).then(
            response => { clearTimeout(timer); resolve(response); },
            error => { clearTimeout(timer); reject(error); }
        );
    });
}

self.addEventListener('fetch', event => {
    const request = event.request;
    if (request.method !== 'GET') return; // syncing (POST) always goes straight to the server

    const url = new URL(request.url);
    const isOfflinePage = url.origin === self.location.origin && url.pathname.endsWith('/' + OFFLINE_PAGE);

    // The offline page: try the network (and refresh the stored copy), fall back to the stored copy
    if (isOfflinePage) {
        event.respondWith(
            fetchWithTimeout(request, 4000)
                .then(response => {
                    // Never store a redirect (e.g. to the login page) as the offline page
                    if (response.ok && !response.redirected) {
                        const copy = response.clone();
                        caches.open(CACHE_VERSION).then(cache => cache.put(OFFLINE_PAGE, copy));
                    }
                    return response;
                })
                .catch(() => caches.match(OFFLINE_PAGE))
        );
        return;
    }

    // Any other page that can't load (no signal): show the offline page, which lists rounds saved on this phone
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_PAGE)));
        return;
    }

    // Bootstrap from the CDN, icons, manifest: stored copy first
    if (PRECACHE.some(p => request.url.endsWith(p))) {
        event.respondWith(caches.match(request).then(cached => cached || fetch(request).then(response => {
            // CDN files loaded by <link>/<script> tags come back "opaque" (ok is always false), still worth keeping
            if (response.ok || response.type === 'opaque') {
                const copy = response.clone();
                caches.open(CACHE_VERSION).then(cache => cache.put(request, copy));
            }
            return response;
        })));
    }
    // Everything else (round_data.php, other pages' assets) goes to the network as normal
});
