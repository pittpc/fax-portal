"""Picking a date range."""
import subprocess, sys, datetime
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


smith = sql("select client_id from clients where client_name='Smith Dental'")
today = datetime.date.today()
d = lambda n: today - datetime.timedelta(days=n)

with sync_playwright() as p:
    browser = chrome(p)
    page = browser.new_context(viewport={'width': 1360, 'height': 900}, locale='en-US').new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.on('console', lambda m: errors.append(m.text) if m.type == 'error' and 'favicon' not in (m.location or {}).get('url', '') else None)
    page.goto(BASE + '/login.php')
    page.fill('#email', 'dana@smithdental.test')
    page.fill('#password', 'ClientPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()

    page.goto(BASE + '/inbox.php?box=all')
    page.select_option('#dateRange', 'custom')
    check('date boxes appear', page.is_visible('#dateFrom'))

    # Type the dates like a person (US date field: month, day, year)
    a, b = d(25), d(5)
    page.focus('#dateFrom')
    page.keyboard.type(a.strftime('%m%d%Y'))
    page.focus('#dateTo')
    page.keyboard.type(b.strftime('%m%d%Y'))
    check('typed values land in the fields', page.input_value('#dateFrom') == a.isoformat() and page.input_value('#dateTo') == b.isoformat(),
          (page.input_value('#dateFrom'), page.input_value('#dateTo')))
    with page.expect_navigation():
        page.click('button:has-text("Search")')
    print('   url:', page.url)
    check('url carries the dates', f'from={a.isoformat()}' in page.url and f'to={b.isoformat()}' in page.url and 'date=custom' in page.url)
    expected = int(sql(f"select count(*) from faxes where fax_client_id={smith} and fax_deleted_at is null and fax_time >= '{a}' and fax_time < '{b + datetime.timedelta(days=1)}'"))
    got = page.locator('table.fax-table tbody tr').count()
    check(f'rows match the database ({got})', got == expected, expected)
    check('date boxes stay shown with the dates', page.is_visible('#dateFrom') and page.input_value('#dateFrom') == a.isoformat())

    # Pressing Enter in a date box
    page.goto(BASE + '/inbox.php?box=all')
    page.select_option('#dateRange', 'custom')
    page.focus('#dateFrom')
    page.keyboard.type(d(15).strftime('%m%d%Y'))
    with page.expect_navigation():
        page.keyboard.press('Enter')
    check('Enter applies a from-only range', f'from={d(15).isoformat()}' in page.url, page.url)

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
