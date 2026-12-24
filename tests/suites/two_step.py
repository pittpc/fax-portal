"""Two-step sign-in."""
from lib import *
import pyotp, urllib.parse, concurrent.futures, numpy as np, cv2
uid = lambda e: sql(f"select user_id from users where user_email='{e}'")
SMITH = sql("select client_id from clients where client_name='Smith Dental'")
pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
sql(f"UPDATE users SET user_password_hash='{pw}' WHERE user_email='bill@smithdental.test'")
clear = lambda: sql("DELETE FROM login_attempts")
unstep = lambda e: sql(f"UPDATE users SET user_totp_last_step=NULL WHERE user_email='{e}'")
clear()

def signin(page, user, pw, path='/login.php'):
    page.goto(BASE + path); page.fill('#email', user); page.fill('#password', pw); page.click('button[type=submit]'); page.wait_for_load_state()
def code(page, c):
    if page.locator('[data-code-boxes]').count(): # sends itself after the sixth digit
        with page.expect_navigation(): page.fill('#code', c)
    else: page.fill('#code', c); page.click('form:has(#code) button[type=submit]')
    page.wait_for_load_state()
def signout(page):
    page.click('.navbar [data-bs-toggle=menu]:has(.bi-person-circle)'); page.click('text=Sign out'); page.wait_for_load_state()
def qr(page):
    img = cv2.imdecode(np.frombuffer(page.locator('#qr').screenshot(), np.uint8), 1)
    # OpenCV misses the odd code at one size and reads it at another, and does better with white around it
    img = cv2.copyMakeBorder(img, 40, 40, 40, 40, cv2.BORDER_CONSTANT, value=(255, 255, 255))
    for scale in (3, 1, 2, 1.5, 4):
        for how in (cv2.INTER_NEAREST, cv2.INTER_CUBIC):
            text = cv2.QRCodeDetector().detectAndDecode(cv2.resize(img, None, fx=scale, fy=scale, interpolation=how))[0]
            if text: return text
    return ''

