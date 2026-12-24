"""Passkeys, with a stand-in for the fingerprint reader."""
from lib import *
import lib, urllib.parse, base64, hashlib, pyotp
lib.BASE = BASE = 'http://localhost:18080'
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.hazmat.primitives import hashes, serialization
pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
SMITH = sql("select client_id from clients where client_name='Smith Dental'")
sql(f"UPDATE users SET user_password_hash='{pw}', user_disabled_at=NULL, user_totp_secret=NULL, user_totp_enabled_at=NULL WHERE user_email IN ('bill@smithdental.test','dana@smithdental.test','pat@smithdental.test')")
sql("UPDATE clients SET client_require_two_step=0, client_archived_at=NULL; DELETE FROM login_attempts; DELETE FROM passkeys")
sql("""REPLACE INTO settings VALUES ('cfg.base_url', '"http://localhost:18080"')""")
for d in ('cur', 'new'):
    for f in os.listdir('mail/' + d): os.remove(f'mail/{d}/{f}')

class Browser:
    """A browser with its own passkey holder, like a person's own computer"""
    def __init__(s, b, uv=True, aaguid=None):
        s.ctx = b.new_context(viewport={'width': 1360, 'height': 950}); s.page = s.ctx.new_page(); s.errors = []
        s.page.on('pageerror', lambda e: s.errors.append(str(e))); s.page.on('dialog', lambda d: d.accept())
        s.cdp = s.ctx.new_cdp_session(s.page); s.cdp.send('WebAuthn.enable', {'enableUI': False})
        s.auth = s.cdp.send('WebAuthn.addVirtualAuthenticator', {'options': {'protocol': 'ctap2', 'transport': 'internal', 'hasResidentKey': True, 'hasUserVerification': True, 'isUserVerified': uv, 'automaticPresenceSimulation': True}})['authenticatorId']
    def creds(s): return s.cdp.send('WebAuthn.getCredentials', {'authenticatorId': s.auth})['credentials']
    def verified(s, on): s.cdp.send('WebAuthn.setUserVerified', {'authenticatorId': s.auth, 'isUserVerified': on})
    def presence(s, on): s.cdp.send('WebAuthn.setAutomaticPresenceSimulation', {'authenticatorId': s.auth, 'enabled': on})
    def password(s, user, pw, path='/login.php'):
        s.page.goto(BASE + path); s.page.fill('#email', user); s.page.fill('#password', pw); s.page.click('button[type=submit]:has-text("Sign in")'); s.page.wait_for_load_state()
    def out(s): s.ctx.clear_cookies()
def add(p, password, name=''):
    p.goto(BASE + '/account.php'); p.click('#passkeys button:has-text("Add a passkey")'); p.wait_for_selector('#passkeyModal.show')
    p.fill('#passkeyName', name); p.fill('#passkeyPassword', password); p.click('#passkeyModal button[type=submit]')
def go(br, text='Sign in with a passkey'):
    """Press the button with a finger ready, and wait to be let in (the stand-in may pick a suggestion first)"""
    was = br.page.url; br.presence(True)
    try: br.page.click(f'button:has-text("{text}")', timeout=3000, no_wait_after=True)
    except Exception: pass
    br.page.wait_for_function("u => location.href !== u && !/login|two_step\\.php/.test(location.pathname)", arg=was, timeout=10000); br.page.wait_for_load_state()
def msg(p, sel): p.wait_for_function("s => { const m = document.querySelector(s + ' [data-passkey-message]'); return m && m.textContent !== '' }", arg=sel); return p.inner_text(sel + ' [data-passkey-message]')

