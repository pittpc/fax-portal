"""Sending a fax again."""
import subprocess, sys, json, time
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def poll():
    return subprocess.run(['php', APP + '/cron/poll.php', '-v'], capture_output=True, text=True).stdout

def mock_faxes():
    return json.loads(subprocess.run(['curl', '-s', MOCK + '/_test/state'], capture_output=True, text=True).stdout)['faxes']

smith = sql("select client_id from clients where client_name='Smith Dental'")
n0101 = sql("select number_id from fax_numbers where number_digits='4125550101'")

# A fax sent from the office fax machine (straight to Skyetel, not through the portal) that fails
out = subprocess.run(['curl', '-s', MOCK + '/v1/vfaxes', '-H', 'X-AUTH-SID: x', '-H', 'X-AUTH-SECRET: y',
                      '--form-string', 'src_route=14125550101', '--form-string', 'dst_route=14125558080',
                      '-F', 'file=@files/referral.pdf;type=application/pdf'], capture_output=True, text=True).stdout
machine_sid = mock_faxes()[-1]['id']
subprocess.run(['curl', '-s', MOCK + '/_test/advance', '--form-string', f'id={machine_sid}', '--form-string', 'result=failed'], capture_output=True)
poll(); poll()
machine = sql(f"select fax_id from faxes where fax_remote_id={machine_sid}")
check('machine fax imported as sent outside the portal', sql(f"select concat(fax_direction, fax_status, fax_sent_by_user_id is null) from faxes where fax_id={machine}") == 'outfailed1')
check('its PDF was downloaded so it can be resent', sql(f"select fax_file is not null from faxes where fax_id={machine}") == '1')

# Faxes that can't be resent, one per reason
sql(f"""INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_pages,fax_time,fax_notified_at,fax_created_at,fax_updated_at,fax_purged_at,fax_remote_id,fax_download_attempts) VALUES
    ({smith},{n0101},'out','failed','4125550101','4125557001',2,NOW() - INTERVAL 40 DAY,NOW(),NOW(),NOW(),NOW(),900001,0),
    ({smith},{n0101},'out','failed','4125550101','4125557002',2,NOW(),NOW(),NOW(),NOW(),NULL,900002,10),
    ({smith},{n0101},'out','failed','4125550101','4125557003',2,NOW(),NOW(),NOW(),NOW(),NULL,900003,0)""")
ids = dict(r.split('\t') for r in sql("select fax_to, fax_id from faxes where fax_to like '412555700%'").splitlines())
blocked = {'4125557001': 'removed on', '4125557002': 'No copy of this fax', '4125557003': 'Still getting a copy'}

with sync_playwright() as p:
    browser = chrome(p)
    page = browser.new_context(viewport={'width': 1360, 'height': 900}).new_page()
    page.on('dialog', lambda d: d.accept())
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.goto(BASE + '/login.php')
    page.fill('#email', 'dana@smithdental.test')
    page.fill('#password', 'ClientPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()

    # List: failed rows get the button, others don't
    page.goto(BASE + '/inbox.php?box=sent')
    machine_row = page.locator('tr', has_text='(412) 555-8080')
    check('list: machine fax shows Outside the portal', 'Outside the portal' in machine_row.inner_text())
    check('list: failed row has Send again', machine_row.locator('button[title="Send again"]').count() == 1)
    delivered_row = page.locator('tr', has_text='(412) 555-4444')
    check('list: delivered row has no Send again', delivered_row.locator('button[title="Send again"]').count() == 0)
    for to in blocked:
        row = page.locator('tr', has_text='(412) 555-' + to[6:])
        check(f'list: no button when it can\'t be resent ({to})', row.locator('button[title="Send again"]').count() == 0)
    page.screenshot(path='shots/30_sent_list_resend.png')

    before = len(mock_faxes())
    machine_row.locator('button[title="Send again"]').click()
    page.wait_for_load_state()
    new_id = sql("select max(fax_id) from faxes where fax_direction='out'")
    check('resend from list lands on the new fax', page.url.endswith(f'/fax.php?id={new_id}'), page.url)
    check('resent by Dana from the same number', sql(f"select concat(fax_to, '/', fax_from, '/', fax_sent_by_user_id is not null) from faxes where fax_id={new_id}") == '4125558080/4125550101/1')
    sent = mock_faxes()
    check('Skyetel got the resend', len(sent) == before + 1 and sent[-1]['dst_route'] == '14125558080' and sent[-1]['fax_pages'] == 2, sent[-1])

    # Fax page: each blocked fax shows a disabled button that explains why
    for to, reason in blocked.items():
        page.goto(BASE + f'/fax.php?id={ids[to]}')
        btn = page.locator('button:has-text("Send again")')
        check(f'page: Send again disabled ({to})', btn.count() == 1 and btn.is_disabled())
        wrapper = page.locator('span[data-bs-toggle="tooltip"]', has=btn)
        wrapper.hover()
        page.wait_for_selector('.tooltip.show')
        tip = page.inner_text('.tooltip.show')
        check(f'page: hover says why ({reason})', reason in tip, tip)
        if to == '4125557002':
            page.screenshot(path='shots/31_resend_disabled.png')
        page.mouse.move(0, 0)
        page.wait_for_timeout(300)
        # and the server refuses even if the button is bypassed
        count = sql("select count(*) from faxes")
        page.request.post(BASE + '/fax.php', form={'csrf': page.input_value('input[name=csrf]'), 'id': ids[to], 'action': 'resend'})
        check(f'server refuses resend ({to})', sql("select count(*) from faxes") == count)

    page.goto(BASE + f"/fax.php?id={ids['4125557002']}")
    check('page: viewer explains missing copy', "can't be opened or sent again" in page.content())
    page.goto(BASE + f"/fax.php?id={ids['4125557003']}")
    check('page: viewer says it is fetching', 'Getting a copy of this fax from the fax service' in page.content())

    # Received faxes: no Send again (Reply and Forward instead)
    subprocess.run(['curl', '-s', MOCK + '/_test/inbound', '--form-string', 'to=4125550101', '--form-string', 'from=4125556543',
                    '-F', 'file=@files/inbound.pdf;type=application/pdf'], capture_output=True)
    poll(); poll()
    rec = sql(f"select max(fax_id) from faxes where fax_direction='in' and fax_client_id={smith} and fax_deleted_at is null and fax_file is not null")
    page.goto(BASE + f'/fax.php?id={rec}')
    check('received fax: no Send again', page.locator('button:has-text("Send again")').count() == 0 and page.locator('text=Forward').count() >= 1)

    # Machine fax detail: enabled
    page.goto(BASE + f'/fax.php?id={machine}')
    check('machine fax page: Send again enabled', page.locator('button:has-text("Send again")').is_enabled())

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
