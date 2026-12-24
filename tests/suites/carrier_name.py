"""Clients never see who carries the faxes."""
import subprocess, sys, re, json, mailbox, email
from email import policy
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

STATE = 'skyetel/state.json'
results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def mentions(text):
    return [m.group(0) for m in re.finditer(r'.{0,60}skyetel.{0,60}', text, re.I | re.S)]

smith = sql("select client_id from clients where client_name='Smith Dental'")
pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
sql(f"UPDATE users SET user_password_hash='{pw}' WHERE user_email='bill@smithdental.test'")

with sync_playwright() as p:
    browser = chrome(p)

    def login(email_, pw_):
        pg = browser.new_context(viewport={'width': 1360, 'height': 900}).new_page()
        pg.goto(BASE + '/login.php')
        pg.fill('#email', email_)
        pg.fill('#password', pw_)
        pg.click('button[type=submit]')
        pg.wait_for_load_state()
        return pg

    for who in ['dana@smithdental.test', 'bill@smithdental.test']:
        page = login(who, 'ClientPass123!')
        seen = []
        pages = ['/', '/inbox.php?per_page=100', '/inbox.php?box=sent&per_page=100', '/inbox.php?box=all&per_page=100', '/help.php', '/account.php', '/send.php', '/assets/app.js', '/assets/app.css']
        for path in pages:
            r = page.request.get(BASE + path)
            seen += [(path, m) for m in mentions(r.text())]
        # Every fax they can open, including each kind of problem (hover text and help boxes)
        ids = sql(f"select fax_id from faxes where fax_client_id={smith} and fax_deleted_at is null" + (" and fax_number_id=(select number_id from fax_numbers where number_digits='4125550102')" if who.startswith('bill') else '')).split()
        for fid in ids:
            r = page.request.get(BASE + f'/fax.php?id={fid}')
            seen += [(f'/fax.php?id={fid}', m) for m in mentions(r.text())]
        check(f'{who}: no mention of Skyetel on {len(pages) + len(ids)} pages', not seen, seen[:5])

    # A send the carrier turns down: its error is reworded for the client
    dana = login('dana@smithdental.test', 'ClientPass123!')
    fid = sql(f"select f.fax_id from faxes f join fax_numbers n on n.number_id=f.fax_number_id where f.fax_client_id={smith} and f.fax_direction='out' and f.fax_sent_by_user_id is not null and f.fax_file is not null and f.fax_deleted_at is null and n.number_digits='4125550101' order by f.fax_id desc limit 1")
    state = json.load(open(STATE))
    saved = state['numbers']
    state['numbers'] = [n for n in saved if not n['number'].endswith('4125550101')]
    json.dump(state, open(STATE, 'w'))
    try:
        dana.goto(BASE + f'/fax.php?id={fid}')
        dana.evaluate('window.confirm = () => true')  # answering the real one now and then fails while the document's viewer loads
        with dana.expect_navigation():
            dana.click('button:has-text("Send again")')
        flash = dana.inner_text('.alert.theme-danger') if dana.locator('.alert.theme-danger').count() else ''
        check('turned-down send: error shown', "couldn't be sent" in flash, flash)
        check('turned-down send: carrier not named', not mentions(dana.content()), mentions(dana.content()))
        check('turned-down send: still says why', 'fax service inventory' in flash, flash)
        failed = re.search(r'id=(\d+)', dana.url).group(1)
        check('stored error keeps Skyetel\'s words for admins', 'Skyetel' in sql(f"select fax_remote_error from faxes where fax_id={failed}"))
        # Pages shown again after it failed
        dana.goto(BASE + f'/fax.php?id={failed}')
        dana.goto(BASE + '/inbox.php?box=sent')
        check('failed send page and list: carrier not named', not mentions(dana.content()))
    finally:
        state = json.load(open(STATE))
        state['numbers'] = saved
        json.dump(state, open(STATE, 'w'))

    # Emails to client users
    bad = []
    for _, msg in mailbox.Maildir('mail', factory=None, create=False).items():
        m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
        if 'msp.test' in (m['To'] or ''):
            continue
        text = (m['Subject'] or '') + ' ' + ' '.join(part.get_content() for part in m.walk() if part.get_content_type() in ('text/html', 'text/plain'))
        bad += mentions(text)
    check('emails to clients: no mention of Skyetel', not bad, bad[:3])

    # Admins still see it where it helps them
    admin = login('admin@msp.test', 'AdminPass123!')
    admin.goto(BASE + f'/fax.php?id={failed}')
    check('admin fax page: Skyetel box and its words', 'Skyetel said:' in admin.content() and admin.locator('.card-header:has-text("Skyetel")').count() == 1)
    admin.goto(BASE + '/admin/numbers.php')
    admin.click('button:has-text("Add a number")')
    admin.wait_for_selector('#providerNumber option[value="n0"]', state='attached')
    check('admin numbers page still loads numbers from Skyetel', admin.locator('#providerNumber option').count() > 2)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
