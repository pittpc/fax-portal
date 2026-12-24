/* Notifications for this device: the card on My account. Talks to /push.php; sw.js shows them. */
(function () {
    'use strict';

    var card = document.querySelector('[data-push]');
    if (!card) {
        return;
    }
    var on = card.getAttribute('data-push') === 'on';
    var message = card.querySelector('[data-push-message]');
    var part = function (name) { return card.querySelector('[data-push-' + name + ']'); };
    var show = function (name) {
        ['off', 'on', 'cannot'].forEach(function (n) { part(n).classList.toggle('d-none', n !== name); });
    };
    var say = function (text, good) {
        message.textContent = text;
        message.classList.toggle('d-none', !text);
        message.classList.toggle('text-danger', !good);
        message.classList.toggle('text-success', !!good);
    };
    var cannot = function (text) {
        part('cannot').textContent = text;
        show('cannot');
    };

    var ask = function (action, fields) {
        var body = new URLSearchParams(Object.assign({ action: action, csrf: card.getAttribute('data-csrf') }, fields || {}));
        return fetch('/push.php', { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
            return r.json().then(function (data) {
                if (data.next) {
                    window.location = data.next;
                }
                if (!r.ok) {
                    throw Object.assign(new Error(data.error), { ours: true });
                }
                return data;
            });
        });
    };
    var failed = function (button) {
        return function (err) {
            button.disabled = false;
            say(err.ours ? err.message : 'Your browser couldn\'t do it. Try again, or use another browser.');
        };
    };

    // ---- Can this browser do it?
    var apple = /iPhone|iPad/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
    var installed = window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
    if (window.location.origin !== card.getAttribute('data-address')) {
        cannot('Notifications only work at ' + card.getAttribute('data-address') + '. Open the portal there to turn them on.');
        return;
    }
    if (!('serviceWorker' in navigator) || !window.PushManager || !window.Notification) {
        cannot(apple && !installed
            ? 'On an iPhone or iPad, put the portal on your home screen first: in Safari, press Share, then Add to Home Screen. Open it from there, come back to this page and turn notifications on.'
            : 'This browser can\'t show notifications.');
        return;
    }
    var blocked = 'Notifications from the portal are blocked in this browser. Allow them in the browser\'s settings for this site, then reload this page.';

    var subscription = function () {
        return navigator.serviceWorker.getRegistration('/').then(function (reg) {
            return reg ? reg.pushManager.getSubscription() : null;
        });
    };
    // On as far as we know, but turned off or cleared in the browser since
    if (on) {
        subscription().then(function (sub) {
            if (!sub || window.Notification.permission !== 'granted') {
                return ask('off').then(function () { window.location.reload(); });
            }
            show('on');
        }).catch(function () { show('on'); });
    } else if (window.Notification.permission === 'denied') {
        cannot(blocked);
    } else {
        show('off');
    }

    // ---- Turn on
    var start = part('start');
    start.addEventListener('click', function () {
        say('');
        start.disabled = true;
        // Asked first, straight from the press: Safari doesn't allow it any later
        window.Notification.requestPermission().then(function (answer) {
            if (answer !== 'granted') {
                start.disabled = false;
                if (answer === 'denied') {
                    cannot(blocked);
                } else {
                    say('Your browser asked whether to allow notifications. Press Allow there.');
                }
                return null;
            }
            var key;
            return ask('key').then(function (data) {
                key = data.key;
                return navigator.serviceWorker.register('/sw.js', { scope: '/' });
            }).then(function () {
                return navigator.serviceWorker.ready;
            }).then(function (reg) {
                return reg.pushManager.getSubscription().then(function (old) {
                    return old ? old.unsubscribe() : null; // may be made for another key
                }).then(function () {
                    var bytes = window.atob(key.replace(/-/g, '+').replace(/_/g, '/'));
                    return reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: Uint8Array.from(bytes, function (c) { return c.charCodeAt(0); })
                    });
                });
            }).then(function (sub) {
                var keys = sub.toJSON().keys;
                return ask('on', { endpoint: sub.endpoint, key: keys.p256dh, secret: keys.auth });
            }).then(function () {
                window.location.reload();
            });
        }).catch(failed(start));
    });

    // ---- Turn off, and the test
    var stop = part('stop');
    stop.addEventListener('click', function () {
        say('');
        stop.disabled = true;
        ask('off').then(subscription).then(function (sub) {
            return sub ? sub.unsubscribe() : null;
        }).then(function () { window.location.reload(); }).catch(failed(stop));
    });
    var test = part('test');
    test.addEventListener('click', function () {
        say('');
        test.disabled = true;
        ask('test').then(function () {
            test.disabled = false;
            say('Sent. It should show up in a few seconds. Nothing? Check that notifications for this browser aren\'t muted on the device.', true);
        }).catch(failed(test));
    });
})();
