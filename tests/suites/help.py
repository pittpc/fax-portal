"""What the portal says about a fax that failed, and what to do."""
import subprocess, sys, re, requests, mailbox, email
from email import policy
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

PDF = 'files/referral.pdf'
FROM = '4125550101'
results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))



def poll():
    return subprocess.run(['php', f'{APP}/cron/poll.php', '-v'], capture_output=True, text=True).stdout

def ata(to, deliver='now', ago=0):
    with open(PDF, 'rb') as f:
        return requests.post(MOCK + '/_test/ata', data={'from': FROM, 'to': to, 'deliver': deliver, 'ago': ago},
                             files={'file': ('fax.pdf', f, 'application/pdf')}, proxies={'http': None}).json()['id']

def deliver(handoff, result='delivered'):
    requests.post(MOCK + '/_test/ata_deliver', data={'id': handoff, 'result': result}, proxies={'http': None})

def fax_id(skyetel_id):
    return sql(f"select fax_id from faxes where fax_remote_id={skyetel_id}")

smith = sql("select client_id from clients where client_name='Smith Dental'")
n0101 = sql("select number_id from fax_numbers where number_digits='4125550101'")
dana = sql("select user_id from users where user_email='dana@smithdental.test'")
sql("UPDATE settings SET setting_value = '412-555-0000' WHERE setting_key = 'cfg.support_phone'")
sql("INSERT INTO settings (setting_key, setting_value) VALUES ('cfg.support_phone', '\"412-555-0000\"') ON DUPLICATE KEY UPDATE setting_value = '\"412-555-0000\"'")

def seed(direction, status, **cols):
    base = {'fax_client_id': smith, 'fax_number_id': n0101, 'fax_direction': direction, 'fax_status': status,
            'fax_from': '4125550101' if direction == 'out' else '4125556677', 'fax_to': '4125558123' if direction == 'out' else '4125550101',
            'fax_pages': 2, 'fax_time': 'NOW() - INTERVAL 5 MINUTE', 'fax_notified_at': 'NOW()', 'fax_created_at': 'NOW()', 'fax_updated_at': 'NOW()'}
    base.update(cols)
    vals = [str(v) if isinstance(v, int) or (isinstance(v, str) and (v.startswith('NOW()') or v == 'NULL')) else "'" + v.replace("'", "''") + "'" for v in base.values()]
    sql(f"INSERT INTO faxes ({','.join(base)}) VALUES ({','.join(vals)})")
    return sql("select max(fax_id) from faxes")

poll()
# Start clean: earlier tests' faxes from the machine that weren't sent
sql("UPDATE faxes SET fax_deleted_at = NOW() WHERE fax_remote_detail LIKE 'Submitted by%' AND fax_status = 'failed'")

# ---- A fax machine fax Skyetel never sends on
lone = ata('4125558001', deliver='later', ago=20)
log = poll()
lid = fax_id(lone)
check('hand-off with no delivery after 15 minutes marked not sent', sql(f"select concat(fax_status, '/', fax_via_machine) from faxes where fax_id={lid}") == 'failed/1', log)
check('poll log says so', 'not sent on by Skyetel' in log, log)
check('its PDF fetched so it can be sent again', sql(f"select fax_file is not null from faxes where fax_id={lid}") == '1')
poll()
check('stays Not sent when Skyetel lists it again', sql(f"select fax_status from faxes where fax_id={lid}") == 'failed')

# ---- A fax from the machine whose delivery fails
h = ata('4125558002', deliver='later')
deliver(h, 'failed')
poll()
mid = sql("select fax_id from faxes where fax_to='4125558002' and fax_deleted_at is null")
check('machine delivery failure marked as from the machine', sql(f"select fax_via_machine from faxes where fax_id={mid}") == '1')

# ---- A not-sent fax that Skyetel delivers late after all
late = ata('4125558003', deliver='later', ago=20)
poll()
deliver(late)
poll()
check('late delivery replaces Not sent', sql("select group_concat(fax_status) from faxes where fax_to='4125558003' and fax_deleted_at is null") == 'delivered')

