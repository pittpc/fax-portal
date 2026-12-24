/* Fax Portal - small page helpers, no framework */
// Bootstrap is a module, and only loaded here. Its folder has the version in its name, so browsers never mix two.
import { Dialog, Menu, Tooltip } from './vendor/bootstrap-6.0.0-alpha.2/bootstrap.bundle.min.js';

(function () {
    // Hover text (failed fax reasons)
    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
        new Tooltip(el);
    });

    // Row action menus sit inside .table-responsive, which scrolls and so cuts off anything
    // past its edge. Placing them against the window instead keeps the whole menu visible
    // when it opens on one of the last rows.
    document.querySelectorAll('.table-responsive [data-bs-toggle="menu"]').forEach(function (toggle) {
        Menu.getOrCreateInstance(toggle, { strategy: 'fixed' });
    });

    // Forms that ask first
    document.addEventListener('submit', function (e) {
        var msg = e.target.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
        }
    }, true);

    // Whole table rows open the fax
    document.addEventListener('click', function (e) {
        var row = e.target.closest('tr[data-href]');
        if (!row || e.target.closest('a, button, form, input, select, label')) {
            return;
        }
        window.location = row.getAttribute('data-href');
    });

    // Password fields: show/hide, and generate a random one (shown so it can be copied)
    var setPasswordShown = function (field, on) {
        field.type = on ? 'text' : 'password';
        document.querySelectorAll('[data-show-password="#' + field.id + '"]').forEach(function (b) {
            b.querySelector('i').className = 'bi bi-eye' + (on ? '-slash' : '');
            b.title = on ? 'Hide' : 'Show';
            b.setAttribute('aria-label', on ? 'Hide password' : 'Show password');
        });
    };
    // Settings: a saved password isn't sent to the page, so the eye only appears once a new one is typed
    document.querySelectorAll('[data-show-password][data-when-typed]').forEach(function (b) {
        var field = document.querySelector(b.getAttribute('data-show-password'));
        field.addEventListener('input', function () {
            b.classList.toggle('d-none', field.value === '');
            if (field.value === '') {
                setPasswordShown(field, false);
            }
        });
    });
    // Back to dots before a form goes, so browsers don't offer the password as ordinary text next time
    document.addEventListener('submit', function (e) {
        if (!e.defaultPrevented) {
            e.target.querySelectorAll('[data-show-password]').forEach(function (b) {
                setPasswordShown(document.querySelector(b.getAttribute('data-show-password')), false);
            });
        }
    });
    document.addEventListener('click', function (e) {
        var show = e.target.closest('[data-show-password]');
        if (show) {
            var f = document.querySelector(show.getAttribute('data-show-password'));
            setPasswordShown(f, f.type === 'password');
            return;
        }
        var gen = e.target.closest('[data-generate-password]');
        if (gen) {
            // data-digits: one that's easy to read out over the phone, like 4827-1936
            var digits = gen.hasAttribute('data-digits');
            var chars = digits ? '0123456789' : 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
            var bytes = new Uint32Array(digits ? 8 : 14);
            window.crypto.getRandomValues(bytes);
            var pw = '';
            for (var i = 0; i < bytes.length; i++) {
                pw += (digits && i === 4 ? '-' : '') + chars[bytes[i] % chars.length];
            }
            var field = document.querySelector(gen.getAttribute('data-generate-password'));
            field.value = pw;
            setPasswordShown(field, true);
            field.focus();
            field.select();
        }
    });

    // 6-digit codes: six boxes over one real text box, sent as soon as the last digit is in
    document.querySelectorAll('[data-code-boxes]').forEach(function (wrap) {
        var input = wrap.querySelector('input');
        var cells = wrap.querySelectorAll('.code-cells span');
        var sent = false;

        var draw = function () {
            var focused = document.activeElement === input;
            cells.forEach(function (cell, i) {
                cell.textContent = input.value[i] || '';
                cell.classList.toggle('filled', i < input.value.length);
                cell.classList.toggle('active', focused && i === Math.min(input.value.length, 5));
            });
        };
        var toEnd = function () {
            var n = input.value.length;
            if (input.selectionStart !== n || input.selectionEnd !== n) {
                input.setSelectionRange(n, n);
            }
        };
        input.addEventListener('input', function () {
            input.value = input.value.replace(/\D/g, '').slice(0, 6);
            wrap.classList.remove('wrong');
            draw();
            if (input.value.length === 6 && !sent) {
                sent = true;
                var button = input.form.querySelector('button[type=submit]');
                setTimeout(function () { input.form.requestSubmit(button); }, 120); // long enough to see the last digit land
            }
        });
        input.form.addEventListener('submit', function (e) {
            if (e.defaultPrevented) {
                return;
            }
            var button = input.form.querySelector('button[type=submit]');
            setTimeout(function () {
                button.disabled = true;
                button.innerHTML = '<span class="spinner-border spinner-sm"></span>Checking...';
            }, 0);
        });
        // One digit after another: the caret stays at the end wherever someone clicks
        input.addEventListener('focus', function () { setTimeout(function () { toEnd(); draw(); }, 0); });
        input.addEventListener('blur', draw);
        input.addEventListener('click', toEnd);
        input.addEventListener('keyup', toEnd);
        window.addEventListener('pageshow', function (e) {
            if (e.persisted) { // "Back" to this page: ready for another try
                window.location.reload();
            }
        });
        if (input.autofocus && document.activeElement === document.body) {
            input.focus(); // the browser may not have got to it yet, and the first box would blink
        }
        draw();
    });

    // Two-step setup: the QR code is drawn here, so the secret isn't sent to anyone else to draw it
    var qr = document.getElementById('qr');
    if (qr && window.qrcode) {
        var code = window.qrcode(0, 'M');
        code.addData(qr.getAttribute('data-qr'));
        code.make();
        qr.innerHTML = code.createSvgTag({ cellSize: 4, margin: 8, scalable: true });
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-print]')) {
            window.print();
        }
    });

    // Copy buttons: data-copy="#id" copies that element's text
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-copy]');
        if (!btn) {
            return;
        }
        var target = document.querySelector(btn.getAttribute('data-copy'));
        var text = target ? target.textContent : '';
        var done = function () {
            var was = btn.innerHTML;
            btn.textContent = 'Copied';
            setTimeout(function () { btn.innerHTML = was; }, 1500);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done);
        } else {
            var range = document.createRange();
            range.selectNodeContents(target);
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
            document.execCommand('copy');
            sel.removeAllRanges();
            done();
        }
    });

    // Fax list date filter: a preset applies right away, "Pick dates" shows the from/to boxes
    var dateRange = document.getElementById('dateRange');
    if (dateRange) {
        var customDates = document.getElementById('customDates');
        dateRange.addEventListener('change', function () {
            var custom = dateRange.value === 'custom';
            customDates.classList.toggle('d-none', !custom);
            if (custom) {
                document.getElementById('dateFrom').focus();
                return;
            }
            customDates.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            dateRange.form.submit();
        });
    }

    // Switches that show or hide a section
    document.querySelectorAll('[data-toggle-target]').forEach(function (box) {
        var target = document.querySelector(box.getAttribute('data-toggle-target'));
        box.addEventListener('change', function () {
            target.classList.toggle('d-none', !box.checked);
        });
    });

    // Edit windows: the button that opens the modal carries the values in data-fill
    document.addEventListener('show.bs.dialog', function (e) {
        var modal = e.target;
        var btn = e.relatedTarget;
        if (!btn || !btn.hasAttribute('data-fill')) {
            return;
        }
        var data = JSON.parse(btn.getAttribute('data-fill') || '{}');
        var form = modal.querySelector('form');
        form.reset();
        form.querySelectorAll('input[data-password]').forEach(function (p) {
            setPasswordShown(p, false);
        });
        form.querySelectorAll('input[type=hidden]').forEach(function (h) {
            if (h.name !== 'csrf' && h.name !== 'action' && !h.hasAttribute('data-keep')) {
                h.value = '';
            }
        });
        Object.keys(data).forEach(function (key) {
            var field = form.querySelector('[name="' + key + '"]:not([type=hidden])') || form.querySelector('[name="' + key + '"]');
            if (!field) {
                return;
            }
            if (field.type === 'checkbox') {
                field.checked = !!data[key];
            } else {
                field.value = data[key] === null ? '' : data[key];
            }
        });
        var title = modal.querySelector('.dialog-title');
        if (title && btn.getAttribute('data-title')) {
            title.textContent = btn.getAttribute('data-title');
        }
        var isNew = btn.getAttribute('data-mode') === 'new';
        modal.querySelectorAll('.new-only').forEach(function (el) {
            el.classList.toggle('d-none', !isNew);
        });
        modal.dispatchEvent(new CustomEvent('filled', { detail: data }));
    });

    // Fax lists: tick several, then act on them together
    var bulkForm = document.getElementById('bulkForm');
    if (bulkForm) {
        var pickAll = document.getElementById('pickAll');
        var picks = Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"]'));
        var ticked = function () {
            return picks.filter(function (p) { return p.checked; });
        };
        var showPicked = function () {
            var on = ticked();
            var bare = on.filter(function (p) { return !p.hasAttribute('data-file'); }).length;
            bulkForm.classList.toggle('d-none', !on.length);
            document.getElementById('bulkCount').textContent = on.length + ' selected';
            document.getElementById('bulkNote').textContent = bare ? (bare === on.length ? 'No documents to print or download' : bare + ' without a document') : '';
            bulkForm.querySelectorAll('[data-needs-file]').forEach(function (b) {
                b.disabled = bare === on.length;
            });
            pickAll.checked = on.length === picks.length;
            pickAll.indeterminate = on.length > 0 && on.length < picks.length;
            picks.forEach(function (p) {
                p.closest('tr').classList.toggle('table-active', p.checked);
            });
        };
        pickAll.addEventListener('change', function () {
            picks.forEach(function (p) { p.checked = pickAll.checked; });
            showPicked();
        });
        // Shift-click ticks everything in between
        var lastPick = null;
        picks.forEach(function (p, i) {
            p.addEventListener('click', function (e) {
                if (e.shiftKey && lastPick !== null) {
                    for (var j = Math.min(i, lastPick); j <= Math.max(i, lastPick); j++) {
                        picks[j].checked = p.checked;
                    }
                }
                lastPick = i;
                showPicked();
            });
        });
        bulkForm.addEventListener('submit', function (e) {
            var n = ticked().length;
            if (e.submitter && e.submitter.id === 'bulkDelete'
                && !window.confirm('Delete ' + n + (n === 1 ? ' fax' : ' faxes') + ' from the portal? This can\'t be undone.')) {
                e.preventDefault();
            }
        });
        showPicked(); // the browser may bring ticks back after "Back"
        window.addEventListener('pageshow', showPicked);
    }

    // Send a fax: contacts for the number being sent from
    var toBox = document.getElementById('to');
    if (toBox && window.CONTACTS) {
        var toName = document.getElementById('to_name');
        var fromBox = document.getElementById('number_id');
        var picker = document.getElementById('pickContact');
        var contactSearch = document.getElementById('contactSearch');
        var contactList = document.getElementById('contactList');
        var contactNone = document.getElementById('contactNone');
        var saveWrap = document.getElementById('saveContactWrap');
        var saveBox = document.getElementById('save_contact');
        var recentOptions = document.getElementById('recentList');
        var recentHtml = recentOptions.innerHTML;
        var filledName = '';
        var more = document.getElementById('moreRecipients');
        var addButton = document.getElementById('addRecipient');

        // More recipients: a row each
        var showMore = function () {
            var n = more.children.length;
            document.getElementById('moreNote').classList.toggle('d-none', !n);
            addButton.classList.toggle('d-none', n >= Number(more.getAttribute('data-max')) - 1);
            onNumber();
        };
        var addRow = function (number, name) {
            var row = document.getElementById('recipientRow').content.firstElementChild.cloneNode(true);
            more.appendChild(row);
            row.querySelector('[name="to_more[]"]').value = number || '';
            row.querySelector('[name="name_more[]"]').value = name || '';
            showMore();
            return row;
        };
        addButton.addEventListener('click', function () { addRow().querySelector('input').focus(); });
        more.addEventListener('click', function (e) {
            var x = e.target.closest('[data-remove-recipient]');
            if (x) {
                x.closest('.more-recipient').remove();
                showMore();
            }
        });
        more.addEventListener('input', function (e) {
            if (e.target.name !== 'to_more[]') {
                return;
            }
            var c = contactFor(digitsOf(e.target.value));
            var name = e.target.closest('.more-recipient').querySelector('[name="name_more[]"]');
            if (c && (name.value === '' || name.value === name.getAttribute('data-filled'))) {
                name.value = c.name;
                name.setAttribute('data-filled', c.name);
            }
        });
        // Every number on the form so far, to mark who's picked already
        var picked = function () {
            return [toBox].concat(Array.prototype.slice.call(more.querySelectorAll('[name="to_more[]"]'))).map(function (i) { return digitsOf(i.value); });
        };

        var digitsOf = function (s) {
            var d = s.replace(/\D/g, '');
            return d.length === 11 && d[0] === '1' ? d.substring(1) : d;
        };
        var mine = function () {
            var c = Number(fromBox.options[fromBox.selectedIndex].getAttribute('data-client'));
            return window.CONTACTS.filter(function (x) { return x.c === c; });
        };
        var contactFor = function (digits) {
            return mine().filter(function (x) { return x.fax === digits; })[0];
        };
        // Suggestions while typing: contacts first, then recent numbers that aren't contacts
        var fillSuggestions = function () {
            recentOptions.innerHTML = recentHtml;
            var known = {};
            var first = recentOptions.firstChild;
            mine().forEach(function (x) {
                known[x.show] = true;
                var o = document.createElement('option');
                o.value = x.show;
                o.textContent = x.name;
                recentOptions.insertBefore(o, first);
            });
            Array.prototype.slice.call(recentOptions.querySelectorAll('option')).forEach(function (o, i) {
                if (i >= mine().length && known[o.value]) {
                    o.remove();
                }
            });
        };
        var onNumber = function () {
            var d = digitsOf(toBox.value);
            var c = contactFor(d);
            // Fill in the contact's name, unless someone typed their own
            if (c && (toName.value === '' || toName.value === filledName)) {
                toName.value = filledName = c.name;
            } else if (!c && filledName !== '' && toName.value === filledName) {
                toName.value = filledName = '';
            }
            var offer = !c && d.length === 10 && !more.children.length;
            saveWrap.classList.toggle('d-none', !offer);
            if (!offer) {
                saveBox.checked = false;
            }
            toName.required = saveBox.checked;
        };
        var drawContacts = function () {
            var all = mine();
            var want = contactSearch.value.trim().toLowerCase();
            var wantDigits = want.replace(/\D/g, '');
            var hits = all.filter(function (x) {
                return want === '' || (x.name + ' ' + x.note).toLowerCase().indexOf(want) !== -1 || (wantDigits.length >= 3 && x.fax.indexOf(wantDigits) !== -1);
            });
            contactList.innerHTML = '';
            var already = picked();
            hits.slice(0, 200).forEach(function (x) {
                // Pick one and be done, or add several with the button on the right
                var item = document.createElement('div');
                item.className = 'list-group-item d-flex align-items-center gap-3 p-0';
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'contact-pick flex-grow-1 px-5 py-3';
                var name = document.createElement('div');
                name.className = 'fw-semibold';
                name.textContent = x.name;
                var sub = document.createElement('div');
                sub.className = 'small fg-secondary';
                sub.textContent = x.show + (x.note ? ' · ' + x.note : '');
                b.appendChild(name);
                b.appendChild(sub);
                b.addEventListener('click', function () {
                    toBox.value = x.show;
                    toName.value = filledName = x.name;
                    onNumber();
                    Dialog.getInstance(picker).hide();
                });
                var add = document.createElement('button');
                add.type = 'button';
                add.className = 'btn btn-sm btn-outline theme-secondary me-5 contact-add';
                var on = already.indexOf(x.fax) !== -1;
                add.textContent = on ? 'Added' : 'Add';
                add.disabled = on;
                add.setAttribute('aria-label', 'Add ' + x.name);
                add.addEventListener('click', function () {
                    if (toBox.value.trim() === '') {
                        toBox.value = x.show;
                        toName.value = filledName = x.name;
                        onNumber();
                    } else {
                        addRow(x.show, x.name);
                    }
                    add.textContent = 'Added';
                    add.disabled = true;
                });
                item.appendChild(b);
                item.appendChild(add);
                contactList.appendChild(item);
            });
            contactNone.classList.toggle('d-none', hits.length > 0);
            contactNone.textContent = all.length ? 'No contacts match.' : 'No contacts yet. Tick "Save to contacts" when you send to a new number, or add them on the Contacts page.';
        };

        toBox.addEventListener('input', onNumber);
        toBox.addEventListener('change', onNumber);
        saveBox.addEventListener('change', onNumber);
        fromBox.addEventListener('change', function () {
            fillSuggestions();
            onNumber();
        });
        contactSearch.addEventListener('input', drawContacts);
        contactSearch.addEventListener('keydown', function (e) {
            var firstHit = contactList.querySelector('.contact-pick');
            if (e.key === 'Enter' && firstHit) {
                e.preventDefault();
                firstHit.click();
            }
        });
        picker.addEventListener('show.bs.dialog', function () {
            contactSearch.value = '';
            drawContacts();
        });
        picker.addEventListener('shown.bs.dialog', function () { contactSearch.focus(); });
        fillSuggestions();
        showMore();
    }

    // Send later: the button says what will happen
    var later = document.getElementById('later');
    if (later) {
        var sendLabel = document.querySelector('#sendButton span');
        var sayWhen = function () { sendLabel.textContent = later.checked ? 'Schedule fax' : 'Send fax'; };
        later.addEventListener('change', sayWhen);
        sayWhen();
    }

    // Send a fax: list the picked files, and don't let a double click send twice
    var sendForm = document.getElementById('sendForm');
    if (sendForm) {
        var files = document.getElementById('files');
        var list = document.getElementById('fileList');
        files.addEventListener('change', function () {
            list.innerHTML = '';
            Array.prototype.forEach.call(files.files, function (f, i) {
                var li = document.createElement('li');
                li.textContent = (i + 1) + '. ' + f.name + ' (' + Math.max(1, Math.round(f.size / 1024)) + ' KB)';
                list.appendChild(li);
            });
        });
        sendForm.addEventListener('submit', function (e) {
            if (e.submitter && e.submitter.id === 'sendButton') {
                var b = e.submitter;
                setTimeout(function () {
                    b.disabled = true;
                    b.innerHTML = '<span class="spinner-border spinner-sm"></span>Sending...';
                }, 0);
            }
        });
    }

    // Admin users: client users pick a client, and optionally some of its numbers
    var userModal = document.getElementById('userModal');
    if (userModal) {
        var role = document.getElementById('userRole');
        var client = document.getElementById('userClient');
        var limit = document.getElementById('limitNumbers');
        var choices = document.getElementById('numberChoices');
        var selected = [];

        var renderNumbers = function () {
            var nums = (window.NUMBERS_BY_CLIENT || {})[client.value] || [];
            choices.innerHTML = '';
            if (!nums.length) {
                choices.innerHTML = '<div class="small fg-secondary">This client has no numbers yet.</div>';
            }
            nums.forEach(function (n) {
                var id = 'num' + n.id;
                var div = document.createElement('div');
                div.className = 'form-field';
                div.innerHTML = '<input class="check" type="checkbox" name="numbers[]" value="' + n.id + '" id="' + id + '">'
                    + '<label for="' + id + '"></label>';
                div.querySelector('label').textContent = n.text;
                div.querySelector('input').checked = selected.indexOf(n.id) !== -1;
                choices.appendChild(div);
            });
            choices.classList.toggle('d-none', !limit.checked);
        };
        var applyRole = function () {
            var isUser = role.value !== 'admin';
            userModal.querySelectorAll('.plain-user-only').forEach(function (el) {
                el.classList.toggle('d-none', role.value !== 'user');
            });
            userModal.querySelectorAll('.role-help').forEach(function (el) {
                el.classList.toggle('d-none', el.getAttribute('data-role') !== role.value);
            });
            userModal.querySelectorAll('.user-only').forEach(function (el) {
                el.classList.toggle('d-none', !isUser);
            });
            userModal.querySelectorAll('.admin-only').forEach(function (el) {
                el.classList.toggle('d-none', isUser);
            });
            client.required = isUser;
        };

        // A client can rule out faxes in emails, whatever its users choose
        var attach = document.getElementById('alertAttach');
        var attachText = document.getElementById('alertAttachText');
        var attachHelp = attachText ? attachText.textContent : '';
        var applyAttachRule = function () {
            if (!attach) {
                return;
            }
            var picked = client.options[client.selectedIndex];
            var ruledOut = !!picked && picked.hasAttribute('data-no-attachments');
            attach.disabled = ruledOut;
            attachText.textContent = ruledOut ? 'Turned off for this client, so they get a link instead.' : attachHelp;
        };

        // New user: setting a password now replaces the invite
        var setPassword = document.getElementById('setPassword');
        var newPasswordWrap = document.getElementById('newPasswordWrap');
        var newPassword = document.getElementById('newPassword');
        var applyPasswordChoice = function () {
            newPasswordWrap.classList.toggle('d-none', !setPassword.checked);
            newPassword.required = setPassword.checked && !setPassword.closest('.new-only').classList.contains('d-none');
        };
        userModal.querySelectorAll('[name=access]').forEach(function (choice) {
            choice.addEventListener('change', applyPasswordChoice);
        });

        userModal.addEventListener('filled', function (e) {
            selected = (e.detail.numbers || []).map(Number);
            applyRole();
            renderNumbers();
            applyPasswordChoice();
            applyAttachRule();
        });
        role.addEventListener('change', applyRole);
        client.addEventListener('change', function () {
            selected = [];
            renderNumbers();
            applyAttachRule();
        });
        limit.addEventListener('change', renderNumbers);
    }

    // Secure links: the window that makes one
    var linkModal = document.getElementById('linkModal');
    if (linkModal) {
        var linkExpiry = document.getElementById('linkExpiry');
        var linkEmail = document.getElementById('linkEmail');
        var linkPassword = document.getElementById('linkPassword');
        var linkOpen = document.getElementById('linkOpen');
        var applyLinkChoices = function () {
            var open = !!linkOpen && linkOpen.checked;
            document.getElementById('linkUntil').classList.toggle('d-none', linkExpiry.value !== 'pick');
            document.getElementById('linkPasswordWrap').classList.toggle('d-none', open);
            linkPassword.required = !open;
            if (linkOpen) {
                document.getElementById('linkOpenWarning').classList.toggle('d-none', !open);
            }
            document.getElementById('linkSubmit').textContent = linkEmail.value.trim() === '' ? 'Make link' : 'Make link and email it';
        };
        linkModal.addEventListener('change', applyLinkChoices);
        linkEmail.addEventListener('input', applyLinkChoices);
        linkModal.addEventListener('filled', function () {
            linkModal.querySelector('[data-generate-password]').click(); // a new password every time
            applyLinkChoices();
        });
        linkModal.addEventListener('shown.bs.dialog', function () { document.getElementById('linkFor').focus(); });
        linkModal.querySelector('form').addEventListener('submit', function () {
            var button = linkModal.querySelector('button[type=submit]');
            setTimeout(function () { button.disabled = true; }, 0); // a double click would make two
        });
    }
    // Secure links: someone called about one
    var calledModal = document.getElementById('calledModal');
    if (calledModal) {
        calledModal.addEventListener('show.bs.dialog', function (e) {
            document.getElementById('calledSubmit').textContent = e.relatedTarget.getAttribute('data-password-link') === '1' ? 'Show the password' : 'Write it down';
        });
    }

    // A link that means "open this window": /users.php?invite=1
    var openNow = document.querySelector('[data-open-now]');
    if (openNow) {
        window.history.replaceState(null, '', window.location.href.replace(/([?&])invite=1&?/, '$1').replace(/[?&]$/, ''));
        openNow.click();
    }

    // Signed out after doing nothing for a while. A warning comes a minute before; then the sign-in page takes the place of
    // whatever was on the screen. Typing and clicking here counts as doing something, and so do the person's other tabs.
    var idleFor = Number(document.body.getAttribute('data-idle')) * 1000;
    if (idleFor) {
        var didAt = Date.now();
        var outAt = Date.now() + idleFor;
        var asking = false;
        var warning = null;
        ['keydown', 'pointerdown', 'wheel', 'touchmove'].forEach(function (name) {
            document.addEventListener(name, function () { didAt = Date.now(); }, { capture: true, passive: true });
        });
        var askIdle = function (did) {
            var options = { cache: 'no-store', credentials: 'same-origin' };
            if (did) {
                options.method = 'POST';
                options.body = new FormData();
                options.body.append('ago', Math.round((Date.now() - didAt) / 1000));
            }
            asking = true;
            return fetch('/idle.php', options).then(function (r) {
                if (!r.ok) {
                    throw new Error(String(r.status));
                }
                return r.json();
            }).then(function (answer) {
                outAt = Date.now() + answer.left * 1000;
                asking = false;
            }).catch(function () {
                setTimeout(function () { asking = false; }, 10000); // the network's gone for a moment
            });
        };
        var checkIdle = function () {
            var left = outAt - Date.now();
            if (asking) {
                return;
            }
            if (left > 60000) {
                if (warning) {
                    warning.remove();
                    warning = null;
                }
                return;
            }
            if (didAt + idleFor - Date.now() > 61000) {
                askIdle(true);
                return;
            }
            if (left <= 0 && warning !== 'over') {
                askIdle(false).then(function () {
                    if (outAt - Date.now() <= 0) {
                        warning = 'over';
                        window.location.href = '/login.php?next=' + encodeURIComponent(window.location.pathname + window.location.search);
                    }
                });
                return;
            }
            if (!warning) {
                warning = document.createElement('div');
                warning.className = 'idle-warning alert theme-warning shadow d-flex flex-wrap align-items-center gap-5 mb-0';
                warning.setAttribute('role', 'alert');
                warning.innerHTML = '<span><i class="bi bi-hourglass-split me-3"></i>Still there? You\'ll be signed out in <span></span>.</span><button class="btn btn-sm btn-solid theme-inverse" type="button">Stay signed in</button>';
                (document.querySelector('dialog[open]') || document.body).appendChild(warning); // an open window covers the rest of the page
                askIdle(false); // another tab may be in use
            }
            if (warning !== 'over') {
                var seconds = Math.max(1, Math.ceil(left / 1000));
                warning.querySelector('span span').textContent = seconds + (seconds === 1 ? ' second' : ' seconds');
            }
        };
        setInterval(checkIdle, 1000);
        document.addEventListener('visibilitychange', checkIdle);
    }

    // The number of new faxes on the app's icon, where the portal is on a home screen (sw.js keeps it up meanwhile)
    var unread = document.body.getAttribute('data-unread');
    if (unread !== null && 'setAppBadge' in navigator) {
        navigator.setAppBadge(Number(unread)).catch(function () {});
    }

    // Opened from the home screen there's no reload button, and the phone shows the page as it was left. So lists
    // and the dashboard load again when someone comes back to them, unless they're in the middle of something.
    if (document.body.hasAttribute('data-keep-fresh') && (navigator.standalone || window.matchMedia('(display-mode: standalone)').matches)) {
        var leftAt = 0;
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                leftAt = Date.now();
            } else if (leftAt && Date.now() - leftAt > 60000 && !document.querySelector('dialog[open], tbody input[type="checkbox"]:checked')
                && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName)) {
                window.location.reload();
            }
        });
    }
})();
