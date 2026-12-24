/* Passkeys: the sign-in button and email box suggestions, and adding one. Talks to /passkey.php. */
(function () {
    'use strict';

    var able = !!(window.PublicKeyCredential && navigator.credentials && window.fetch && window.isSecureContext);

    var toBytes = function (text) {
        var bin = window.atob(text.replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(bin, function (c) { return c.charCodeAt(0); });
    };
    var toText = function (buffer) {
        var bin = '';
        new Uint8Array(buffer).forEach(function (b) { bin += String.fromCharCode(b); });
        return window.btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    };
    var bytesInList = function (list) {
        return (list || []).map(function (c) { return Object.assign({}, c, { id: toBytes(c.id) }); });
    };

    var ask = function (action, csrf, fields) {
        var body = new URLSearchParams(Object.assign({ action: action, csrf: csrf }, fields || {}));
        return fetch('/passkey.php', { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
            return r.json().then(function (data) {
                if (!r.ok) {
                    var err = new Error(data.error || 'Something went wrong. Try again.');
                    err.data = data;
                    throw err;
                }
                return data;
            });
        });
    };

    var say = function (box, text) {
        box.textContent = text;
        box.classList.toggle('d-none', !text);
    };

    // ---- Signing in
    document.querySelectorAll('[data-passkey-sign-in]').forEach(function (box) {
        // A passkey only works at the address it was made for, so there's no button anywhere else
        if (!able || window.location.origin !== box.getAttribute('data-address')) {
            return;
        }
        box.hidden = false;
        document.querySelectorAll('[data-without-passkey]').forEach(function (el) { el.hidden = true; });

        var step = box.getAttribute('data-passkey-sign-in');
        var csrf = box.getAttribute('data-csrf');
        var button = box.querySelector('button');
        var message = box.querySelector('[data-passkey-message]');
        var waiting = null; // the suggestions request, which has to stop before the button's can start

        var signIn = function (suggest) {
            var stop = new AbortController();
            if (suggest) {
                waiting = stop;
            }
            return ask(step + '_options', csrf).then(function (o) {
                if (stop.signal.aborted) {
                    throw new DOMException('', 'AbortError');
                }
                o.challenge = toBytes(o.challenge);
                o.allowCredentials = bytesInList(o.allowCredentials);
                var request = { publicKey: o, signal: stop.signal };
                if (suggest) {
                    request.mediation = 'conditional';
                }
                return navigator.credentials.get(request);
            }).then(function (c) {
                var trust = document.getElementById('trust');
                button.disabled = true;
                return ask(step, csrf, {
                    id: toText(c.rawId),
                    client_data: toText(c.response.clientDataJSON),
                    authenticator_data: toText(c.response.authenticatorData),
                    signature: toText(c.response.signature),
                    user_handle: c.response.userHandle ? toText(c.response.userHandle) : '',
                    next: box.getAttribute('data-next'),
                    trust: trust && trust.checked ? '1' : ''
                });
            }).then(function (done) {
                window.location = done.next;
            });
        };
        var failed = function (err) {
            button.disabled = false;
            if (err.name === 'AbortError') {
                return;
            }
            if (err.data && err.data.next) {
                window.location = err.data.next;
                return;
            }
            say(message, err.data ? err.message
                : (err.name === 'NotAllowedError' ? 'No passkey was used. Try again' + (step === 'sign_in' ? ', or sign in with your password.' : '.')
                    : 'Your browser couldn\'t use a passkey. Try again' + (step === 'sign_in' ? ', or sign in with your password.' : '.')));
        };

        // Passkeys among the email box's suggestions. A challenge lasts 10 minutes, so it's asked again before that.
        var suggestedAt = 0;
        var refused = 0;
        var suggest = function () {
            suggestedAt = Date.now();
            signIn(true).catch(function (err) {
                if (err.data && !err.data.stale) {
                    failed(err); // they picked one and it was refused
                    waiting = null;
                    if (++refused < 3) {
                        suggest();
                    }
                }
            });
        };
        var refresh = function () {
            if (!document.hidden && waiting && Date.now() - suggestedAt > 8 * 60000) {
                waiting.abort();
                suggest();
            }
        };
        if (step === 'sign_in' && PublicKeyCredential.isConditionalMediationAvailable) {
            PublicKeyCredential.isConditionalMediationAvailable().then(function (yes) {
                if (yes) {
                    suggest();
                    window.setInterval(refresh, 30000);
                    document.addEventListener('visibilitychange', refresh);
                }
            });
        }

        button.addEventListener('click', function () {
            say(message, '');
            var hadSuggestions = !!waiting;
            if (waiting) {
                waiting.abort();
                waiting = null;
            }
            signIn(false).catch(function (err) {
                failed(err);
                if (hadSuggestions) {
                    suggest();
                }
            });
        });
    });

    // ---- Adding one
    document.querySelectorAll('form[data-passkey-add]').forEach(function (form) {
        var address = form.getAttribute('data-address');
        var message = form.querySelector('[data-passkey-message]');
        var button = form.querySelector('button[type=submit]');
        var csrf = form.getAttribute('data-csrf');

        if (!able || window.location.origin !== address) {
            say(message, able ? 'Passkeys only work at ' + address + '. Open the portal there to add one.' : 'This browser can\'t use passkeys.');
            button.disabled = true;
            return;
        }
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            say(message, '');
            button.disabled = true;
            var field = function (n) { return form.elements[n] ? form.elements[n].value : ''; };

            ask('create_options', csrf, { current: field('current') }).then(function (o) {
                o.challenge = toBytes(o.challenge);
                o.user.id = toBytes(o.user.id);
                o.excludeCredentials = bytesInList(o.excludeCredentials);
                return navigator.credentials.create({ publicKey: o });
            }).then(function (c) {
                return ask('create', csrf, {
                    client_data: toText(c.response.clientDataJSON),
                    attestation: toText(c.response.attestationObject),
                    transports: c.response.getTransports ? c.response.getTransports().join(',') : '',
                    name: field('name'),
                    next: form.getAttribute('data-next')
                });
            }).then(function (done) {
                var same = window.location.pathname === done.next.split('#')[0];
                window.location = done.next;
                if (same) {
                    window.location.reload(); // only the #part changed, which alone wouldn't load the page again
                }
            }).catch(function (err) {
                button.disabled = false;
                if (err.data && err.data.password) {
                    var wrap = form.querySelector('[data-passkey-password]');
                    wrap.classList.remove('d-none');
                    form.elements.current.required = true;
                    form.elements.current.focus();
                }
                say(message, err.data ? err.message : ({
                    InvalidStateError: 'There\'s already a passkey for your account there.',
                    NotAllowedError: 'No passkey was made. It was cancelled, or it took too long.',
                    NotSupportedError: 'This device can\'t make a passkey for the portal. Try your phone, or a password manager.',
                    ConstraintError: 'This device can\'t make a passkey for the portal. Set up a fingerprint, face or PIN on it first, or use your phone.'
                }[err.name] || 'Your browser couldn\'t make a passkey. Try again.'));
            });
        });
    });
})();
