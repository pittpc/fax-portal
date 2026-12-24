"""The admin debug page of a fax."""
import subprocess, sys, re, json, requests
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

PDF = 'files/referral.pdf'
results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))



def poll():
    return subprocess.run(['php', f'{APP}/cron/poll.php', '-v'], capture_output=True, text=True).stdout

def ata(to, deliver='now', ago=0):
    with open(PDF, 'rb') as f:
        return requests.post(MOCK + '/_test/ata', data={'from': '4125550101', 'to': to, 'deliver': deliver, 'ago': ago},
                             files={'file': ('fax.pdf', f, 'application/pdf')}, proxies={'http': None}).json()['id']

# A fax machine fax that went through, one Skyetel never sent on, and a portal fax still sending
h = ata('4125559001')
lone = ata('4125559002', deliver='later', ago=20)
poll()
delivery = sql("select fax_id from faxes where fax_to='4125559001' and fax_deleted_at is null")
handoff = sql(f"select fax_id from faxes where fax_remote_id={h}")
notsent = sql(f"select fax_id from faxes where fax_remote_id={lone}")
portal = sql("select fax_id from faxes where fax_sent_by_user_id is not null and fax_status='sending' and fax_remote_id is not null order by fax_id desc limit 1")
portal_sky = sql(f"select fax_remote_id from faxes where fax_id={portal}")
received = sql("select fax_id from faxes where fax_direction='in' and fax_status='received' and fax_file is not null and fax_remote_id is not null order by fax_id desc limit 1")

def card(page, title):
    return page.locator('.card', has=page.locator('.card-header', has_text=title))

with sync_playwright() as p:
    browser = chrome(p)
    ctx = browser.new_context(viewport={'width': 1360, 'height': 1100}, permissions=['clipboard-read', 'clipboard-write'])
    page = ctx.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.goto(BASE + '/login.php')
    page.fill('#email', 'admin@msp.test')
    page.fill('#password', 'AdminPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()

    # From the fax page
    page.goto(BASE + f'/fax.php?id={delivery}')
    page.click('.card-header a:has-text("Debug view")')
    page.wait_for_load_state()
    check('Debug view link opens the page', page.url.endswith(f'/admin/fax_debug.php?id={delivery}') and f'Debug: fax #{delivery}' in page.inner_text('h1'))
    reading = card(page, 'How the portal reads it').inner_text()
    check('reads it as from the fax machine', 'Fax machine' in reading and 'Delivered' in reading, reading)
    rel = card(page, 'Related faxes').inner_text()
    check('shows the hidden hand-off it was paired with', f'hand-off: fax #{handoff}' in rel and 'hidden' in rel, rel)
    live = card(page, "Skyetel's record, live").inner_text()
    check('live Skyetel record shown', f'"id": {h + 1}' in live and 'DELIVERED' in live, live[:300])
    check('matches what is stored', "Matches what's stored here" in live)
    check('stored row shown', f'"fax_id": {delivery}' in card(page, 'Stored here').inner_text())
    page.screenshot(path='shots/60_debug_delivery.png', full_page=True)

    # Copy
    page.click('[data-copy="#liveJson"]')
    page.wait_for_timeout(300)
    copied = page.evaluate('navigator.clipboard.readText()')
    check('Copy puts the JSON on the clipboard', json.loads(copied)['id'] == h + 1, copied[:80])

    # The hidden hand-off
    page.click(f'a[href="/admin/fax_debug.php?id={handoff}"]')
    page.wait_for_load_state()
    check('hidden hand-off opens, and says why it is hidden', 'a fax machine hand-off, shown through its delivery record' in page.inner_text('.alert.theme-secondary'))
    check('no Back to the fax link for a hidden fax', page.locator('a:has-text("Back to the fax")').count() == 0)
    check('points to its delivery', f'delivery record: fax #{delivery}' in card(page, 'Related faxes').inner_text())
    check('raw hand-off detail visible', 'Submitted by Faxback ATA' in card(page, "Skyetel's record, live").inner_text())
    check('record type explained', 'Fax machine hand-off' in card(page, 'How the portal reads it').inner_text())

    # Not sent: our status differs from Skyetel's on purpose, and it says so
    page.goto(BASE + f'/admin/fax_debug.php?id={notsent}')
    live = card(page, "Skyetel's record, live").inner_text()
    check('not sent: difference explained', 'failed' in live and 'sending' in live and 'Expected: marked Not sent here after 15 minutes' in live, live[:400])
    page.screenshot(path='shots/61_debug_not_sent.png', full_page=True)

    # Skyetel moves on before the next check: the page shows the difference, and Check now syncs it
    requests.post(MOCK + '/_test/advance', data={'id': portal_sky, 'result': 'delivered'}, proxies={'http': None})
    page.goto(BASE + f'/admin/fax_debug.php?id={portal}')
    live = card(page, "Skyetel's record, live").inner_text()
    check('shows Skyetel moved on', 'Different from what' in live and 'delivered' in live, live[:300])
    page.click('button:has-text("Check with Skyetel now")')
    page.wait_for_load_state()
    check('Check with Skyetel now updates it', 'Checked with Skyetel: updated' in page.inner_text('.alert.theme-success') and sql(f"select fax_status from faxes where fax_id={portal}") == 'delivered')
    check('now matches', "Matches what's stored here" in card(page, "Skyetel's record, live").inner_text())
    check('check recorded in the timeline', 'fax_debug_recheck' in card(page, 'Timeline').inner_text())

    # Download the PDF now
    sql(f"UPDATE faxes SET fax_file = NULL, fax_download_attempts = 10, fax_download_error = 'HTTP 500' WHERE fax_id = {received}")
    page.goto(BASE + f'/admin/fax_debug.php?id={received}')
    check('download gave up is shown', 'gave up after 10 tries' in card(page, 'How the portal reads it').inner_text() and 'HTTP 500' in page.content())
    page.click('button:has-text("Download the PDF now")')
    page.wait_for_load_state()
    check('Download the PDF now works', 'Downloaded the PDF' in page.content() and sql(f"select fax_file is not null from faxes where fax_id={received}") == '1')
    check('no download button once stored', page.locator('button:has-text("Download the PDF now")').count() == 0)
    timeline = card(page, 'Timeline').inner_text()
    check('timeline has the audit log', 'Added to the portal' in timeline and 'fax_debug_download' in timeline and 'Johnny' in timeline, timeline[:400])

    # Audit log links here; missing fax; client users kept out
    page.goto(BASE + '/admin/audit.php?q=Downloaded')
    check('audit log links to the debug view', page.locator(f'a[href="/admin/fax_debug.php?id={received}"]').count() >= 1)
    page.goto(BASE + '/admin/fax_debug.php?id=999999')
    check('unknown fax: not found', "There's no fax #999999" in page.content())
    client = browser.new_context().new_page()
    client.goto(BASE + '/login.php')
    client.fill('#email', 'dana@smithdental.test')
    client.fill('#password', 'ClientPass123!')
    client.click('button[type=submit]')
    client.wait_for_load_state()
    check('client users get 403', client.request.get(BASE + f'/admin/fax_debug.php?id={delivery}').status == 403)
    client.goto(BASE + f'/fax.php?id={delivery}')
    check('client users see no Debug link', client.locator('a:has-text("Debug view")').count() == 0)

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
