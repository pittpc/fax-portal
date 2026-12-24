"""Admins setting passwords, and email choices per user."""
import subprocess, re, sys, mailbox, email
from email import policy
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def mail_count(addr):
    n = 0
    for _, msg in mailbox.Maildir('mail', factory=None, create=False).items():
        m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
        if addr in (m['To'] or ''):
            n += 1
    return n

def login(page, user, pw):
    page.goto(BASE + '/login.php')
    page.fill('#email', user)
    page.fill('#password', pw)
    page.click('button[type=submit]')
    page.wait_for_load_state()

with sync_playwright() as p:
    browser = chrome(p)
    admin = browser.new_context(viewport={'width': 1360, 'height': 900}).new_page()
    errors = []
    admin.on('pageerror', lambda e: errors.append(str(e)))
    login(admin, 'admin@msp.test', 'AdminPass123!')

    # 1. New user with a password set by the admin: no invite email, can sign in
    admin.goto(BASE + '/admin/users.php')
    admin.click('button:has-text("Invite user")')
    admin.wait_for_selector('#userModal[open]')
    check('invite ticked by default', admin.is_checked('#sendInvite'))
    check('password field hidden at first', not admin.is_visible('#newPassword'))
    admin.fill('#userModal [name=user_name]', 'Pat Phone')
    admin.fill('#userModal [name=user_email]', 'pat@smithdental.test')
    admin.select_option('#userClient', label='Smith Dental')
    admin.check('#setPassword')
    check('password field shows', admin.is_visible('#newPassword'))
    check('not an invite as well', not admin.is_checked('#sendInvite') and admin.is_visible('#newPassword'))
    admin.click('#newPasswordWrap [data-generate-password]')
    generated = admin.input_value('#newPassword')
    check('generate fills 14 chars and shows it', len(generated) == 14 and admin.get_attribute('#newPassword', 'type') == 'text', generated)
    admin.screenshot(path='shots/20_new_user_with_password.png')
    admin.click('#userModal button[type=submit]')
    admin.wait_for_load_state()
    check('created with password message', 'with the password you set' in admin.content())
    check('stored as active', sql("select user_password_hash is not null from users where user_email='pat@smithdental.test'") == '1')
    check('no invite emailed', mail_count('pat@smithdental.test') == 0)

    pat = browser.new_context().new_page()
    login(pat, 'pat@smithdental.test', generated)
    check('pat signs in with the generated password', pat.url.endswith(':18080/'), pat.url)

    # 2. Edit window does not show password fields
    admin.goto(BASE + '/admin/users.php')
    row = admin.locator('tr', has_text='Pat Phone')
    row.locator('button[aria-label=Actions]').click()
    row.locator('text=Edit').click()
    admin.wait_for_selector('#userModal[open]')
    check('edit window has no password switch', not admin.is_visible('#setPassword'))
    admin.click('#userModal .dialog-footer button[data-bs-dismiss=dialog]')
    admin.wait_for_selector('#userModal', state='hidden')

    # 3. Set password on an existing signed-in user: their session ends, new one works
    row.locator('button[aria-label=Actions]').click()
    row.locator('text=Set password').click()
    admin.wait_for_selector('#passwordModal[open]')
    check('modal titled with name', 'Pat Phone' in admin.inner_text('#passwordModal .dialog-title'))
    check('field starts hidden-type', admin.get_attribute('#setPasswordInput', 'type') == 'password')
    admin.fill('#setPasswordInput', 'short')
    admin.click('#passwordModal button[type=submit]')
    check('browser blocks short password', admin.is_visible('#passwordModal'))
    # bypass the browser check to prove the server refuses too
    resp = admin.request.post(BASE + '/admin/users.php', form={
        'csrf': admin.input_value('#passwordModal [name=csrf]'), 'action': 'set_password',
        'user_id': sql("select user_id from users where user_email='pat@smithdental.test'"), 'new_password': 'short'})
    check('server refuses short password', sql("select count(*) from audit_log where log_action='password_set_by_admin'") == '0')
    admin.goto(BASE + '/admin/users.php')
    row = admin.locator('tr', has_text='Pat Phone')
    row.locator('button[aria-label=Actions]').click()
    row.locator('text=Set password').click()
    admin.wait_for_selector('#passwordModal[open]')
    admin.fill('#setPasswordInput', 'BrandNewPass99')
    admin.screenshot(path='shots/21_set_password_modal.png')
    admin.click('#passwordModal button[type=submit]')
    admin.wait_for_load_state()
    check('set password message', 'Password set for Pat Phone' in admin.content())
    check('audit logged', sql("select count(*) from audit_log where log_action='password_set_by_admin'") == '1')
    pat.goto(BASE + '/inbox.php')
    check('pat\'s old session is signed out', '/login.php' in pat.url, pat.url)
    login(pat, 'pat@smithdental.test', generated)
    check('old password refused', "don't match" in pat.content())
    login(pat, 'pat@smithdental.test', 'BrandNewPass99')
    check('new password works', pat.url.endswith(':18080/'), pat.url)

    # 4. Invited user: setting a password activates them and kills the invite link
    admin.goto(BASE + '/admin/users.php')
    admin.click('button:has-text("Invite user")')
    admin.wait_for_selector('#userModal[open]')
    check('switch reset for next new user', not admin.is_checked('#setPassword') and admin.is_checked('#sendInvite'))
    admin.fill('#userModal [name=user_name]', 'Ivy Invite')
    admin.fill('#userModal [name=user_email]', 'ivy@smithdental.test')
    admin.select_option('#userClient', label='Smith Dental')
    admin.click('#userModal button[type=submit]')
    admin.wait_for_load_state()
    msgs = [email.message_from_bytes(m.as_bytes(), policy=policy.default) for _, m in mailbox.Maildir('mail', factory=None, create=False).items()]
    body = [m for m in msgs if 'ivy@' in (m['To'] or '')][0].get_body(('html',)).get_content()
    link = re.search(r'href="(http://127\.0\.0\.1:18080/reset\.php\?token=[a-f0-9]+)"', body).group(1)
    row = admin.locator('tr', has_text='Ivy Invite')
    check('ivy shows Invited', 'Invited' in row.inner_text())
    row.locator('button[aria-label=Actions]').click()
    row.locator('text=Set password').click()
    admin.wait_for_selector('#passwordModal[open]')
    admin.fill('#setPasswordInput', 'IvysPassword1')
    admin.click('#passwordModal button[type=submit]')
    admin.wait_for_load_state()
    check('ivy now Active', 'Active' in admin.locator('tr', has_text='Ivy Invite').inner_text())
    ivy = browser.new_context().new_page()
    ivy.goto(link)
    check('old invite link no longer works', ivy.url.endswith('/forgot.php'), ivy.url)
    login(ivy, 'ivy@smithdental.test', 'IvysPassword1')
    check('ivy signs in', ivy.url.endswith(':18080/'))

    # 5. Admin sets own password: stays signed in
    admin.goto(BASE + '/admin/users.php')
    row = admin.locator('tr', has_text='admin@msp.test')
    row.locator('button[aria-label=Actions]').click()
    row.locator('text=Set password').click()
    admin.wait_for_selector('#passwordModal[open]')
    admin.fill('#setPasswordInput', 'AdminPass123!')
    admin.click('#passwordModal button[type=submit]')
    admin.wait_for_load_state()
    admin.goto(BASE + '/admin/users.php')
    check('admin still signed in after setting own password', admin.url.endswith('/admin/users.php'), admin.url)

    # 6. User changes own password under My account: this device stays, other device signs out
    pat2 = browser.new_context().new_page()
    login(pat2, 'pat@smithdental.test', 'BrandNewPass99')
    pat.goto(BASE + '/account.php')
    pat.fill('#current', 'BrandNewPass99')
    pat.fill('#password', 'PatsOwnPass123')
    pat.fill('#password_confirm', 'PatsOwnPass123')
    pat.click('button:has-text("Change password")')
    pat.wait_for_load_state()
    check('changing own password keeps this device', 'Your password is changed' in pat.content())
    pat2.goto(BASE + '/inbox.php')
    check('other device signed out', '/login.php' in pat2.url, pat2.url)

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
