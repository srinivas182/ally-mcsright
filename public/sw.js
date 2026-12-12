/*
 * RightAlly service worker (PW1, specs/core/17).
 *
 * Privacy first: it never stores pages or data, only the built app files (scripts, styles, fonts, icons) and the
 * offline page. Pages always come from the network; when there is no connection the offline page is shown.
 */
const VERSION = 'rightally-v2';
const OFFLINE = '/offline.html';
const STATIC = /^\/(build|icons)\//;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(VERSION)
            .then((cache) => cache.addAll([OFFLINE, '/icons/icon-192.png']))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter((k) => k !== VERSION)
                        .map((k) => caches.delete(k)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') {
        return;
    }
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));

        return;
    }

    if (STATIC.test(url.pathname)) {
        event.respondWith(
            caches.match(request).then(
                (hit) =>
                    hit ||
                    fetch(request).then((response) => {
                        if (response.ok) {
                            const copy = response.clone();
                            caches
                                .open(VERSION)
                                .then((cache) => cache.put(request, copy));
                        }

                        return response;
                    }),
            ),
        );
    }
});

// Dec 2026: alerts on this phone or computer (new leads, replies). The message carries only who and what, and the
// page to open; tapping it opens (or focuses) RightAlly there.
self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = {
            title: 'RightAlly',
            body: event.data ? event.data.text() : '',
        };
    }
    event.waitUntil(
        self.registration.showNotification(data.title || 'RightAlly', {
            body: data.body || '',
            icon: '/icons/icon-192.png',
            badge: '/icons/icon-192.png',
            data: { url: data.url || '/' },
            requireInteraction: true,
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(
        (event.notification.data && event.notification.data.url) || '/',
        self.location.origin,
    );
    event.waitUntil(
        self.clients
            .matchAll({ type: 'window', includeUncontrolled: true })
            .then((list) => {
                for (const client of list) {
                    if (
                        new URL(client.url).origin === target.origin &&
                        'focus' in client
                    ) {
                        client.navigate(target.href);

                        return client.focus();
                    }
                }

                return self.clients.openWindow(target.href);
            }),
    );
});
