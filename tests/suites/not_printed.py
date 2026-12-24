"""Faxes that came in but never printed."""
import subprocess, sys, re, requests, mailbox, email, os
from email import policy
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, mysql, sql

PDF = 'files/referral.pdf'
results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))



def poll():
    return subprocess.run(['php', f'{APP}/cron/poll.php', '-v'], capture_output=True, text=True).stdout

# What Skyetel sends when the fax machine's fax box is off: the whole fax FAILED, "Not Found", but with its pages
def inbound(frm, status='FAILED', state='FAILED', error='Not Found', pages=None):
    data = {'from': frm, 'to': '4125550101', 'status': status, 'state': state, 'error': error}
    if pages is not None:
        data['pages'] = pages
    with open(PDF, 'rb') as f:
        r = requests.post(MOCK + '/_test/inbound', data=data,
                          files={'file': ('fax.pdf', f, 'application/pdf')}, proxies={'http': None}).json()
    return r['id']

def fax(sky):
    return sql(f"select fax_id from faxes where fax_remote_id={sky}")

def mails_about(number):
    n = 0
    for _, msg in mailbox.Maildir('mail', factory=None, create=False).items():
        m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
        if number in (m['Subject'] or ''):
            n += 1
    return n

sql("UPDATE fax_numbers SET number_has_machine=1 WHERE number_digits='4125550101'")
poll()
# Start from a fax machine that was printing
ok0 = inbound('4125558800', status='SUCCESS', state='DELIVERED', error='')
poll()

# ---- The fax machine goes off: faxes still come in
a = inbound('4125558801')
log = poll()
fa = fax(a)
check('came in but not printed: received, not "Not received"', sql(f"select fax_status from faxes where fax_id={fa}") == 'received', log)
check('its PDF is downloaded', sql(f"select fax_file is not null from faxes where fax_id={fa}") == '1')
check('the usual new-fax email goes out', mails_about('(412) 555-8801') >= 1, mails_about('(412) 555-8801'))
b = inbound('4125558802')
poll()
fb = fax(b)

# ---- Faxes that really didn't come in stay Not received (the kinds on the live server)
bad = inbound('4125558803', error='Call could not complete', pages=0)
drop = inbound('4125558806', error='The call dropped prematurely', pages=1)
silent = inbound('4125558807', error='', pages=2)
poll()
fbad = fax(bad)
check('"Call could not complete", no pages: stays Not received', sql(f"select fax_status from faxes where fax_id={fbad}") == 'failed')
check('"The call dropped prematurely": stays Not received', sql(f"select fax_status from faxes where fax_id={fax(drop)}") == 'failed')
check('and nothing is downloaded for them', sql(f"select count(*) from faxes where fax_id in ({fbad},{fax(drop)}) and fax_file is not null") == '0')
check('FAILED with pages and no error (the first of the run): received', sql(f"select fax_status from faxes where fax_id={fax(silent)}") == 'received')
# A Skyetel SUCCESS whose forwarding failed is received too
succ = inbound('4125558808', status='SUCCESS', state='FAILED', error='Not Found')
poll()
check('SUCCESS but not passed on: received', sql(f"select fax_status from faxes where fax_id={fax(succ)}") == 'received')

def login(browser, email_, pw):
    pg = browser.new_context(viewport={'width': 1360, 'height': 1000}).new_page()
    pg.on('pageerror', lambda e: errors.append(str(e)))
    pg.goto(BASE + '/login.php')
    pg.fill('#email', email_)
    pg.fill('#password', pw)
    pg.click('button[type=submit]')
    pg.wait_for_load_state()
    return pg