with sync_playwright() as p:
    b = chrome(p)
    dana = login(b, *DANA)
    dana.on('dialog', lambda d: d.accept())

    # ---- Setting it up
    dana.goto(BASE + '/account.php')
    check('my account: off, with a button', 'Off' in dana.inner_text('#two-step') and dana.locator('#two-step a:has-text("Set it up")').count() == 1)
    dana.click('#two-step a'); dana.wait_for_load_state()
    dana.wait_for_selector('#qr svg')
    uri = qr(dana)
    dana.screenshot(path='shots/90_two_step_setup.png', full_page=True)
    dana.click('summary')
    typed = dana.inner_text('#code' if False else 'details code').replace(' ', '')
    q = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(uri).query))
    check('QR code scans, with the same key as the typed one', uri.startswith('otpauth://totp/') and q.get('secret') == typed and q.get('issuer') == 'Fax Portal', uri)
    check('QR names the account', 'dana@smithdental.test' in urllib.parse.unquote(uri))
    code(dana, '000000')
    check('wrong first code: not turned on', "isn't right" in dana.inner_text('main') and sql(f"select user_totp_enabled_at is null from users where user_email='{DANA[0]}'") == '1')
    dana.click('summary')
    check('same key after a wrong code', dana.inner_text('details code').replace(' ', '') == typed)
    totp = pyotp.TOTP(typed)
    code(dana, totp.now())
    codes = dana.inner_text('#recoveryCodes').split()
    check('turned on, 8 recovery codes shown', len(codes) == 8 and all(re.fullmatch(r'[a-z2-7]{4}-[a-z2-7]{4}-[a-z2-7]{4}', c) for c in codes), codes)
    dana.screenshot(path='shots/91_recovery_codes.png')
    dana.click("text=I've saved them"); dana.wait_for_load_state()
    check('my account says On', 'On' in dana.inner_text('#two-step') and '8 of 8 left' in dana.inner_text('#two-step'))
    dana.goto(BASE + '/two_step_setup.php')
    check('codes aren\'t shown again', 'account.php' in dana.url)
    dana.screenshot(path='shots/92_account.png', full_page=True)
    row = sql(f"select user_totp_secret from users where user_email='{DANA[0]}'")
    check('secret stored encrypted, codes as hashes', row.startswith('enc:') and typed not in row and codes[0].replace('-', '') not in sql('select group_concat(code_hash) from recovery_codes'))

    # ---- Signing in
    signout(dana)
    signin(dana, *DANA, path='/login.php?next=' + urllib.parse.quote('/inbox.php?box=sent'))
    check('password alone isn\'t enough', 'two_step.php' in dana.url and dana.locator('#code').count() == 1, dana.url)
    dana.screenshot(path='shots/93_two_step_code.png')
    other = dana.context.new_page(); other.goto(BASE + '/inbox.php')
    check('nothing opens before the code', 'login.php' in other.url); other.close()
    r = dana.context.request.get(BASE + '/file.php?id=1', max_redirects=0)
    check('no fax file either', r.status == 302 and 'login.php' in r.headers['location'])
    code(dana, totp.now())
    check('the code used for setup can\'t be used again', "isn't right" in dana.inner_text('main'))
    unstep(DANA[0])
    c = totp.now(); code(dana, c[:3] + ' ' + c[3:])
    check('the right code signs in, to the page they wanted', dana.url.endswith('/inbox.php?box=sent'), dana.url)
    check('audit: with a code', sql("select log_details from audit_log where log_action='sign_in' order by log_id desc limit 1") == 'With a two-step code')
    second = b.new_context().new_page(); signin(second, *DANA); code(second, c)
    check('same code on another computer is refused', "isn't right" in second.inner_text('main'))

    # ---- Recovery codes
    second.click('text=Lost your phone?'); second.wait_for_load_state()
    code(second, codes[0].upper())
    check('recovery code signs in and says how many are left', '7 left' in second.inner_text('main') and 'login' not in second.url, second.inner_text('main')[:200])
    signout(second); signin(second, *DANA); second.click('text=Lost your phone?'); second.wait_for_load_state(); code(second, codes[0])
    check('and works only once', 'already used' in second.inner_text('main'))
    second.click('text=Sign in as someone else'); second.wait_for_load_state()
    second.goto(BASE + '/two_step.php')
    check('cancel goes back to the start', 'login.php' in second.url)

    # ---- Trusted computer
    clear(); unstep(DANA[0])
    signin(second, *DANA); second.check('#trust'); code(second, totp.now())
    ck = [x for x in second.context.cookies() if x['name'] == 'pittpcfax_device']
    check('trusted cookie: 30 days, hidden from scripts', ck and ck[0]['httpOnly'] and 29 < (ck[0]['expires'] - time.time()) / 86400 < 31 and ck[0]['value'] not in sql('select group_concat(device_token_hash) from trusted_devices'))
    signout(second); signin(second, *DANA)
    check('trusted computer: no code', 'two_step' not in second.url and 'login' not in second.url, second.url)
    signout(second); signin(second, 'bill@smithdental.test', DANA[1])
    check('Bill on the same computer: no two-step of his own, signs in', 'two_step' not in second.url)
    signout(second)
    sql("UPDATE trusted_devices SET device_created_at = NOW() - INTERVAL 10 DAY")
    sql("REPLACE INTO settings VALUES ('cfg.two_step_remember_days', '7')"); signin(second, *DANA)
    check('fewer days in Settings counts for computers already trusted', 'two_step' in second.url)
    sql("REPLACE INTO settings VALUES ('cfg.two_step_remember_days', '0')"); second.reload()
    check('0 days: no box to tick', second.locator('#trust').count() == 0)
    sql("DELETE FROM settings WHERE setting_key='cfg.two_step_remember_days'")
    dana.goto(BASE + '/account.php')
    check('my account counts trusted computers', "don't ask for a code" in dana.inner_text('#two-step'))
    dana.click('text=Ask on all'); dana.wait_for_load_state()
    check('ask on all: forgotten', sql('select count(*) from trusted_devices') == '0')
    # Changing the password forgets them too
    sql(f"INSERT INTO trusted_devices VALUES (REPEAT('a',64), {uid(DANA[0])}, NOW() + INTERVAL 5 DAY, NOW())")
    admin = login(b, *ADMIN); admin.on('dialog', lambda d: d.accept())
    admin.goto(BASE + '/admin/users.php')
    def menu(who, item):
        r = admin.locator('tr', has_text=who); r.locator('button[aria-label=Actions]').click(); r.locator('.menu button', has_text=item).first.click()
    menu('dana@', 'Set password'); admin.wait_for_selector('#passwordModal[open]'); admin.fill('#setPasswordInput', DANA[1]); admin.click('#passwordModal button[type=submit]'); admin.wait_for_load_state()
    check('new password: trusted computers forgotten', sql('select count(*) from trusted_devices') == '0')
    r = admin.locator('tr', has_text='dana@')
    check('users list: Two-step on', 'Two-step on' in r.inner_text())

    # ---- Password changed between the two steps
    clear(); third = b.new_context().new_page(); signin(third, *DANA)
    sql(f"UPDATE users SET user_password_hash = CONCAT(user_password_hash, 'x') WHERE user_email='{DANA[0]}'"); unstep(DANA[0])
    code(third, totp.now())
    check('password changed in between: back to the start', 'login.php' in third.url)
    sql(f"UPDATE users SET user_password_hash = '{pw}' WHERE user_email='{DANA[0]}'")

    # ---- Guessing
    clear(); signin(third, *DANA)
    for i in range(5): code(third, f'{100000 + i}')
    check('5 wrong codes: still just wrong', "isn't right" in third.inner_text('main'))
    unstep(DANA[0]); code(third, totp.now())
    check('6th try locked, even with the right code', 'Too many failed sign-ins' in third.inner_text('main'), third.inner_text('main')[:200])
    signin(third, *DANA)
    check('password step locked too', 'Too many failed sign-ins' in third.inner_text('main'))
    clear()
    def burst(i):
        s = requests.Session(); s.trust_env = False
        t = re.search(r'name="csrf" value="(\w+)"', s.get(BASE + '/login.php').text)[1]
        return 'match' in s.post(BASE + '/login.php', data={'csrf': t, 'email': 'pat@smithdental.test', 'password': 'wrong%d' % i}).text
    with concurrent.futures.ThreadPoolExecutor(16) as ex: tried = sum(ex.map(burst, range(40)))
    check('40 password tries at once: at most 5 are checked', tried <= 5, tried)
    clear()

    # ---- Turning it off, new codes
    dana = login(b, *DANA); unstep(DANA[0]); code(dana, totp.now()); dana.goto(BASE + '/account.php')
    dana.click('#two-step button:has-text("Turn off")'); dana.wait_for_selector('#twoStepModal[open]'); dana.fill('#twoStepPassword', 'nope'); dana.click('#twoStepModal button[type=submit]'); dana.wait_for_load_state()
    check('turn off: wrong password refused', "password isn't right" in dana.inner_text('main') and sql(f"select user_totp_enabled_at is not null from users where user_email='{DANA[0]}'") == '1')
    dana.click('#two-step button:has-text("New codes")'); dana.wait_for_selector('#twoStepModal[open]'); dana.fill('#twoStepPassword', DANA[1]); dana.click('#twoStepModal button[type=submit]'); dana.wait_for_load_state()
    fresh = dana.inner_text('#recoveryCodes').split()
    check('new recovery codes replace the old', len(fresh) == 8 and not set(fresh) & set(codes) and sql('select count(*) from recovery_codes') == '8')
    dana.click("text=I've saved them"); dana.wait_for_load_state()
    dana.click('#two-step button:has-text("Turn off")'); dana.wait_for_selector('#twoStepModal[open]'); dana.fill('#twoStepPassword', DANA[1]); dana.click('#twoStepModal button[type=submit]'); dana.wait_for_load_state()
    check('turned off', 'Off' in dana.inner_text('#two-step') and sql('select count(*) from recovery_codes') == '0')
    dana2 = login(b, *DANA)
    check('then the password is enough again', 'two_step' not in dana2.url and 'login' not in dana2.url)

    # ---- Required by the client
    bill = login(b, 'bill@smithdental.test', DANA[1])
    admin.goto(BASE + '/admin/clients.php')
    r = admin.locator('tr', has_text='Smith Dental'); r.locator('button[aria-label=Actions]').click(); r.locator('button', has_text='Edit').click(); admin.wait_for_selector('#clientModal[open]')
    check('client window: not required, attachments allowed', not admin.is_checked('#clientTwoStep') and admin.is_checked('#clientAttachments'))
    admin.check('#clientTwoStep'); admin.uncheck('#clientAttachments'); admin.screenshot(path='shots/94_client_modal.png')
    admin.click('#clientModal button[type=submit]'); admin.wait_for_load_state()
    check('admin told how many have to set it up', re.search(r'\d (people have|person has) to set up two-step', admin.inner_text('main')) is not None)
    check('clients list says so', 'Two-step sign-in required · No faxes in emails' in admin.locator('tr', has_text='Smith Dental').inner_text())
    admin.screenshot(path='shots/95_clients.png')
    for path in ('/', '/inbox.php', '/send.php', '/help.php', '/account.php'):
        bill.goto(BASE + path)
        if 'two_step_setup' not in bill.url: break
    check('every page leads to setup first', 'two_step_setup' in bill.url, bill.url)
    r = bill.context.request.get(BASE + '/file.php?id=1', max_redirects=0)
    check('files too', r.status == 302 and 'two_step_setup' in r.headers['location'])
    bill.goto(BASE + '/inbox.php?box=sent')
    check('setup says why', 'now requires two-step sign-in' in bill.inner_text('main') and bill.locator('text=Not now').count() == 0)
    bill.click('summary'); bt = pyotp.TOTP(bill.inner_text('details code').replace(' ', ''))
    code(bill, bt.now()); bill.click("text=I've saved them"); bill.wait_for_load_state()
    check('then the page they wanted', bill.url.endswith('/inbox.php?box=sent'), bill.url)
    bill.goto(BASE + '/account.php')
    check('required: can redo it, not turn it off', 'Set up again' in bill.inner_text('#two-step') and 'Turn off' not in bill.inner_text('#two-step'))
    admin.goto(BASE + '/admin/users.php')
    check('users list: who hasn\'t yet', 'Two-step not set up yet' in admin.locator('tr', has_text='dana@').inner_text())
    admin.screenshot(path='shots/96_users.png', full_page=True)
    menu('bill@', 'Reset two-step'); admin.wait_for_load_state()
    check('admin reset', 'reset for Bill' in admin.inner_text('main') and sql("select user_totp_secret is null from users where user_email='bill@smithdental.test'") == '1' and sql("select count(*) from audit_log where log_action='two_step_reset'") == '1')
    bill.goto(BASE + '/')
    check('Bill sets it up again', 'two_step_setup' in bill.url)
    bill.click('text=Sign out'); bill.wait_for_load_state()
    check('or signs out', 'login.php' in bill.url)

    # ---- Attachments off for the client
    sql(f"UPDATE clients SET client_require_two_step=0 WHERE client_id={SMITH}")
    sql(f"UPDATE users SET user_attach_pdf=1, user_notify_received=1 WHERE user_email='{DANA[0]}'")
    inbound('4125556001'); poll()
    m = mails('dana@', '555-6001')
    check('attachments off for the client: link only', len(m) == 1 and not m[0]['files'], m and m[0]['files'])
    dana.goto(BASE + '/account.php')
    check('my account: no attach choice', dana.locator('#attach_pdf').count() == 0)
    dana.click('form:has([value=profile]) button[type=submit]'); dana.wait_for_load_state()
    check('their choice is kept for later', sql(f"select user_attach_pdf from users where user_email='{DANA[0]}'") == '1')
    admin.goto(BASE + '/admin/users.php')
    check('users list: no PDF attached', 'PDF attached' not in admin.locator('tr', has_text='dana@').inner_text())
    menu('dana@', 'Edit'); admin.wait_for_selector('#userModal[open]')
    check('user window says it\'s off for this client', admin.is_disabled('#alertAttach') and 'Turned off for this client' in admin.inner_text('#alertAttachText'))
    admin.click('#userModal .dialog-footer button[type=submit]'); admin.wait_for_load_state()
    check('saving keeps it', sql(f"select user_attach_pdf from users where user_email='{DANA[0]}'") == '1')
    sql(f"UPDATE clients SET client_allow_attachments=1 WHERE client_id={SMITH}")
    inbound('4125556002'); poll()
    m = mails('dana@', '555-6002')
    check('allowed again: attached', len(m) == 1 and len(m[0]['files']) == 1)

    # ---- Required for admins, and the way back in from the server
    admin.goto(BASE + '/admin/settings.php?tab=security')
    check('settings: trusting this server shows as on', admin.is_checked('#f_trust_this_server'))
    admin.check('#f_two_step_admins'); admin.screenshot(path='shots/97_settings_security.png', full_page=True); admin.click('form:has([name=action][value=save]) button[type=submit]'); admin.wait_for_load_state()
    check('admin sent to setup right away', 'two_step_setup' in admin.url and 'required for Example IT admins' in admin.inner_text('main'), admin.url)
    check('only that was saved', sql("select group_concat(setting_key) from settings where setting_key like 'cfg.t%'") == 'cfg.two_step_admins', sql("select group_concat(setting_key) from settings where setting_key like 'cfg.%'"))
    admin.click('summary'); at = pyotp.TOTP(admin.inner_text('details code').replace(' ', '')); code(admin, at.now()); admin.click("text=I've saved them"); admin.wait_for_load_state()
    check('admin back where they were', 'settings.php' in admin.url, admin.url)
    out = subprocess.run(['php', f'{APP}/bin/create_admin.php', ADMIN[0], 'Johnny'], input=ADMIN[1] + '\n', capture_output=True, text=True).stdout
    check('command line turns it off for a locked-out admin', 'Two-step sign-in is off' in out and sql(f"select user_totp_enabled_at is null from users where user_email='{ADMIN[0]}'") == '1', out)
    sql("DELETE FROM settings WHERE setting_key='cfg.two_step_admins'")

    # ---- Help, and the gap before the database update
    dana.goto(BASE + '/help.php')
    check('help has a two-step section', "can't get past two-step" in dana.inner_text('main'))
    check('no script errors', not dana.errors and not admin.errors, dana.errors + admin.errors)
    b.close()
clear()
done()
