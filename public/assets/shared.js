/* Secure links (public/shared.php): the link's code is after the # of the address, which browsers don't send along. */
(function () {
    'use strict';
    var box = document.getElementById('shared');
    var closing = null;
    var code = function () {
        var m = window.location.hash.match(/[a-f0-9]{40}/);
        return m ? m[0] : '';
    };

    var show = function (html) {
        box.querySelector('.share-card').outerHTML = html;
        window.scrollTo(0, 0);
        started();
    };
    var post = function (data) {
        return fetch('/shared.php', { method: 'POST', body: data, headers: { 'X-Part': '1' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error(String(r.status));
                }
                return r.text();
            }).then(show);
    };
    var look = function (token) {
        var data = new FormData();
        data.append('token', token);
        return post(data);
    };

    // The document closes by itself after a while, for screens that are left on
    var started = function () {
        clearTimeout(closing);
        var card = box.querySelector('.share-card');
        var field = card.querySelector('input[type=password]');
        var token = card.querySelector('input[name=token]');
        if (field) {
            field.focus();
        }
        if (card.hasAttribute('data-close-in')) {
            closing = setTimeout(function () { look(token.value); }, Number(card.getAttribute('data-close-in')) * 1000 + 1500);
        }
    };

    box.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented) {
            return;
        }
        e.preventDefault();
        var button = form.querySelector('button[type=submit]');
        button.disabled = true;
        post(new FormData(form)).catch(function () {
            button.disabled = false;
            window.location.hash ? window.location.reload() : form.submit();
        });
    });
    window.addEventListener('hashchange', function () { window.location.reload(); });

    if (code() !== '' && box.querySelector('[data-screen="start"]')) {
        look(code()).catch(function () {
            var field = document.getElementById('shareCode');
            if (field) {
                field.value = code(); // no connection for a moment: "Continue" tries again
            }
        });
    } else {
        started();
    }
})();
