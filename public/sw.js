/*
 * Runs in the background of browsers with notifications turned on (My account): shows them, and opens the fax when
 * one is pressed. It doesn't touch the portal's pages or keep copies of anything, so no fax is ever left on a device.
 */
'use strict';

self.addEventListener('install', function () { self.skipWaiting(); });

self.addEventListener('push', function (event) {
    var m = {};
    try {
        m = event.data.json();
    } catch (e) {
        // Shown without details below: browsers insist on a notification for every message
    }
    var jobs = [self.registration.showNotification(m.title || 'Something new in the fax portal', {
        body: m.body || '',
        tag: m.tag || 'fax',
        icon: '/assets/icons/icon-192.png',
        badge: '/assets/icons/badge-96.png',
        data: { url: m.url || '/' }
    })];
    if ('setAppBadge' in navigator && typeof m.unread === 'number') {
        jobs.push(navigator.setAppBadge(m.unread).catch(function () {}));
    }
    event.waitUntil(Promise.all(jobs));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var url = new URL((event.notification.data || {}).url || '/', self.location.origin);
    if (url.origin !== self.location.origin) {
        return;
    }
    // A window already on that page comes forward. Any other is left alone: someone may be filling in a fax there.
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (windows) {
        var open = windows.filter(function (w) { return w.url === url.href; })[0];
        return open ? open.focus() : self.clients.openWindow(url.href);
    }));
});

// The browser changed this device's address by itself: pass the new one on, or notifications would just stop
self.addEventListener('pushsubscriptionchange', function (event) {
    var old = event.oldSubscription;
    if (!old) {
        return;
    }
    event.waitUntil(Promise.resolve(event.newSubscription || self.registration.pushManager.subscribe(old.options)).then(function (now) {
        var keys = now.toJSON().keys;
        return fetch('/push.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({ action: 'renew', old: old.endpoint, endpoint: now.endpoint, key: keys.p256dh, secret: keys.auth })
        });
    }));
});
