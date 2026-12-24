"""Home screen app and notifications."""
from lib import *
import lib, push_service as ps, struct
lib.BASE = BASE = 'http://localhost:18080'
srv = ps.start()
pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
SMITH = sql("select client_id from clients where client_name='Smith Dental'")
DANA_ID = sql("select user_id from users where user_email='dana@smithdental.test'")
ADMIN_ID = sql("select user_id from users where user_email='admin@msp.test'")
sql(f"UPDATE users SET user_password_hash='{pw}', user_disabled_at=NULL, user_totp_secret=NULL, user_totp_enabled_at=NULL, user_notify_received=1, user_notify_sent=1, user_notify_problems=1 WHERE user_email LIKE '%@smithdental.test'")
sql("UPDATE clients SET client_require_two_step=0, client_archived_at=NULL; DELETE FROM login_attempts; DELETE FROM push_devices; DELETE FROM settings WHERE setting_key='push_keys'")
LINE = sql(f"select number_digits from fax_numbers where number_client_id={SMITH} order by number_id limit 1")
OTHER = sql(f"select number_digits from fax_numbers where number_client_id={SMITH} order by number_id limit 1,1")
print('lines', LINE, OTHER)
poll(); poll()

def fake(dev):
    """The browser's own push setup needs Google, so the page gets a stand-in for that one call. Everything else is real."""
    return f"""(() => {{
      const sub = {json.dumps(dev.json)}, make = () => ({{ endpoint: sub.endpoint, options: {{}}, toJSON: () => sub, unsubscribe: async () => {{ localStorage.removeItem('sub'); return true; }} }});
      if (!window.PushManager) return;
      PushManager.prototype.subscribe = async function (o) {{ window.askedWith = o; localStorage.setItem('sub', '1'); return make(); }};
      PushManager.prototype.getSubscription = async function () {{ return localStorage.getItem('sub') ? make() : null; }};
    }})()"""
def person(b, who, dev=None, allow=True, script='', **ctx):
    c = b.new_context(viewport={'width': 1360, 'height': 950}, **ctx)
    if allow: c.grant_permissions(['notifications'], origin=BASE)
    if dev: c.add_init_script(fake(dev))
    if script: c.add_init_script(script)
    p = c.new_page(); p.errors = []; p.on('pageerror', lambda e: p.errors.append(str(e))); p.on('dialog', lambda d: d.accept())
    if who: signin(p, who)
    return p
def signin(p, who):
    p.goto(BASE + '/login.php'); p.fill('#email', who[0]); p.fill('#password', who[1]); p.click('button[type=submit]:has-text("Sign in")'); p.wait_for_load_state()
def card(p): p.goto(BASE + '/account.php'); p.wait_for_selector('#notifications [data-push-on]:not(.d-none), #notifications [data-push-off]:not(.d-none), #notifications [data-push-cannot]:not(.d-none)'); return p.inner_text('#notifications')
def turn_on(p):
    card(p); p.click('[data-push-start]'); p.wait_for_selector('[data-push-on]:not(.d-none)')
def devices(user=None): return int(sql('select count(*) from push_devices' + (f' where push_user_id={user}' if user else '')))
def call(p, action, **f):
    f = {'action': action, 'csrf': p.get_attribute('#notifications', 'data-csrf') or '', **f}
    return p.evaluate("async f => { const r = await fetch('/push.php', {method:'POST', body:new URLSearchParams(f)}); return [r.status, await r.json()]; }", f)

# ================ Not at an address browsers allow it on
sql("""REPLACE INTO settings VALUES ('cfg.base_url', '"http://10.0.0.5"')""")
s = requests.Session(); s.trust_env = False
r = s.get(BASE + '/login.php'); csrf = re.search('name="csrf" value="(.*?)"', r.text)[1]
s.post(BASE + '/login.php', data={'csrf': csrf, 'email': DANA[0], 'password': DANA[1]})
t = s.get(BASE + '/account.php').text
check('without https:// the card isn\'t offered', 'id="notifications"' not in t and 'push.js' not in t and 'My account' in t)
check('and turning it on by hand is refused', s.post(BASE + '/push.php', data={'action': 'key'}).status_code == 403)
sql("""REPLACE INTO settings VALUES ('cfg.base_url', '"http://localhost:18080"')""")

