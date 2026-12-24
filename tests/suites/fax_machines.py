"""Faxes sent from a fax machine, and their hand-off records."""
import subprocess, sys, re, requests
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

PDF = 'files/referral.pdf'
FROM = '4125550101'   # Smith Dental, Front office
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

def shown(to):
    return sql(f"select fax_status from faxes where fax_to='{to}' and fax_deleted_at is null order by fax_id").split()

def hidden(to):
    return int(sql(f"select count(*) from faxes where fax_to='{to}' and fax_deleted_at is not null"))

portal_before = sql("select count(*) from faxes where fax_sent_by_user_id is not null and fax_deleted_at is null")
poll()

# 1. The machine hands the fax over: shown as Queued until the delivery record arrives
h = ata('4125557101', deliver='later')
poll()
check('hand-off alone shows as one queued fax', shown('4125557101') == ['sending'], shown('4125557101'))
deliver(h)
log = poll()
check('delivery arrives: one row, delivered', shown('4125557101') == ['delivered'], shown('4125557101'))
check('hand-off hidden', hidden('4125557101') == 1)
check('poll log says so', 'fax machine hand-off merged' in log, log)

# 2. Both records already there at the next check (the usual case)
ata('4125557102')
poll()
check('both at once: one delivered row', shown('4125557102') == ['delivered'] and hidden('4125557102') == 1, shown('4125557102'))

# 3. Same document to the same number twice: two faxes, two rows
ata('4125557104')
ata('4125557104')
poll()
check('sent twice: two delivered rows', shown('4125557104') == ['delivered', 'delivered'] and hidden('4125557104') == 2, shown('4125557104'))

# 4. Delivery fails: one failed row with the reason
h = ata('4125557106', deliver='later')
deliver(h, 'failed')
poll()
check('failed delivery: one failed row', shown('4125557106') == ['failed'], shown('4125557106'))
check('failure reason kept', sql("select fax_remote_error from faxes where fax_to='4125557106' and fax_deleted_at is null") == 'NO_ANSWER')

# 5. Skyetel never sends it on: stays listed, as Not sent once 15 minutes have passed
lone = ata('4125557103', deliver='later', ago=90)
waiting = ata('4125557107', deliver='later')
poll()
check('never delivered: still listed, now as not sent', shown('4125557103') == ['failed'])
check('just handed over: still queued', shown('4125557107') == ['sending'])

# 6. Earlier faxes from before this change (like the ones on the live server) get cleaned up too
sql("UPDATE faxes SET fax_deleted_at = NULL WHERE fax_to IN ('4125557101', '4125557102')")
check('old duplicates back for the test', len(shown('4125557101')) == 2)
log = poll()
check('cleaned up on the next check', shown('4125557101') == ['delivered'] and shown('4125557102') == ['delivered'], log)

# 7. Hidden hand-offs aren't looked up at Skyetel again; the real stuck one still is
hidden_ids = sql("select fax_remote_id from faxes where fax_remote_detail like 'Submitted by%' and fax_deleted_at is not null").split()
sql("UPDATE faxes SET fax_updated_at = NOW() - INTERVAL 1 HOUR WHERE fax_status = 'sending'")
sql(f"UPDATE faxes SET fax_updated_at = NOW() - INTERVAL 2 HOUR WHERE fax_remote_id IN ({','.join(hidden_ids)}, {waiting})")
due = subprocess.run(['php', '-r', f'require "{APP}/src/bootstrap.php"; echo implode(" ", array_column(faxesToRecheck("skyetel", 100), "fax_remote_id"));'], capture_output=True, text=True).stdout.split()
check('hidden hand-offs not looked up again', not set(due) & set(hidden_ids), (due, hidden_ids))
check('one still waiting is looked up first', due[:1] == [str(waiting)], due)

check('faxes sent from the portal untouched', sql("select count(*) from faxes where fax_sent_by_user_id is not null and fax_deleted_at is null") == portal_before)

# 8. The lists and the dashboard
sql("""INSERT INTO faxes (fax_client_id, fax_number_id, fax_direction, fax_status, fax_from, fax_to, fax_pages, fax_time, fax_created_at, fax_updated_at)
    SELECT number_client_id, number_id, 'out', 'sending', number_digits, '4125557979', 1, NOW() - INTERVAL 2 HOUR, NOW(), NOW() FROM fax_numbers ORDER BY number_id LIMIT 1""")
stuck = int(sql("select count(*) from faxes where fax_direction='out' and fax_status='sending' and fax_deleted_at is null and fax_client_id is not null and fax_time < NOW() - INTERVAL 1 HOUR"))
with sync_playwright() as p:
    browser = chrome(p)
    page = browser.new_page(viewport={'width': 1360, 'height': 1000})
    page.goto(BASE + '/login.php')
    page.fill('#email', 'admin@pittpc.test')
    page.fill('#password', 'AdminPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()
    items = ' '.join(page.locator('.card:has-text("Needs attention") .list-group-item').all_inner_texts())
    want = f"{stuck} fax{' has' if stuck == 1 else 'es have'} been sending for over an hour"
    check(f'dashboard counts only the {stuck} really stuck', want in items, items)
    page.goto(BASE + '/inbox.php?box=sent&q=555-71&per_page=100')
    rows = page.locator('table.fax-table tbody tr').all_inner_texts()
    check('Sent list: one row per fax', len(rows) == 7, rows)
    page.screenshot(path='shots/46_sent_ata.png', full_page=True)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