# ---- Portal sends with each kind of failure (no stored copy, so Send again isn't offered)
cases = {
    'busy': ('USER_BUSY', 'busy every time we tried', 'call them to check their fax line'),
    'noanswer': ('NO_ANSWER', 'Nothing answered', 'high-pitched tones'),
    'number': ('UNALLOCATED_NUMBER', "isn't a working number", 'Check the fax number with the recipient'),
    'rejected': ('CALL_REJECTED', 'refused the call', 'accept faxes from'),
    'dropped': ('The call dropped prematurely', 'dropped before the whole fax', 'usually a one-off'),
    'pages': ('Far end cannot receive at the resolution of the image', "pages didn't get through", 'second try'),
    'network': ('NORMAL_TEMPORARY_FAILURE', 'phone network problem', 'Wait a few minutes'),
    'unknown': ('Something odd 42', 'The reason given: "Something odd 42"', 'call Example IT at 412-555-0000'),
    'lost': ('Skyetel never reported on this fax. Check it in the Skyetel portal before sending it again.', 'never heard back', 'so they don\'t get it twice'),
}
ids = {k: seed('out', 'failed', fax_sent_by_user_id=int(dana), fax_remote_error=v[0]) for k, v in cases.items()}
retry = seed('out', 'sending', fax_sent_by_user_id=int(dana), fax_remote_error='Busy', fax_remote_retries_left=2, fax_remote_state='RETRY', fax_remote_id=9900001)
slow = seed('out', 'sending', fax_sent_by_user_id=int(dana), fax_remote_state='SCHEDULED', fax_time='NOW() - INTERVAL 45 MINUTE', fax_remote_id=9900002)
notrec = seed('in', 'failed', fax_remote_error='Timed out', fax_remote_id=9900003)
nopages = seed('in', 'received', fax_download_attempts=10, fax_download_error='HTTP 404', fax_remote_id=9900004)

# ---- Email for a failed portal send
mailed = seed('out', 'failed', fax_sent_by_user_id=int(dana), fax_remote_error='USER_BUSY', fax_notified_at='NULL', fax_to='4125558200', fax_remote_id=9900005)
poll()
body = ''
for _, msg in mailbox.Maildir('mail', factory=None, create=False).items():
    m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
    if 'dana@smithdental.test' in (m['To'] or '') and '(412) 555-8200' in (m['Subject'] or ''):
        body = m.get_body(('html',)).get_content()
check('failed-send email explains it', 'busy every time we tried' in body and 'What to do' in body and '<ol' in body, body[:400])
check('failed-send email has no raw error code', 'USER_BUSY' not in body)

def help_box(page):
    return page.inner_text('.fax-help') if page.locator('.fax-help').count() else ''

