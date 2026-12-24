"""New fax emails with and without the PDF attached."""
import subprocess, sys, json, mailbox, email, time
from email import policy
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def poll():
    return subprocess.run(['php', APP + '/cron/poll.php', '-v'], capture_output=True, text=True).stdout

def inbound(sender):
    subprocess.run(['curl', '-s', MOCK + '/_test/inbound', '--form-string', 'to=4125550101', '--form-string', 'from=' + sender,
                    '-F', 'file=@files/inbound.pdf;type=application/pdf'], capture_output=True)

def mails_to(addr, subject_has):
    out = []
    for _, msg in mailbox.Maildir('mail', factory=None, create=False).items():
        m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
        if addr in (m['To'] or '') and subject_has in (m['Subject'] or ''):
            out.append([part.get_filename() for part in m.walk() if part.get_filename()])
    return out

def prefs(addr):
    return sql(f"select concat(user_notify_received, user_notify_sent, user_attach_pdf) from users where user_email='{addr}'")

def login(page, user, pw):
    page.goto(BASE + '/login.php')
    page.fill('#email', user)
    page.fill('#password', pw)
    page.click('button[type=submit]')
    page.wait_for_load_state()

def open_edit(page, who):
    page.goto(BASE + '/admin/users.php')
    row = page.locator('tr', has_text=who)
    row.locator('button[aria-label=Actions]').click()
    row.locator('button', has_text='Edit').click()
    page.wait_for_selector('#userModal[open]')

def save(page):
    page.click('#userModal .dialog-footer button[type=submit]')
    page.wait_for_load_state()

with sync_playwright() as p:
    browser = chrome(p)
    page = browser.new_context(viewport={'width': 1360, 'height': 900}).new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    login(page, 'admin@msp.test', 'AdminPass123!')

    # New user window defaults
    page.goto(BASE + '/admin/users.php')
    page.click('button:has-text("Invite user")')
    page.wait_for_selector('#userModal[open]')
    check('new user: fax-in alert on', page.is_checked('#alertReceived'))
    check('new user: sent alert on', page.is_checked('#alertSent'))
    check('new user: attach off', not page.is_checked('#alertAttach'))
    page.select_option('#userRole', 'admin')
    check('admin type hides fax-in and attach', not page.is_visible('#alertReceived') and not page.is_visible('#alertAttach') and page.is_visible('#alertSent'))
    page.click('#userModal .dialog-footer button[data-bs-dismiss=dialog]')
    page.wait_for_selector('#userModal', state='hidden')

    # Edit shows Dana's current values
    check('dana starts 110', prefs('dana@smithdental.test') == '110')
    open_edit(page, 'Dana Front')
    check('edit shows her values', page.is_checked('#alertReceived') and page.is_checked('#alertSent') and not page.is_checked('#alertAttach'))
    page.uncheck('#alertReceived')
    page.uncheck('#alertSent')
    page.screenshot(path='shots/25_user_email_alerts.png')
    save(page)
    check('turned off in the database', prefs('dana@smithdental.test') == '000', prefs('dana@smithdental.test'))
    check('audit records the change', 'new faxes off, sent results off' in sql("select log_details from audit_log where log_action='user_email_alerts_changed' order by log_id desc limit 1"))
    dana_row = page.locator('tr', has_text='Dana Front')
    check('list shows only the problem alerts left on', dana_row.locator('td').nth(4).inner_text().strip() == 'Problems', dana_row.inner_text())

    # The poller honours it
    inbound('4125551111')
    poll(); poll()
    time.sleep(1)
    check('no new-fax email while off', len(mails_to('dana@smithdental.test', '555-1111')) == 0)

    # Back on, with the PDF attached
    open_edit(page, 'Dana Front')
    check('edit shows them off', not page.is_checked('#alertReceived') and not page.is_checked('#alertSent'))
    page.check('#alertReceived')
    page.check('#alertAttach')
    page.check('#alertSent')
    save(page)
    check('turned on with PDF', prefs('dana@smithdental.test') == '111', prefs('dana@smithdental.test'))
    check('list shows both', 'PDF attached' in page.locator('tr', has_text='Dana Front').inner_text() and 'Delivered or failed' in page.locator('tr', has_text='Dana Front').inner_text())
    page.screenshot(path='shots/26_users_alerts_column.png')
    inbound('4125552222')
    poll(); poll()
    time.sleep(1)
    got = mails_to('dana@smithdental.test', '555-2222')
    check('new-fax email arrives with the PDF', len(got) == 1 and any(f and f.endswith('.pdf') for f in got[0]), got)

    # Saving other fields keeps the alerts as they are
    open_edit(page, 'Dana Front')
    page.fill('#userModal [name=user_name]', 'Dana Front Desk')
    save(page)
    check('renaming keeps alerts', prefs('dana@smithdental.test') == '111', prefs('dana@smithdental.test'))
    check('no audit entry when alerts unchanged', sql("select count(*) from audit_log where log_action='user_email_alerts_changed'") == '2')

    # Admin users: received not shown, sent editable
    open_edit(page, 'admin@msp.test')
    check('admin edit hides fax-in alert', not page.is_visible('#alertReceived') and page.is_visible('#alertSent'))
    page.uncheck('#alertSent')
    save(page)
    check('admin sent alert off', sql("select user_notify_sent from users where user_email='admin@msp.test'") == '0')

    # New user with alerts chosen up front
    page.goto(BASE + '/admin/users.php')
    page.click('button:has-text("Invite user")')
    page.wait_for_selector('#userModal[open]')
    page.fill('#userModal [name=user_name]', 'Quiet Quinn')
    page.fill('#userModal [name=user_email]', 'quinn@smithdental.test')
    page.select_option('#userClient', label='Smith Dental')
    page.uncheck('#alertReceived')
    page.check('#getInviteLink')
    save(page)
    check('new user saved with fax-in alert off', prefs('quinn@smithdental.test') == '010', prefs('quinn@smithdental.test'))

    # The user can still change their own under My account
    user = browser.new_context().new_page()
    login(user, 'dana@smithdental.test', 'ClientPass123!')
    user.goto(BASE + '/account.php')
    check('My account matches what the admin set', user.is_checked('#notify_received') and user.is_checked('#attach_pdf') and user.is_checked('#notify_sent'))

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