with sync_playwright() as pw_:
    b = chrome(pw_)
    dana = Browser(b); d = dana.page
    # ================ Adding one
    dana.presence(False)
    dana.password(*DANA)
    d.goto(BASE + '/account.php')
    check('my account: passkeys card explains itself', 'fingerprint, face or PIN' in d.inner_text('#passkeys'))
    d.screenshot(path='shots/c0_account_empty.png', full_page=True)
    dana.presence(True)
    add(d, 'wrong password')
    check('adding needs the right password', "password isn't right" in msg(d, '#passkeyModal') and not dana.creds())
    d.screenshot(path='shots/c1_add_modal.png')
    d.fill('#passkeyPassword', DANA[1]); d.fill('#passkeyName', 'Front <desk> PC')
    d.click('#passkeyModal button[type=submit]'); d.wait_for_selector('#passkeys .list-group-item')
    check('added, with its name shown safely', 'Front <desk> PC' in d.inner_text('#passkeys') and 'not used yet' in d.inner_text('#passkeys'), d.inner_text('#passkeys'))
    d.screenshot(path='shots/c2_account_passkey.png', full_page=True)
    c = dana.creds()[0]
    handle = sql(f"select user_passkey_handle from users where user_email='{DANA[0]}'")
    check('kept on the device for this address, under a random id', c['rpId'] == 'localhost' and c['isResidentCredential'] and base64.b64decode(c['userHandle']) == base64.urlsafe_b64decode(handle + '=='))
    check('only a public key is stored', 'PUBLIC KEY' in sql('select passkey_public_key from passkeys') and 'PRIVATE' not in sql('select passkey_public_key from passkeys'))
    m = mails(DANA[0], 'A passkey was added')
    check('she gets an email about it, no carrier', len(m) == 1 and "Wasn't you?" in m[0]['text'] and 'skyetel' not in m[0]['html'].lower(), m)
    check('audit', sql("select log_details from audit_log where log_action='passkey_added'") == 'Front <desk> PC')
    add(d, DANA[1])
    check('same device twice: says so', 'already a passkey' in msg(d, '#passkeyModal'))
    d.goto(BASE + '/account.php'); d.click('[aria-label^="Rename"]'); d.wait_for_selector('#passkeyRenameModal.show'); d.fill('#passkeyNewName', '  Front   desk '); d.click('#passkeyRenameModal button[type=submit]'); d.wait_for_load_state()
    check('renamed', sql('select passkey_name from passkeys') == 'Front desk')

    # ================ Signing in
    dana.out(); dana.presence(False)
    d.goto(BASE + '/login.php?next=' + urllib.parse.quote('/inbox.php?box=sent'))
    check('sign-in page has the button', d.is_visible('button:has-text("Sign in with a passkey")'))
    d.screenshot(path='shots/c3_login.png')
    go(dana)
    check('signed in with no email or password, to the page she wanted', d.url.endswith('/inbox.php?box=sent') and 'Dana' in d.inner_text('.navbar'), d.url)
    check('audit names the passkey', sql("select log_details from audit_log where log_action='sign_in' order by log_id desc limit 1") == 'With a passkey: Front desk')
    d.goto(BASE + '/account.php'); check('last used', 'last used just now' in d.inner_text('#passkeys'))
    check('the password still works too', (dana.out(), dana.presence(False), dana.password(*DANA), 'login' not in d.url)[-1])
    # Suggestions in the email box (conditional): with presence on, the stand-in picks the passkey by itself
    dana.out(); dana.presence(True)
    d.goto(BASE + '/login.php'); d.wait_for_url(BASE + '/', timeout=8000)
    check('picked from the email box\'s suggestions', 'Dana' in d.inner_text('.navbar'))

    # Not verified (no PIN or fingerprint): refused
    dana.out(); dana.presence(False); d.goto(BASE + '/login.php'); dana.verified(False); dana.presence(True)
    d.click('button:has-text("Sign in with a passkey")')
    t = msg(d, '[data-passkey-sign-in]')
    check('no fingerprint or PIN: not signed in', 'login.php' in d.url and 'password' in t, t)
    dana.verified(True)

    # ================ Forging: straight to the endpoint
    def browserless():
        s = requests.Session(); s.trust_env = False
        t = re.search(r'name="csrf" value="(\w+)"', s.get(BASE + '/login.php').text)[1]
        return s, t
    b64 = lambda x: base64.urlsafe_b64encode(x).rstrip(b'=').decode()
    key = serialization.load_der_private_key(base64.b64decode(c['privateKey']), None)
    cid = base64.b64decode(c['credentialId'])
    count = lambda: int(sql('select passkey_sign_count from passkeys order by passkey_id limit 1'))
    def attempt(s, t, step='sign_in', ch=None, origin=BASE, rp='localhost', flags=5, bump=1, who=None, k=None, typ='webauthn.get', extra=None, cred=None):
        if ch is None: ch = s.post(BASE + '/passkey.php', data={'csrf': t, 'action': step + '_options'}).json()['challenge']
        cd = json.dumps({'type': typ, 'challenge': ch, 'origin': origin, 'crossOrigin': False}).encode()
        ad = hashlib.sha256(rp.encode()).digest() + bytes([flags]) + (count() + bump).to_bytes(4, 'big')
        sig = (k or key).sign(ad + hashlib.sha256(cd).digest(), ec.ECDSA(hashes.SHA256()))
        data = {'csrf': t, 'action': step, 'id': b64(cred or cid), 'client_data': b64(cd), 'authenticator_data': b64(ad), 'signature': b64(sig), 'user_handle': handle if who is None else who}
        data.update(extra or {})
        r = s.post(BASE + '/passkey.php', data=data); r.data_sent = data; r.challenge = ch
        return r
    clear = lambda: sql('DELETE FROM login_attempts')
    clear(); s, t = browserless()
    r = attempt(s, t)
    check('control: a properly signed answer works', r.status_code == 200 and r.json()['next'] == '/', r.text)
    s, t = browserless(); r = attempt(s, t); s2, t2 = browserless()
    replay = dict(r.data_sent, csrf=t2); r2 = s2.post(BASE + '/passkey.php', data=replay)
    s2.post(BASE + '/passkey.php', data={'csrf': t2, 'action': 'sign_in_options'}); r3 = s2.post(BASE + '/passkey.php', data=replay)
    check('a captured answer can\'t be used again', r2.status_code == 422 and r3.status_code == 422, (r2.text, r3.text))
    bad = {}
    for name, kw in {
        'signed for another address': {'origin': 'http://evil.test'}, 'signed from a subdomain': {'origin': 'http://x.localhost:18080'}, 'another port': {'origin': 'http://localhost:9999'},
        'made for another site': {'rp': 'evil.test'}, 'not verified by fingerprint or PIN': {'flags': 1}, 'wrong key': {'k': ec.generate_private_key(ec.SECP256R1())},
        'made-up challenge': {'ch': b64(os.urandom(32))}, 'an answer for adding one': {'typ': 'webauthn.create'}, 'an old counter (copied key)': {'bump': 0},
        'someone else\'s id': {'who': b64(os.urandom(32))}, 'no id': {'who': ''}, 'unknown passkey': {'cred': os.urandom(16)}}.items():
        clear(); s, t = browserless(); r = attempt(s, t, **kw)
        if r.status_code == 200 or 'login.php' not in s.get(BASE + '/account.php').url: bad[name] = r.text
    check('refused: other addresses, wrong keys, no PIN, copied keys, made-up challenges, someone else\'s id', not bad, bad)
    clear(); s, t = browserless()
    odd = [s.post(BASE + '/passkey.php', data=x).status_code for x in ({'csrf': t, 'action': 'sign_in'}, {'csrf': 'x', 'action': 'sign_in_options'}, {'csrf': t, 'action': 'create_options'}, {'csrf': t, 'action': 'second_step_options'}, {'csrf': t, 'action': 'nope'}, {'csrf': t, 'action': 'sign_in', 'id[]': 'x', 'client_data[]': 'y'})]
    check('odd requests get plain refusals', odd == [422, 400, 401, 401, 400, 422] and s.get(BASE + '/passkey.php').status_code == 405, odd)
    clear(); s, t = browserless(); codes = [attempt(s, t, k=ec.generate_private_key(ec.SECP256R1())).status_code for _ in range(22)]
    check('20 failures from one address: locked', codes[:20] == [422] * 20 and codes[20:] == [429, 429], codes)
    clear()
    sql(f"INSERT INTO login_attempts (attempt_ip, attempt_email, attempt_success, attempt_at) SELECT '9.9.9.9', '{DANA[0]}', 0, NOW() FROM users LIMIT 6")
    s, t = browserless(); r = attempt(s, t)
    check('someone else guessing her password doesn\'t lock out her passkey', r.status_code == 200, r.text)
    clear()
    sql(f"UPDATE users SET user_disabled_at=NOW() WHERE user_email='{DANA[0]}'"); s, t = browserless(); r = attempt(s, t)
    check('account turned off: refused', r.status_code == 403 and 'turned off' in r.text, r.text)
    sql(f"UPDATE users SET user_disabled_at=NULL WHERE user_email='{DANA[0]}'"); clear()

    fresh = lambda: sql('UPDATE passkeys SET passkey_sign_count=0')  # the signed-by-hand tries moved it past the browser's own count
    fresh()
    # ================ With two-step sign-in
    # Required by the client. Bill has nothing yet; Dana has a passkey
    dana.presence(False); dana.out(); dana.password(*DANA)
    sql(f"UPDATE clients SET client_require_two_step=1 WHERE client_id={SMITH}")
    d.goto(BASE + '/inbox.php')
    check('required while signed in with a password: passkey asked for', 'two_step.php' in d.url and d.is_visible('button:has-text("Use your passkey")') and d.locator('#code').count() == 0, d.url)
    d.screenshot(path='shots/c4_second_step_only.png')
    r = d.context.request.get(BASE + '/file.php?id=1', max_redirects=0); check('and nothing opens until then', r.status == 302 and 'login.php' in r.headers['location'])
    go(dana, 'Use your passkey'); check('then on to the page', d.url.endswith('/inbox.php'), d.url)
    dana.out(); dana.presence(False); dana.password(*DANA)
    check('password sign-in: passkey is the second step', 'two_step.php' in d.url)
    d.goto(BASE + '/two_step_setup.php'); check('a stolen password can\'t set up a new second step', 'login.php' in d.url, d.url)
    dana.out(); d.goto(BASE + '/login.php'); go(dana); check('passkey sign-in counts as two-step: straight in', d.url == BASE + '/', d.url)
    # Bill: passkey from the setup page
    bill = Browser(b); p = bill.page; bill.password('bill@smithdental.test', DANA[1], '/login.php?next=/inbox.php')
    check('nothing set up: setup page offers a passkey first', 'two_step_setup' in p.url and p.is_visible('button:has-text("Set up a passkey")') and p.is_visible('#qr'))
    check('password just typed, so not asked again', not p.is_visible('#passkeyPassword'))
    p.wait_for_selector('#qr svg'); p.screenshot(path='shots/c5_setup.png', full_page=True)
    # The other's passkey after his password
    with p.expect_navigation(): p.click('button:has-text("Set up a passkey")')
    p.wait_for_load_state(); check('set up: on to the page he wanted', p.url.endswith('/inbox.php') and 'Add one on another device too' in p.inner_text('main'), p.url)
    check('named from what holds it or the browser', sql("select passkey_name from passkeys p join users u on u.user_id=p.passkey_user_id where u.user_email='bill@smithdental.test'") in ('Chrome on Linux', 'Chromium Browser'), sql('select group_concat(passkey_name) from passkeys'))
    s, t = browserless(); s.post(BASE + '/login.php', data={'csrf': t, 'email': 'bill@smithdental.test', 'password': DANA[1]}); t = re.search(r'data-csrf="(\w+)"', s.get(BASE + '/two_step.php').text)[1]
    r = attempt(s, t, 'second_step')
    check('after Bill\'s password, Dana\'s passkey is refused', r.status_code == 422, r.text)
    clear(); s, t = browserless(); s.post(BASE + '/login.php', data={'csrf': t, 'email': DANA[0], 'password': DANA[1]}); t = re.search(r'data-csrf="(\w+)"', s.get(BASE + '/two_step.php').text)[1]
    r = attempt(s, t, 'second_step'); check('and hers after her own works', r.status_code == 200, r.text)
    fresh()
    s, t = browserless(); s.post(BASE + '/login.php', data={'csrf': t, 'email': 'pat@smithdental.test', 'password': DANA[1]}); pg = s.get(BASE + '/two_step_setup.php').text; t = re.search(r'data-csrf="(\w+)"', pg)[1]
    r = s.post(BASE + '/passkey.php', data={'csrf': t, 'action': 'create_options'}); check('setup: adding one without the password right after signing in', r.status_code == 200, r.text)
    sql(f"UPDATE clients SET client_require_two_step=0 WHERE client_id={SMITH}")
    r = s.post(BASE + '/passkey.php', data={'csrf': t, 'action': 'create_options'}); check('but only while setting up two-step', r.status_code == 403 and r.json().get('password'), r.text)
    sql(f"UPDATE clients SET client_require_two_step=1 WHERE client_id={SMITH}")

    # ================ Removing
    p.goto(BASE + '/account.php')
    check('says the passkey covers the requirement', 'already covers it' in p.inner_text('#two-step'))
    p.click('[aria-label^="Remove"]'); p.wait_for_load_state()
    check('removing the only second step: set up another', 'two_step_setup' in p.url and sql("select count(*) from passkeys p join users u on u.user_id=p.passkey_user_id where u.user_email='bill@smithdental.test'") == '0', p.url)
    bill.out(); p.goto(BASE + '/login.php')
    check('a removed passkey: told what to do', "isn't set up here any more" in msg(p, '[data-passkey-sign-in]'))
    clear(); d.goto(BASE + '/account.php'); other = sql('select passkey_id from passkeys limit 1')
    bill.password('bill@smithdental.test', DANA[1]); sql(f"UPDATE clients SET client_require_two_step=0 WHERE client_id={SMITH}"); p.goto(BASE + '/account.php')
    tk = p.get_attribute('[name=csrf]', 'value')
    p.context.request.post(BASE + '/account.php', form={'csrf': tk, 'action': 'passkey_remove', 'passkey_id': other}); p.context.request.post(BASE + '/account.php', form={'csrf': tk, 'action': 'passkey_rename', 'passkey_id': other, 'passkey_name': 'Mine'})
    check('can\'t rename or remove someone else\'s', sql(f'select passkey_name from passkeys where passkey_id={other}') == 'Front desk')

    # ================ App and passkey together
    d.goto(BASE + '/two_step_setup.php'); d.click('summary'); sec = d.inner_text('details code').replace(' ', ''); totp = pyotp.TOTP(sec)
    check('setting up the app by choice: no passkey offer there', d.locator('text=Set up a passkey').count() == 0)
    exec('with d.expect_navigation(): d.fill("#code", totp.now())'); d.wait_for_load_state(); d.click("text=I've saved them"); d.wait_for_load_state()
    dana.out(); dana.presence(False); dana.password(*DANA)
    check('after the password: code or passkey', d.locator('#code').count() == 1 and d.is_visible('button:has-text("Use your passkey")'))
    d.screenshot(path='shots/c6_code_or_passkey.png')
    d.check('#trust'); go(dana, 'Use your passkey'); check('passkey instead of the code, and the computer is trusted', 'login' not in d.url and sql('select count(*) from trusted_devices') == '1', d.url)
    dana.out(); dana.presence(False); d.goto(BASE + '/login.php'); go(dana); check('passkey alone skips the code', d.url == BASE + '/', d.url)

    # ================ Admin
    admin = Browser(b); a = admin.page; admin.password(*ADMIN); a.goto(BASE + '/admin/users.php')
    r = a.locator('tr', has_text='dana@'); check('users list counts passkeys', '1 passkey' in r.inner_text())
    a.screenshot(path='shots/c7_users.png')
    r.locator('button[aria-label=Actions]').click(); r.locator('button', has_text='Reset two-step').click(); a.wait_for_load_state()
    check('reset two-step says the passkey remains', 'They still have a passkey' in a.inner_text('main'))
    r = a.locator('tr', has_text='dana@'); r.locator('button[aria-label=Actions]').click(); r.locator('button', has_text='Remove passkeys').click(); a.wait_for_load_state()
    check('admin removes them', 'Removed 1 passkey from Dana' in a.inner_text('main') and sql('select count(*) from passkeys') == '0' and sql("select count(*) from audit_log where log_action='passkeys_removed_by_admin'") == '1')
    add(a, ADMIN[1]); a.wait_for_selector('#passkeys .list-group-item')
    check('admins have passkeys too', sql('select count(*) from passkeys') == '1')
    sql("REPLACE INTO settings VALUES ('cfg.two_step_admins', 'true')"); a.goto(BASE + '/admin/settings.php?tab=security')
    check('admins required: a passkey counts, and adding it was enough this time', 'settings.php' in a.url, a.url)
    out = subprocess.run(['php', f'{APP}/bin/create_admin.php', ADMIN[0], 'Johnny'], input=ADMIN[1] + '\n', capture_output=True, text=True).stdout
    check('command line removes them for a locked-out admin', 'passkeys are removed' in out and sql('select count(*) from passkeys') == '0', out)
    sql("DELETE FROM settings WHERE setting_key='cfg.two_step_admins'")

    # ================ The address
    dana.out(); dana.password(*DANA); add(d, DANA[1], 'Old address'); d.wait_for_selector('#passkeys .list-group-item')
    sql("UPDATE passkeys SET passkey_site='old.pittpc.com'"); sql(f"UPDATE clients SET client_require_two_step=1 WHERE client_id={SMITH}")
    dana.out(); dana.presence(False); dana.password(*DANA)
    check('portal moved to a new address: old passkeys don\'t lock anyone out', 'two_step_setup' in d.url, d.url)
    sql(f"UPDATE clients SET client_require_two_step=0 WHERE client_id={SMITH}"); d.goto(BASE + '/account.php')
    check('and say why they stopped', "Made for old.pittpc.com, so it doesn't work here" in d.inner_text('#passkeys'))
    d.goto('http://127.0.0.1:18080/login.php')
    check('no button at another address', not d.is_visible('button:has-text("Sign in with a passkey")') and d.is_visible('button:has-text("Sign in")'))
    sql("""REPLACE INTO settings VALUES ('cfg.base_url', '"http://127.0.0.1:18080"')"""); d.goto('http://127.0.0.1:18080/login.php')
    check('address without a name or https: passkeys stay out of sight', 'passkey' not in d.inner_text('body').lower() and d.locator('[data-passkey-sign-in]').count() == 0)
    sql("""REPLACE INTO settings VALUES ('cfg.base_url', '"http://localhost:18080"')""")

    d.goto(BASE + '/help.php'); check('help explains passkeys', 'Signing in with a passkey' in d.inner_text('main'))
    check('no script errors', not (dana.errors + bill.errors + admin.errors), dana.errors + bill.errors + admin.errors)
    b.close()
sql("DELETE FROM settings WHERE setting_key='cfg.base_url'; DELETE FROM passkeys; DELETE FROM login_attempts")
done()