errors = []
with sync_playwright() as p:
    browser = chrome(p)
    dana = login(browser, 'dana@smithdental.test', 'ClientPass123!')

    banner = dana.locator('.alert.theme-warning:has-text("isn\'t printing")')
    check('client dashboard: says the fax machine isn\'t printing', banner.count() == 1 and '4 faxes that came in' in banner.inner_text(), banner.all_inner_texts())
    dana.screenshot(path='shots/70_dashboard_not_printing.png')

    dana.goto(BASE + '/inbox.php?q=555-880&per_page=100')
    row = dana.locator('tr', has=dana.locator('a', has_text='(412) 555-8801'))
    check('list: shows as New', 'New' in row.inner_text(), row.inner_text())
    tip = row.locator('.badge').first.get_attribute('data-bs-title') or ''
    check('list: hover says it wasn\'t printed', "didn't print" in tip, tip)
    bad_row = dana.locator('tr', has=dana.locator('a', has_text='(412) 555-8803'))
    check('list: the real failure still says Not received', 'Not received' in bad_row.inner_text())

    dana.goto(BASE + f'/fax.php?id={fa}')
    box = dana.inner_text('.fax-help')
    check('fax page: explains it came in but didn\'t print', 'Not printed on your fax machine' in box and 'Nothing is lost' in box and 'Restart the fax box' in box, box)
    check('fax page: the fax itself is there to view', dana.locator('iframe, embed, object, img.fax-page').count() >= 1 or 'fax-viewer' in dana.content())
    check('fax page: links to the help section', dana.locator('.fax-help a[href="/help.php#not-printed"]').count() == 1)
    dana.screenshot(path='shots/71_fax_not_printed.png', full_page=True)
    dana.goto(BASE + '/help.php')
    check('help page: section for faxes that didn\'t print', 'A fax says it wasn\'t printed on your fax machine' in dana.inner_text('main'))

    # Someone limited to the other number doesn't see it
    pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
    sql(f"UPDATE users SET user_password_hash='{pw}' WHERE user_email='bill@smithdental.test'")
    bill = login(browser, 'bill@smithdental.test', 'ClientPass123!')
    check('user limited to another number: no warning', bill.locator('.alert.theme-warning:has-text("isn\'t printing")').count() == 0)

    # Admin: Needs attention names the client
    admin = login(browser, 'admin@msp.test', 'AdminPass123!')
    items = ' '.join(admin.locator('.card:has-text("Needs attention") .list-group-item').all_inner_texts())
    check('admin dashboard: names the client whose fax machine isn\'t printing', "Smith Dental's fax machine on (412) 555-0101 isn't printing: 4 incoming faxes since" in items, items)
    admin.screenshot(path='shots/72_admin_not_printing.png')

    # ---- The fax machine is back: the next fax prints, the warnings go away, the missed ones keep their note
    inbound('4125558804', status='SUCCESS', state='DELIVERED', error='')
    poll()
    dana.goto(BASE + '/')
    check('back on: client warning gone', dana.locator('.alert.theme-warning:has-text("isn\'t printing")').count() == 0)
    admin.goto(BASE + '/')
    check('back on: admin item gone', "isn't printing" not in admin.content())
    dana.goto(BASE + f'/fax.php?id={fb}')
    check('back on: missed fax still says it wasn\'t printed', 'Not printed on your fax machine' in dana.inner_text('.fax-help'))

    # ---- Faxes stored as Not received before this fix (like on the live server) are recovered by the next check
    rec = inbound('4125558809')
    poll()
    fr = fax(rec)
    f = sql(f"select fax_file from faxes where fax_id={fr}")
    if f:
        try:
            os.remove(f'{APP}/storage/{f}')
        except OSError:
            pass
    sql(f"UPDATE faxes SET fax_status='failed', fax_file=NULL, fax_file_size=NULL, fax_notified_at=NOW() WHERE fax_id={fr}")
    before_r = mails_about('(412) 555-8809')
    # The recovery pass on its own (for faxes older than the newest page Skyetel lists; recent ones are re-read anyway)
    n = subprocess.run(['php', '-r', f'require "{APP}/src/bootstrap.php"; echo recoverIncomingFaxes();'], capture_output=True, text=True).stdout.strip()
    check('recovery pass finds the stored Not received fax with pages', n == '1' and sql(f"select fax_status from faxes where fax_id={fr}") == 'received', n)
    log = poll()
    log2 = poll()
    check('and downloads its PDF', sql(f"select fax_file is not null from faxes where fax_id={fr}") == '1', log + log2)
    check('without emailing again', mails_about('(412) 555-8809') == before_r)
    check('real failures are left alone by the recovery', sql(f"select count(*) from faxes where fax_id in ({fbad},{fax(drop)}) and fax_status='failed'") == '2')

    # ---- Database update 4 (already run on the live server) still recovers SUCCESS ones
    old = inbound('4125558805', status='SUCCESS')
    poll()
    fo = fax(old)
    f = sql(f"select fax_file from faxes where fax_id={fo}")
    if f:
        try:
            os.remove(f'{APP}/storage/{f}')
        except OSError:
            pass
    sql(f"UPDATE faxes SET fax_status='failed', fax_file=NULL, fax_file_size=NULL, fax_notified_at=NOW() WHERE fax_id={fo}")
    sql(f"UPDATE faxes SET fax_notified_at=NOW() WHERE fax_id={fbad}")
    before = mails_about('(412) 555-8805')
    out = mysql(open(f'{APP}/sql/updates/0004_received_not_printed.sql').read().replace('fax_skyetel_', 'fax_remote_'))
    check('database update runs', out.returncode == 0, out.stderr)
    check('update: the not-printed fax is received again', sql(f"select fax_status from faxes where fax_id={fo}") == 'received')
    check('update: a real failure is left alone', sql(f"select fax_status from faxes where fax_id={fbad}") == 'failed')
    poll()
    check('update: its PDF is fetched on the next check', sql(f"select fax_file is not null from faxes where fax_id={fo}") == '1')
    check('update: no email flood for recovered faxes', mails_about('(412) 555-8805') == before, (before, mails_about('(412) 555-8805')))
    dana.goto(BASE + f'/fax.php?id={fo}')
    check('update: recovered fax opens with its note', 'Not printed on your fax machine' in dana.inner_text('.fax-help'))

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