# ================ The app on a home screen
r = s.get(BASE + '/manifest.php'); m = r.json()
check('manifest: name, whole portal, its own window', m['name'] == 'Fax Portal' and m['start_url'] == '/' and m['scope'] == '/' and m['display'] == 'standalone' and r.headers['Content-Type'] == 'application/manifest+json', m)
def size(b): return '%dx%d' % struct.unpack('>II', b[16:24])
ok = all(size(s.get(BASE + i['src']).content) == i['sizes'] for i in m['icons'])
check('its icons exist in the sizes it says, one made for round frames', ok and [i['purpose'] for i in m['icons']] == ['any', 'any', 'maskable'])
page = requests.get(BASE + '/login.php', proxies=NP).text
check('every page points to it, signed out too', '<link rel="manifest" href="/manifest.php">' in page and 'apple-touch-icon' in page and 'apple-mobile-web-app-title" content="Fax Portal"' in page)
check('apple\'s icon has no see-through corners', size(s.get(BASE + '/assets/icons/apple-touch-icon.png').content) == '180x180')
sw = s.get(BASE + '/sw.js').text
check('the background script keeps nothing and handles no pages', 'caches' not in sw and "'fetch'" not in sw)

with sync_playwright() as pw_:
    b = chrome(pw_)
    dev = ps.Device('dana-phone')
    d = person(b, DANA, dev)
    # ================ Turning it on
    t = card(d)
    check('my account: explains it, with a button', 'comes in or one you sent didn\'t go through' in t and d.is_visible('[data-push-start]') and not d.is_visible('[data-push-test]'), t)
    d.locator('#notifications').screenshot(path='shots/n0_off.png')
    turn_on(d)
    check('one press and it\'s on', 'Notifications are on for this device' in d.inner_text('main') and d.is_visible('[data-push-stop]') and not d.is_visible('[data-push-start]') and devices(DANA_ID) == 1)
    row = sql('select push_name, push_endpoint from push_devices')
    check('named after the browser', 'Chrome on Linux' in row and dev.endpoint in row, row)
    keys = sql("select setting_value from settings where setting_key='push_keys'")
    check('the portal\'s private key is stored encrypted', ' enc:' in keys and 'PRIVATE' not in keys)
    ck = [c for c in d.context.cookies() if c['name'] == 'fax_notify']
    check('the device\'s cookie can\'t be read by scripts', len(ck) == 1 and ck[0]['httpOnly'] and ck[0]['sameSite'] == 'Lax')
    check('it\'s in the audit log', sql("select log_details from audit_log where log_action='notifications_on'") == 'Chrome on Linux')
    d.locator('#notifications').screenshot(path='shots/n1_on.png')
    d.click('[data-push-test]'); d.wait_for_selector('[data-push-message]:not(.d-none)')
    check('a test can be sent', 'Sent.' in d.inner_text('[data-push-message]'), d.inner_text('[data-push-message]'))
    m = dev.messages()
    check('it arrives, and only the browser can open it', len(m) == 1 and m[0]['title'] == 'It works' and b'It works' not in ps.got[0]['body'], m)
    head, claims, k = ps.token(ps.got[0])
    h = ps.got[0]['headers']
    check('signed the way push services want it', head['alg'] == 'ES256' and claims['aud'] == 'https://localhost:18096' and 0 < claims['exp'] - time.time() <= 86400 and claims['sub'] == 'mailto:support@msp.test', claims)
    check('with the key the page was given', k == keys.split(' ')[0])
    check('with the right headers', h['content-encoding'] == 'aes128gcm' and int(h['ttl']) == 86400 and h['urgency'] == 'high', h)

    # ================ A fax comes in
    sql(f"SET NAMES utf8mb4; INSERT INTO contacts (contact_client_id, contact_name, contact_fax, contact_created_at, contact_updated_at) VALUES ({SMITH}, 'Dr. Núñez & Sons', '4125554501', NOW(), NOW())")
    sql(f"UPDATE users SET user_notify_received=0 WHERE user_id={DANA_ID}")
    new = lambda: dev.messages()[-1]
    ps.got.clear(); fax = inbound('4125554501', LINE, pages=1); out = poll()
    m = dev.messages()
    check('a new fax shows up, email on or not', len(m) == 1 and m[0]['title'].startswith('New fax, ') and '(412) 555-4501 (Dr. Núñez & Sons)' in m[0]['body'], m)
    check('it opens the fax', m and m[0]['url'] == '/fax.php?id=' + fid(fax))
    unread = int(sql(f"select count(*) from faxes where fax_client_id={SMITH} and fax_direction='in' and fax_status='received' and fax_read_at is null and fax_deleted_at is null and fax_junk=0"))
    check('with the number of new faxes for the icon', m and m[0]['unread'] == unread, (m, unread))
    check('no carrier in it, nor in the poller\'s count', 'skyetel' not in json.dumps(m).lower() and '1 notifications' in out, out)
    ps.got.clear(); poll(); check('once', not ps.got)
    sql(f"INSERT INTO blocked_senders (block_client_id, block_digits, block_created_at) VALUES ({SMITH}, '4125554502', NOW())")
    ps.got.clear(); inbound('4125554502', LINE); poll()
    check('junk stays quiet', not ps.got)
    sql("DELETE FROM blocked_senders WHERE block_digits='4125554502'")
    # Someone who only sees another number
    lim = sql(f"select number_id from fax_numbers where number_digits='{OTHER}'")
    sql(f"INSERT INTO user_numbers (user_id, number_id) VALUES ({DANA_ID}, {lim})")
    ps.got.clear(); inbound('4125554503', LINE); poll(); one_ = len(ps.got); inbound('4125554503', OTHER); poll()
    check('only for numbers they can see', one_ == 0 and len(ps.got) == 1, (one_, len(ps.got)))
    sql(f"DELETE FROM user_numbers WHERE user_id={DANA_ID}")
    sql(f"UPDATE users SET user_disabled_at=NOW() WHERE user_id={DANA_ID}"); ps.got.clear(); inbound('4125554504', LINE); poll()
    check('not when their account is off', not ps.got); sql(f"UPDATE users SET user_disabled_at=NULL, user_notify_received=1 WHERE user_id={DANA_ID}")

    # ================ Faxes they sent
    signin(d, DANA) if 'login' in d.goto(BASE + '/').url else None
    def send(to):
        d.goto(BASE + '/send.php'); d.fill('#to', to)
        d.set_input_files('input[type=file]', PDF); d.click('button:has-text("Send fax"), button[type=submit]:has-text("Send")'); d.wait_for_load_state()
        return sql('select max(fax_id) from faxes')
    sql(f"UPDATE users SET user_notify_sent=0 WHERE user_id={DANA_ID}")
    ps.got.clear(); f = send('4125554510'); poll(); advance(f); poll(); poll()
    check('delivered is quiet', not ps.got and sql(f'select fax_status from faxes where fax_id={f}') == 'delivered')
    f = send('4125554511'); poll(); advance(f, 'failed'); poll(); poll()
    m = dev.messages()
    check('one that didn\'t go through shows up', len(m) == 1 and m[0]['title'] == "Your fax didn't go through" and '(412) 555-4511' in m[0]['body'] and m[0]['url'] == f'/fax.php?id={f}', (m, sql(f'select fax_status from faxes where fax_id={f}')))
    sql(f"UPDATE users SET user_notify_sent=1 WHERE user_id={DANA_ID}")
    ps.got.clear()
    for n, st in (('4125554512', 'failed'), ('4125554513', 'delivered'), ('4125554514', 'failed')):
        sql(f"INSERT INTO faxes (fax_client_id, fax_number_id, fax_direction, fax_status, fax_from, fax_to, fax_pages, fax_time, fax_batch, fax_sent_by_user_id, fax_provider, fax_created_at, fax_updated_at) SELECT {SMITH}, number_id, 'out', '{st}', number_digits, '{n}', 1, NOW(), 'pushbatch001', {DANA_ID}, 'skyetel', NOW(), NOW() FROM fax_numbers WHERE number_digits='{LINE}'")
    poll(); m = dev.messages()
    check('several at once: one for all of them', len(m) == 1 and m[0]['title'] == "2 of 3 faxes didn't go through" and 'batch=pushbatch001' in m[0]['url'], m)

    # ================ A client that keeps names and numbers out of them
    sql(f"UPDATE clients SET client_private_alerts=1 WHERE client_id={SMITH}")
    ps.got.clear(); inbound('4125554501', LINE, pages=1); poll()
    f = send('4125554515'); poll(); advance(f, 'failed'); poll(); poll()
    m = dev.messages()
    check('private: a new fax, and one that failed, without saying whose', [x['title'] for x in m] == ['New fax, 1 page', "Your fax didn't go through"] and not re.search(r'555|Núñez', ' '.join(x['title'] + x['body'] for x in m)) and all(x['body'] for x in m), m)
    sql(f"UPDATE clients SET client_private_alerts=0 WHERE client_id={SMITH}")

    # ================ Global admins
    adev = ps.Device('johnny-pc'); a = person(b, ADMIN, adev)
    check('admins get other words', 'fax machine stops printing' in card(a)); turn_on(a)
    php(f"pushAdmins('Fax machine not printing', 'Smith Dental', '/inbox.php', 'x');")
    m = adev.messages()
    check('admins hear about problems, without a number on the icon', len(m) == 1 and m[0]['title'] == 'Fax machine not printing' and m[0]['unread'] == 0, m)
    ps.got.clear(); inbound('4125554505', LINE); poll()
    check('but not about each client\'s faxes', not adev.messages() and len(dev.messages()) == 1)
    sql(f"UPDATE fax_numbers SET number_has_machine=1, number_machine_alerted_at=NULL WHERE number_digits='{LINE}'")
    ps.got.clear(); off('4125554506', LINE); poll(); poll()
    m = [x for x in adev.messages() if 'printing' in x['title']]
    check('a fax machine that stops printing reaches them, naming the client', len(m) == 1 and 'Smith Dental' in m[0]['body'], (m, adev.messages()))
    sql(f"UPDATE fax_numbers SET number_has_machine=0, number_machine_alerted_at=NULL WHERE number_digits='{LINE}'"); poll()

    # ================ When a push service says no
    ps.got.clear(); ps.answer['dana-phone'] = 500; inbound('4125554507', LINE); poll()
    check('an error counts against the device', sql(f'select push_failures from push_devices where push_user_id={DANA_ID}') == '1')
    ps.answer.pop('dana-phone'); inbound('4125554508', LINE); poll()
    check('and a success clears that', sql(f'select push_failures from push_devices where push_user_id={DANA_ID}') == '0')
    sql(f"INSERT INTO push_devices (push_user_id, push_endpoint_hash, push_endpoint, push_key, push_secret, push_name, push_created_at) SELECT {DANA_ID}, sha2('https://localhost:18096/send/gone',256), 'https://localhost:18096/send/gone', push_key, push_secret, 'Firefox on Windows', NOW() FROM push_devices WHERE push_user_id={DANA_ID}")
    ps.answer['gone'] = 410; inbound('4125554509', LINE); poll()
    check('one that\'s gone is forgotten, the other isn\'t', devices(DANA_ID) == 1 and 'dana-phone' in sql(f'select push_endpoint from push_devices where push_user_id={DANA_ID}'))
    sql("UPDATE push_devices SET push_failures=19"); ps.answer['dana-phone'] = 500; inbound('4125554515', LINE); poll()
    check('and one that fails 20 times', devices(DANA_ID) == 0); ps.answer.clear()
    check('the page notices and offers it again', d.goto(BASE + '/account.php') and d.wait_for_selector('[data-push-start]:visible') is not None)
    turn_on(d)
    ps.wait['dana-phone'] = 30; n = len(mails(DANA[0], 'New fax from')); t0 = time.time(); inbound('4125554516', LINE); inbound('4125554517', LINE); inbound('4125554518', LINE); poll(); took = time.time() - t0
    check('one that never answers holds things up once, and emails still go', took < 20 and len(mails(DANA[0], 'New fax from')) == n + 3 and devices(DANA_ID) == 1, (took, len(mails(DANA[0], 'New fax from')) - n))
    ps.wait.clear()

    # ================ Where it will and won't send
    bad = ['http://localhost:18096/x', 'https://127.0.0.1/x', 'https://10.0.0.1/x', 'https://localhost/x', 'https://localhost:18097/x', 'https://example.com/x', 'https://fcm.googleapis.com.evil.test/x', 'https://evilgoogle.com/x', 'https://fcm.googleapis.com:8443/x',
           'https://me@fcm.googleapis.com/x', 'https://fcm.googleapis.com/' + 'x' * 1000, 'file:///etc/passwd', '', 'https://fcm.googleapis.com/é']
    card(d); keep = devices()
    res = [call(d, 'on', endpoint=u, key=dev.json['keys']['p256dh'], secret=dev.json['keys']['auth'])[0] for u in bad]
    check('addresses anywhere else are refused', res == [422] * len(bad) and devices() == keep, res)
    good = ['https://fcm.googleapis.com/fcm/send/a:b', 'https://jmt17.google.com/fcm/send/x', 'https://updates.push.services.mozilla.com/wpush/v2/x', 'https://web.push.apple.com/x', 'https://wns2-bl2p.notify.windows.com/w/?token=x%3d']
    check('the four real services aren\'t', php("foreach (json_decode('" + json.dumps(good) + "') as $u) echo (int) pushEndpointAllowed($u);") == '11111')
    res = [call(d, 'on', endpoint=dev.endpoint, key=k_, secret=s_)[0] for k_, s_ in (('', dev.json['keys']['auth']), (ps.b64(b'\x04' + b'\x01' * 64), dev.json['keys']['auth']), (ps.b64(dev.point[:33]), dev.json['keys']['auth']), (dev.json['keys']['p256dh'], 'abc'), ('<script>', '!!'))]
    check('keys that can\'t work are refused', res == [422] * 5, res)
    check('needs the page\'s token', call(d, 'on', csrf='x', endpoint=dev.endpoint)[0] == 400)
    check('needs a sign-in', requests.post(BASE + '/push.php', data={'action': 'on'}, proxies=NP).status_code in (400, 401))
    check('only takes a POST', requests.get(BASE + '/push.php', proxies=NP).status_code == 405)

    # ================ The browser changes its address by itself
    r = requests.post(BASE + '/push.php', data={'action': 'renew', 'old': 'https://localhost:18096/send/nobody', 'endpoint': 'https://localhost:18096/send/evil', 'key': dev.json['keys']['p256dh'], 'secret': dev.json['keys']['auth']}, proxies=NP)
    check('a new address needs the old one', r.json() == {'ok': False} and 'evil' not in sql('select group_concat(push_endpoint) from push_devices'))
    dev2 = ps.Device('dana-phone2')
    d.goto(BASE + '/account.php'); worker = d.context.service_workers[0] if d.context.service_workers else d.context.wait_for_event('serviceworker')
    worker.evaluate("""async ([o, n]) => { const e = new Event('pushsubscriptionchange'); let job; e.waitUntil = p => job = p;
        e.oldSubscription = { endpoint: o }; e.newSubscription = { endpoint: n.endpoint, toJSON: () => n }; self.dispatchEvent(e); await job; }""", [dev.endpoint, dev2.json])
    ps.got.clear(); inbound('4125554519', LINE); poll()
    check('the background script passes a new address on', len(dev2.messages()) == 1 and not dev.messages(), sql('select push_endpoint from push_devices'))
    ck = [c for c in d.context.cookies() if c['name'] == 'fax_notify']
    check('and signing out still finds the device', ck[0]['value'] == sql(f'select push_endpoint_hash from push_devices where push_user_id={DANA_ID}'))

    # ================ Showing one, in a real browser
    cdp = d.context.new_cdp_session(d); regs = []
    cdp.on('ServiceWorker.workerRegistrationUpdated', lambda e: regs.extend(e['registrations'])); cdp.send('ServiceWorker.enable'); d.wait_for_timeout(500)
    msg = dev2.messages()[0]
    cdp.send('ServiceWorker.deliverPushMessage', {'origin': BASE, 'registrationId': regs[-1]['registrationId'], 'data': json.dumps(msg)}); d.wait_for_timeout(800)
    shown = worker.evaluate("async () => (await self.registration.getNotifications()).map(n => [n.title, n.body, n.tag, n.data.url, n.icon])")
    check('it\'s shown with the fax to open', any(x[0] == msg['title'] and x[1] == msg['body'] and x[3] == msg['url'] for x in shown), shown)
    cdp.send('ServiceWorker.deliverPushMessage', {'origin': BASE, 'registrationId': regs[-1]['registrationId'], 'data': 'not json'}); d.wait_for_timeout(800)
    check('one it can\'t read still shows something', 'Something new in the fax portal' in str(worker.evaluate("async () => (await self.registration.getNotifications()).map(n => n.title)")))
    press = """async ([url, open]) => { const opened = []; const all = self.clients.matchAll; let focused = 0;
        Object.defineProperty(self.clients, 'openWindow', { value: async u => opened.push(u), configurable: true });
        Object.defineProperty(self.clients, 'matchAll', { value: async () => open.map(u => ({ url: u, focus: () => focused++ })), configurable: true });
        const e = new Event('notificationclick'); let job; e.waitUntil = p => job = p; e.notification = { close() {}, data: { url } };
        self.dispatchEvent(e); await job; return [opened, focused]; }"""
    check('pressing it opens the fax, leaving a half-written one alone', worker.evaluate(press, ['/fax.php?id=7', [BASE + '/send.php']]) == [[BASE + '/fax.php?id=7'], 0])
    check('or comes back to it when it\'s open already', worker.evaluate(press, ['/fax.php?id=7', [BASE + '/fax.php?id=7']]) == [[], 1])
    check('and never goes to another site', worker.evaluate(press, ['https://evil.test/', []]) == [[], 0])

    # ================ Other devices, and stopping
    sql(f"INSERT INTO push_devices (push_user_id, push_endpoint_hash, push_endpoint, push_key, push_secret, push_name, push_used_at, push_created_at) SELECT {DANA_ID}, sha2('https://localhost:18096/send/ipad',256), 'https://localhost:18096/send/ipad', push_key, push_secret, 'Safari on iPad', NOW(), NOW() FROM push_devices WHERE push_user_id={DANA_ID}")
    d.context.add_init_script(fake(dev2)); t = card(d)
    check('my other devices are listed, this one isn\'t', 'Safari on iPad' in t and 'Chrome on Linux' not in t and 'last notification' in t, t)
    d.locator('#notifications').screenshot(path='shots/n2_devices.png'); d.screenshot(path='shots/n3_account.png', full_page=True)
    theirs = sql(f'select push_id from push_devices where push_user_id={ADMIN_ID}')
    d.evaluate("id => { document.querySelector('#notifications [name=push_id]').value = id; }", theirs); d.click('#notifications li button'); d.wait_for_load_state()
    check('someone else\'s device can\'t be removed', devices(ADMIN_ID) == 1)
    card(d); d.click('#notifications li button'); d.wait_for_load_state()
    check('mine can', devices(DANA_ID) == 1 and "doesn't get notifications any more" in d.inner_text('main'))
    # Password change: this one stays, others go
    sql(f"INSERT INTO push_devices (push_user_id, push_endpoint_hash, push_endpoint, push_key, push_secret, push_name, push_created_at) SELECT {DANA_ID}, sha2('https://localhost:18096/send/lost',256), 'https://localhost:18096/send/lost', push_key, push_secret, 'Chrome on Android', NOW() FROM push_devices WHERE push_user_id={DANA_ID}")
    d.goto(BASE + '/account.php'); d.fill('#current', DANA[1]); d.fill('#password', 'Another-Pass-1'); d.fill('#password_confirm', 'Another-Pass-1'); d.click('button:has-text("Change password")'); d.wait_for_load_state()
    check('a new password turns off a lost phone, not this one', sql(f'select push_name from push_devices where push_user_id={DANA_ID}') == 'Chrome on Linux')
    sql(f"UPDATE users SET user_password_hash='{pw}' WHERE user_id={DANA_ID}")
    d.goto(BASE + '/'); check('signed out by that: still on', 'login' in d.url and devices(DANA_ID) == 1)
    signin(d, DANA); check('signing in again as the same person: still on', devices(DANA_ID) == 1 and [c for c in d.context.cookies() if c['name'] == 'fax_notify'])
    d.click('a[data-bs-toggle=menu]:has-text("Dana")'); d.click('button:has-text("Sign out")'); d.wait_for_load_state()
    check('signing out turns it off', devices(DANA_ID) == 0 and not [c for c in d.context.cookies() if c['name'] == 'fax_notify'])
    signin(d, DANA); check('and the page says so next time', 'Turn on for this device' in card(d)); turn_on(d)
    d.context.clear_cookies(name='pittpcfax')
    signin(d, ('bill@smithdental.test', DANA[1]))
    check('someone else signing in on it ends the first one\'s', devices() == 1 and devices(ADMIN_ID) == 1, sql('select push_user_id, push_name from push_devices'))
    # An admin sets a password
    d.context.clear_cookies(); signin(d, DANA); turn_on(d)
    a.goto(BASE + '/admin/users.php?q=dana'); csrf = a.get_attribute('input[name=csrf]', 'value')
    a.evaluate("f => fetch('/admin/users.php', {method:'POST', body:new URLSearchParams(f)})", {'csrf': csrf, 'action': 'set_password', 'user_id': DANA_ID, 'new_password': DANA[1]})
    check('an admin setting their password turns theirs off', devices(DANA_ID) == 0)
    pw2 = sql(f"select user_password_hash from users where user_id={DANA_ID}")

    # ================ Using the portal as someone
    a.goto(BASE + '/admin/users.php'); csrf = a.get_attribute('input[name=csrf]', 'value')
    a.evaluate("f => fetch('/impersonate.php', {method:'POST', body:new URLSearchParams(f)})", {'csrf': csrf, 'action': 'start', 'user_id': DANA_ID})
    a.goto(BASE + '/account.php'); csrf2 = a.get_attribute('input[name=csrf]', 'value')
    r = a.evaluate("async f => { const r = await fetch('/push.php', {method:'POST', body:new URLSearchParams(f)}); return [r.status, await r.text()]; }", {'csrf': csrf2, 'action': 'on', 'endpoint': adev.endpoint, 'key': adev.json['keys']['p256dh'], 'secret': adev.json['keys']['auth']})
    check('an admin using the portal as someone can\'t take over their notifications', 'using the portal as' in a.inner_text('body') and not a.locator('#notifications').count() and r[0] == 403 and devices(ADMIN_ID) == 1, r)
    a.evaluate("f => fetch('/impersonate.php', {method:'POST', body:new URLSearchParams(f)})", {'csrf': csrf2, 'action': 'stop'})

    # ================ Browsers that can't, or won't
    x = person(b, DANA, allow=False, script="Object.defineProperty(Notification, 'permission', {get: () => 'denied'})")
    check('blocked: says how to allow it', 'blocked in this browser' in card(x) and not x.is_visible('[data-push-start]'))
    x = person(b, DANA, allow=False, script="delete window.PushManager", user_agent='Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1')
    x.set_viewport_size({'width': 390, 'height': 844})
    check('iPhone in Safari: home screen first', 'Add to Home Screen' in card(x)); x.locator('#notifications').screenshot(path='shots/n4_iphone.png')
    x = person(b, DANA, allow=False, script="delete window.PushManager"); check('a browser without it says so', "can't show notifications" in card(x))
    x.goto(BASE.replace('localhost', '127.0.0.1') + '/login.php')
    x2 = person(b, None, dev); x2.goto('http://127.0.0.1:18080/login.php'); x2.fill('#email', DANA[0]); x2.fill('#password', DANA[1]); x2.click('button[type=submit]:has-text("Sign in")'); x2.wait_for_load_state(); x2.goto('http://127.0.0.1:18080/account.php'); x2.wait_for_selector('[data-push-cannot]:visible')
    check('at another address: says which one to use', 'only work at http://localhost:18080' in x2.inner_text('#notifications'))
    # Turned off in the browser's own settings since
    d.context.clear_cookies(); signin(d, DANA); turn_on(d); d.evaluate("localStorage.removeItem('sub')"); d.goto(BASE + '/account.php'); d.wait_for_selector('[data-push-start]:visible')
    check('turned off in the browser: the portal catches up', devices(DANA_ID) == 0)
    turn_on(d); d.click('[data-push-stop]'); d.wait_for_selector('[data-push-start]:visible')
    check('turn off here', devices(DANA_ID) == 0 and not d.evaluate("localStorage.getItem('sub')"))

    # ================ secret.key replaced
    turn_on(d); old = sql("select setting_value from settings where setting_key='push_keys'"); sql(f"UPDATE settings SET setting_value = CONCAT(SUBSTRING_INDEX(setting_value, ' ', 1), ' enc:', TO_BASE64(REPEAT('x', 80))) WHERE setting_key='push_keys'")
    n = len(mails(DANA[0], 'New fax from')); inbound('4125554520', LINE); out = poll()
    check('a key it can\'t open doesn\'t stop the rest', len(mails(DANA[0], 'New fax from')) == n + 1 and "key for notifications can't be opened" in out, out)
    d.goto(BASE + '/account.php'); d.wait_for_selector('[data-push-stop]:visible'); d.click('[data-push-stop]'); d.wait_for_selector('[data-push-start]:visible'); turn_on(d); ps.got.clear(); d.click('[data-push-test]'); d.wait_for_selector('[data-push-message]:not(.d-none)')
    check('turning it on again makes a new one that works', sql("select setting_value from settings where setting_key='push_keys'").split(' ')[0] != old.split(' ')[0] and len(ps.got) == 1 and ps.token(ps.got[0]) and devices(ADMIN_ID) == 0)

    # ================ Opened from the home screen
    x = person(b, DANA, script="Object.defineProperty(navigator, 'standalone', {get: () => true}); window.badge = []; navigator.setAppBadge = async n => window.badge.push(n);")
    x.goto(BASE + '/inbox.php'); unread = x.get_attribute('body', 'data-unread')
    check('the icon gets the number of new faxes', x.evaluate('window.badge') == [int(unread)] and int(unread) > 0, unread)
    away = """ms => { const now = Date.now; Object.defineProperty(document, 'hidden', {value: true, configurable: true}); document.dispatchEvent(new Event('visibilitychange'));
        Date.now = () => now() + ms; Object.defineProperty(document, 'hidden', {value: false, configurable: true}); window.stale = 1; document.dispatchEvent(new Event('visibilitychange')); }"""
    x.evaluate(away, 5000); x.wait_for_timeout(500); a1 = x.evaluate('window.stale')
    x.evaluate(away, 120000); x.wait_for_timeout(1200); a2 = x.evaluate('window.stale')
    check('coming back to a list after a while loads it again', a1 == 1 and a2 is None, (a1, a2))
    x.goto(BASE + '/send.php'); x.evaluate(away, 120000); x.wait_for_timeout(800); check('a fax being written is left alone', x.evaluate('window.stale') == 1)
    x.goto(BASE + '/inbox.php'); x.locator('tbody input[type=checkbox]').first.check(); x.evaluate(away, 120000); x.wait_for_timeout(800); check('so is a list with faxes ticked', x.evaluate('window.stale') == 1)
    x = person(b, DANA); x.goto(BASE + '/inbox.php'); x.evaluate(away, 120000); x.wait_for_timeout(800); check('and a normal browser tab', x.evaluate('window.stale') == 1)
    a.goto(BASE + '/'); check('no number on an admin\'s icon', a.get_attribute('body', 'data-unread') is None)
    d.goto(BASE + '/help.php#phone'); t = d.inner_text('#phone')
    check('help explains the home screen for both phones', 'Add to Home Screen' in t and 'Android' in t and 'Lost the phone' in t); d.locator('#phone').screenshot(path='shots/n5_help.png')
    check('no errors in the browser', not d.errors and not a.errors and not x.errors, (d.errors, a.errors, x.errors))
    b.close()
sql("""REPLACE INTO settings VALUES ('cfg.base_url', '"http://127.0.0.1:18080"'); DELETE FROM push_devices""")
done()