with sync_playwright() as p:
    browser = chrome(p)
    errors = []
    def login(email_, pw):
        ctx = browser.new_context(viewport={'width': 1360, 'height': 1000})
        pg = ctx.new_page()
        pg.on('pageerror', lambda e: errors.append(str(e)))
        pg.goto(BASE + '/login.php')
        pg.fill('#email', email_)
        pg.fill('#password', pw)
        pg.click('button[type=submit]')
        pg.wait_for_load_state()
        return pg

    page = login('dana@smithdental.test', 'ClientPass123!')

    # Dashboard banner for the machine fax that wasn't sent
    check('dashboard warns the fax from the machine wasn\'t sent', "A fax from your fax machine wasn't sent." in page.content() and '(412) 555-8001' in page.inner_text('.alert-danger'), page.inner_text('main')[:300])
    page.screenshot(path='shots/50_dashboard_unsent.png')

    # Sent list: label, sender and hover text
    page.goto(BASE + '/inbox.php?box=sent&q=555-80&per_page=100')
    row = page.locator('tr', has=page.locator('a', has_text='(412) 555-8001'))
    check('list says Not sent', 'Not sent' in row.inner_text(), row.inner_text())
    check('list says sent by Fax machine', 'Fax machine' in row.inner_text())
    check('hover text in plain words', 'never sent it on' in (row.locator('.badge').get_attribute('data-bs-title') or ''))
    check('Send again offered in the list', row.locator('button[title], button:has(.bi-arrow-repeat)').count() >= 1)
    page.screenshot(path='shots/51_sent_not_sent.png')

    # Fax page help box
    page.goto(BASE + f'/fax.php?id={lid}')
    box = help_box(page)
    check('not sent: says it was never sent', 'This fax was never sent' in box and 'printed a confirmation' in box, box)
    check('not sent: first step is Send again from the copy', 'uses the copy from your fax machine' in box)
    check('not sent: says restarting won\'t help', "won't help with this one" in box)
    check('not sent: support phone from Settings', '412-555-0000' in box)
    check('not sent: links to help', page.locator('.fax-help a[href="/help.php"]').count() == 1)
    check('client doesn\'t see Skyetel\'s raw text', 'Skyetel said' not in box)
    page.screenshot(path='shots/52_fax_not_sent.png', full_page=True)

    # Send it again from the portal: the original points to the new one, and the warning goes away
    page.once('dialog', lambda d: d.accept())
    with page.expect_navigation():
        page.click('button:has-text("Send again")')
    new_id = re.search(r'id=(\d+)', page.url).group(1)
    check('sent again from the portal', new_id != lid and sql(f"select fax_sent_by_user_id from faxes where fax_id={new_id}") == dana)
    check('original linked to the new fax', sql(f"select fax_resent_fax_id from faxes where fax_id={lid}") == new_id)
    page.goto(BASE + f'/fax.php?id={lid}')
    check('original now says Sent again with a link', 'Sent again' in help_box(page) and page.locator(f'.fax-help a[href="/fax.php?id={new_id}"]').count() == 1)
    page.goto(BASE + '/')
    check('dashboard warning gone after sending again', "wasn't sent" not in page.content())

    # Machine delivery failure
    page.goto(BASE + f'/fax.php?id={mid}')
    box = help_box(page)
    check('machine failure: explains the machine can\'t tell', "can't tell when this happens" in box and 'No fax machine answered' not in box and 'Nothing answered' in box, box)
    check('machine failure: sent by Fax machine', 'Fax machine' in page.inner_text('.fax-details'))

    # Each kind of portal failure
    for k, (err, what, step) in cases.items():
        page.goto(BASE + f'/fax.php?id={ids[k]}')
        box = help_box(page)
        check(f'{k}: explained', what in box and step in box, box)
        check(f'{k}: no stored copy, so points to Send a fax', 'Send again** button' not in box and ('Send a fax' in box or k == 'number'))
    page.goto(BASE + f'/fax.php?id={retry}')
    check('retrying: says Skyetel tries again', 'Trying again' in help_box(page) and '2 more times' in help_box(page) and 'line was busy' in help_box(page), help_box(page))
    page.goto(BASE + f'/fax.php?id={slow}')
    check('slow: taking longer than usual', 'Taking longer than usual' in help_box(page) and "Don't send it again yet" in help_box(page), help_box(page))
    page.goto(BASE + f'/fax.php?id={notrec}')
    check('not received: ask them to send again', "A fax didn't come through" in help_box(page) and '(412) 555-6677' in help_box(page))
    page.goto(BASE + f'/fax.php?id={nopages}')
    check('pages not fetched: contact support', "The pages couldn't be fetched" in help_box(page) and '412-555-0000' in help_box(page))
    page.goto(BASE + f'/fax.php?id={ids["busy"]}')
    page.screenshot(path='shots/53_fax_busy.png', full_page=True)

    # Help page
    page.goto(BASE + '/help.php')
    text = page.inner_text('main')
    check('help page: fax machine troubleshooting', 'Restart the fax box' in text and '14,400' in text and 'splitter' in text, text[:200])
    check('help page: lists her fax numbers', '(412) 555-0101' in text and '(412) 555-0102' in text)
    check('help page: support contact', '412-555-0000' in text)
    check('help in the user menu', page.locator('.dropdown-menu a[href="/help.php"]').count() == 1)
    page.screenshot(path='shots/54_help.png', full_page=True)

    # Admin: raw Skyetel text, and the dashboard item
    admin = login('admin@msp.test', 'AdminPass123!')
    admin.goto(BASE + f'/fax.php?id={ids["busy"]}')
    check('admin sees Skyetel\'s own words', 'Skyetel said: USER_BUSY' in help_box(admin))
    sql(f"UPDATE faxes SET fax_resent_fax_id = NULL WHERE fax_id = {lid}")
    admin.goto(BASE + '/')
    items = ' '.join(admin.locator('.card:has-text("Needs attention") .list-group-item').all_inner_texts())
    n = int(sql("select count(*) from faxes where fax_remote_detail like 'Submitted by%' and fax_status='failed' and fax_resent_fax_id is null and fax_deleted_at is null and fax_client_id is not null"))
    check(f'admin dashboard flags {n} machine fax not sent', f"{n} fax{'' if n == 1 else 'es'} from fax machines {'wasn' if n == 1 else 'weren'}'t sent on by Skyetel" in items, items)

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
