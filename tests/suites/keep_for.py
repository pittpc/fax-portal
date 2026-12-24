"""Removing documents after the keep-for period."""
import subprocess, sys, shutil, time, datetime, mailbox, email, re
from email import policy
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, set_config, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def poll():
    return subprocess.run(['php', APP + '/cron/poll.php', '-v'], capture_output=True, text=True).stdout

def set_retention(days):
    set_config('retention_days', days)

def fmt(d):
    return d.strftime('%b ') + str(d.day) + d.strftime(', %Y')

def login(page):
    page.goto(BASE + '/login.php')
    page.fill('#email', 'dana@smithdental.test')
    page.fill('#password', 'ClientPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()

def tooltip_for(page, locator):
    locator.hover()
    page.wait_for_selector('.tooltip.show')
    text = page.inner_text('.tooltip.show')
    page.mouse.move(0, 0)
    page.wait_for_timeout(300)
    return text

set_retention(30)
try:
    smith = sql("select client_id from clients where client_name='Smith Dental'")
    n0101 = sql("select number_id from fax_numbers where number_digits='4125550101'")
    src = sql("select fax_file from faxes where fax_file is not null limit 1")
    for name in ['ret_new', 'ret_soon', 'ret_old']:
        shutil.copy(f'{APP}/storage/{src}', f'{APP}/storage/faxes/{name}.pdf')
    sql(f"""INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_pages,fax_file,fax_file_size,fax_time,fax_read_at,fax_notified_at,fax_created_at,fax_updated_at) VALUES
        ({smith},{n0101},'in','received','4125553001','4125550101',3,'faxes/ret_new.pdf',1000,NOW(),NOW(),NOW(),NOW(),NOW()),
        ({smith},{n0101},'in','received','4125553002','4125550101',3,'faxes/ret_soon.pdf',1000,NOW() - INTERVAL 25 DAY,NOW(),NOW(),NOW(),NOW()),
        ({smith},{n0101},'in','received','4125553003','4125550101',3,'faxes/ret_old.pdf',1000,NOW() - INTERVAL 40 DAY,NOW(),NOW(),NOW(),NOW())""")
    ids = dict(r.split('\t') for r in sql("select fax_from, fax_id from faxes where fax_from like '41255530%'").splitlines())
    now = datetime.datetime.now()

    # Daily cleanup removes the 40-day-old document only
    sql("DELETE FROM settings WHERE setting_key='housekeeping_date'")
    out = poll()
    check('cleanup removed one document', '1 PDFs removed' in out, out)
    check('old one purged, file gone', sql(f"select fax_file is null and fax_purged_at is not null from faxes where fax_id={ids['4125553003']}") == '1'
          and not __import__('os').path.exists(f'{APP}/storage/faxes/ret_old.pdf'))
    check('newer ones kept', sql(f"select count(*) from faxes where fax_id in ({ids['4125553001']},{ids['4125553002']}) and fax_file is not null") == '2')

    with sync_playwright() as p:
        browser = chrome(p)
        page = browser.new_context(viewport={'width': 1360, 'height': 900}).new_page()
        errors = []
        page.on('pageerror', lambda e: errors.append(str(e)))
        login(page)

        for box in ['', '?box=sent', '?box=all']:
            page.goto(BASE + '/inbox.php' + box)
            check(f'notice on list {box or "received"}', 'Faxes are kept here for 30 days' in page.content())
        page.goto(BASE + '/inbox.php?per_page=100')
        page.screenshot(path='shots/28_retention_list.png')

        soon_row = page.locator('tr', has_text='(412) 555-3002')
        check('due-soon row has hourglass', soon_row.locator('.bi-hourglass-split').count() == 1)
        tip = tooltip_for(page, soon_row.locator('.bi-hourglass-split'))
        check('hourglass says when', fmt(now - datetime.timedelta(days=25) + datetime.timedelta(days=30)) in tip and 'Download it' in tip, tip)
        new_row = page.locator('tr', has_text='(412) 555-3001')
        check('new row has no hourglass', new_row.locator('.bi-hourglass-split').count() == 0)
        old_row = page.locator('tr', has_text='(412) 555-3003')
        check('removed row has no download button', old_row.locator('.bi-download').count() == 0)
        tip = tooltip_for(page, old_row.locator('.bi-file-earmark-x'))
        check('removed row explains', 'Document removed on ' + fmt(now) in tip and 'kept 30 days' in tip, tip)

        page.goto(BASE + f"/fax.php?id={ids['4125553001']}")
        check('fax page: kept until date', 'Kept until' in page.content() and fmt(now + datetime.timedelta(days=30)) in page.content())
        page.goto(BASE + f"/fax.php?id={ids['4125553002']}")
        check('fax page: due soon is highlighted', page.locator('dd.text-warning-emphasis .bi-hourglass-split').count() == 1)
        page.screenshot(path='shots/29_retention_fax.png')
        page.goto(BASE + f"/fax.php?id={ids['4125553003']}")
        check('fax page: removed explains', 'The document was removed on ' + fmt(now) in page.content() and 'kept here for 30 days' in page.content())

        page.goto(BASE + '/send.php')
        check('send page mentions it', 'Sent faxes are kept here for 30 days' in page.content())

        # The new-fax email carries the date
        subprocess.run(['curl', '-s', MOCK + '/_test/inbound', '--form-string', 'to=4125550101', '--form-string', 'from=4125554321',
                        '-F', 'file=@files/inbound.pdf;type=application/pdf'], capture_output=True)
        poll(); poll()
        time.sleep(1)
        body = ''
        for _, msg in mailbox.Maildir('mail', factory=None, create=False).items():
            m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
            if 'dana@' in (m['To'] or '') and '555-4321' in (m['Subject'] or ''):
                body = m.get_body(('html',)).get_content()
        check('new-fax email says how long it is kept', 'kept in the portal until ' + fmt(now + datetime.timedelta(days=30)) in body, body[-400:])

        # Retention off: nothing shows
        set_retention(0)
        page.goto(BASE + '/inbox.php')
        check('no notice when retention is off', 'Faxes are kept here' not in page.content())
        check('no hourglass when retention is off', page.locator('.bi-hourglass-split').count() == 0)
        page.goto(BASE + f"/fax.php?id={ids['4125553002']}")
        check('no kept-until when retention is off', 'Kept until' not in page.content())
        page.goto(BASE + '/send.php')
        check('send page quiet when off', 'are kept here' not in page.content())

        check('no JS errors', not errors, errors)
        browser.close()
finally:
    set_retention(0)

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
