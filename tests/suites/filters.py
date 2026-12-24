"""Date and status filters, and compact tables."""
import subprocess, sys, datetime
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


smith = sql("select client_id from clients where client_name='Smith Dental'")
n0101 = sql("select number_id from fax_numbers where number_digits='4125550101'")
n0102 = sql("select number_id from fax_numbers where number_digits='4125550102'")
dana = sql("select user_id from users where user_email='dana@smithdental.test'")
pat = sql("select user_id from users where user_email='pat@smithdental.test'") or 'NULL'

# Seed faxes spread over dates, pages, numbers, senders and with/without documents
rows = []
for i, (days, direction, pages, number, by, has_file) in enumerate([
    (2, 'in', 5, n0101, 'NULL', 1), (10, 'in', 1, n0102, 'NULL', 1), (45, 'in', 3, n0101, 'NULL', 0),
    (1, 'out', 2, n0101, dana, 1), (20, 'out', 4, n0102, dana, 1), (60, 'out', 1, n0101, 'NULL', 0),
    (0, 'out', 6, n0102, 'NULL', 1), (400, 'in', 2, n0101, 'NULL', 0)]):
    status = 'received' if direction == 'in' else 'delivered'
    frm, to = (f'41255561{i:02d}', '4125550101') if direction == 'in' else ('4125550101', f'41255562{i:02d}')
    rows.append(f"({smith},{number},'{direction}','{status}','{frm}','{to}',{pages},{by},NOW() - INTERVAL {days} DAY,NOW(),NOW(),NOW(),NOW(),"
                + ("'faxes/seed.pdf'" if has_file else 'NULL') + ")")
sql("INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_pages,fax_sent_by_user_id,fax_time,fax_read_at,fax_notified_at,fax_created_at,fax_updated_at,fax_file) VALUES " + ','.join(rows))

base = f"fax_client_id={smith} AND fax_deleted_at IS NULL"
today = datetime.date.today()
d = lambda n: (today - datetime.timedelta(days=n)).isoformat()
scenarios = [
    ('received, last 7 days', 'box=received&date=7d', f"fax_direction='in' AND fax_time >= '{d(6)}'"),
    ('all, today', 'box=all&date=today', f"fax_time >= '{today}'"),
    ('all, last 30 days', 'box=all&date=30d', f"fax_time >= '{d(29)}'"),
    ('all, this year', 'box=all&date=this_year', f"fax_time >= '{today.year}-01-01'"),
    ('all, picked dates', f'box=all&date=custom&from={d(25)}&to={d(5)}', f"fax_time >= '{d(25)}' AND fax_time < '{d(4)}'"),
    ('all, from date only', f'box=all&from={d(15)}', f"fax_time >= '{d(15)}'"),
    ('sent, date and status', 'box=sent&date=30d&status=delivered', f"fax_direction='out' AND fax_status='delivered' AND fax_time >= '{d(29)}'"),
    ('old links with removed filters show everything', f'box=all&type=out&by={dana}&pmin=3&doc=no', "1=1"),
    ('one number, from Fax numbers', f'box=all&number={n0102}', f"fax_number_id={n0102}"),
    ('unknown number shows everything', 'box=all&number=99999', "1=1"),
    ('ignores junk', 'box=all&date=bogus', "1=1"),
]

def row_count(page):
    return page.locator('table.fax-table tbody tr').count()

with sync_playwright() as p:
    browser = chrome(p)
    ctx = browser.new_context(viewport={'width': 1360, 'height': 900})
    page = ctx.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.goto(BASE + '/login.php')
    page.fill('#email', 'dana@smithdental.test')
    page.fill('#password', 'ClientPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()
    page.goto(BASE + '/inbox.php?per_page=100')

    # One row: search, status, date. No Advanced panel.
    for box in ('received', 'sent', 'all'):
        page.goto(BASE + '/inbox.php?box=' + box)
        check(f'{box}: no Advanced button, date in the filter row', page.locator('text=Advanced').count() == 0 and page.is_visible('#dateRange') and not page.is_visible('#dateFrom'))
    page.screenshot(path='shots/32_filter_row.png')

    for name, qs, cond in scenarios:
        page.goto(BASE + '/inbox.php?' + qs)
        expected = int(sql(f"SELECT COUNT(*) FROM faxes WHERE {base} AND {cond}" + (" AND fax_direction='in'" if 'box=received' in qs else '') + (" AND fax_direction='out'" if 'box=sent' in qs else '')))
        got = row_count(page)
        check(f'{name}: {got} rows', got == expected, f'expected {expected}')

    # Using it through the page: a preset applies right away and keeps the search
    page.goto(BASE + '/inbox.php?box=all&q=555')
    with page.expect_navigation():
        page.select_option('#dateRange', '7d')
    check('preset applies right away and keeps search', 'q=555' in page.url and 'date=7d' in page.url, page.url)
    expected = int(sql(f"SELECT COUNT(*) FROM faxes WHERE {base} AND fax_time >= '{d(6)}' AND (fax_from LIKE '%555%' OR fax_to LIKE '%555%')"))
    check('results match the database', row_count(page) == expected, f'{row_count(page)} vs {expected}')
    check('Clear shown while filtering', page.is_visible('a:has-text("Clear")'))

    # Pick dates waits for the dates
    page.select_option('#dateRange', 'custom')
    page.wait_for_timeout(500)
    check('Pick dates shows the boxes without reloading', page.is_visible('#dateFrom') and 'date=7d' in page.url)
    page.fill('#dateFrom', d(25))
    page.fill('#dateTo', d(5))
    with page.expect_navigation():
        page.click('button:has-text("Search")')
    check('Search applies picked dates', f'from={d(25)}' in page.url and f'to={d(5)}' in page.url, page.url)
    check('boxes stay shown with the dates', page.is_visible('#dateFrom') and page.input_value('#dateTo') == d(5))
    page.screenshot(path='shots/33_filter_dates.png')

    # Sorting keeps the date
    page.click('thead a:has-text("Pages")')
    page.wait_for_load_state()
    check('sorting keeps the dates', f'from={d(25)}' in page.url and 'sort=pages' in page.url, page.url)

    # Back to Any time clears the boxes and applies
    with page.expect_navigation():
        page.select_option('#dateRange', '')
    check('Any time clears dates', 'from=' + d(25) not in page.url and 'date=&' in page.url + '&' or 'date=' not in page.url, page.url)
    check('boxes hidden and empty again', not page.is_visible('#dateFrom'))

    page.click('a:has-text("Clear")')
    page.wait_for_load_state()
    check('Clear resets everything', 'q=' not in page.url and 'date=' not in page.url and row_count(page) == min(100, int(sql(f"SELECT COUNT(*) FROM faxes WHERE {base}"))), page.url)

    # ---- Compact tables
    page.goto(BASE + '/inbox.php?box=all')
    normal_h = page.locator('table.fax-table tbody tr').first.bounding_box()['height']
    check('compact off by default', 'compact-tables' not in (page.get_attribute('body', 'class') or ''))
    page.goto(BASE + '/account.php')
    check('display card shows saved rows', page.input_value('#rows_per_page') == '100')
    page.select_option('#rows_per_page', '25')
    page.check('#compact_tables')
    page.screenshot(path='shots/33_account_display.png')
    page.click('form:has(input[value=display]) button[type=submit]')
    page.wait_for_load_state()
    check('display saved', 'Display settings saved' in page.content() and sql(f"select concat(user_rows_per_page, '/', user_compact_tables) from users where user_id={dana}") == '25/1')
    page.goto(BASE + '/inbox.php?box=all')
    check('compact class on the page', 'compact-tables' in page.get_attribute('body', 'class'))
    compact_h = page.locator('table.fax-table tbody tr').first.bounding_box()['height']
    check(f'rows are shorter ({normal_h:.0f}px -> {compact_h:.0f}px)', compact_h < normal_h - 5)
    check('rows per page from My account applies', row_count(page) == min(25, int(sql(f"SELECT COUNT(*) FROM faxes WHERE {base}"))))
    page.screenshot(path='shots/34_all_compact.png')

    # Survives signing in again; other users unaffected
    ctx.clear_cookies()
    page.goto(BASE + '/login.php')
    page.fill('#email', 'dana@smithdental.test')
    page.fill('#password', 'ClientPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()
    check('still compact after signing in again', 'compact-tables' in page.get_attribute('body', 'class'))
    check('other users not compact', sql("select user_compact_tables from users where user_email='bill@smithdental.test'") == '0')

    # Admin: sent-by shows the client name; admin pages compact too when turned on
    admin = browser.new_context(viewport={'width': 1360, 'height': 900}).new_page()
    admin.goto(BASE + '/login.php')
    admin.fill('#email', 'admin@pittpc.test')
    admin.fill('#password', 'AdminPass123!')
    admin.click('button[type=submit]')
    admin.wait_for_load_state()
    admin.goto(BASE + '/inbox.php?box=sent')
    with admin.expect_navigation():
        admin.select_option('#dateRange', 'today')
    check('admin: client, status and date together', admin.is_visible('select[name=client]') and 'date=today' in admin.url)
    admin.set_viewport_size({'width': 400, 'height': 900})
    admin.screenshot(path='shots/34b_filters_phone.png', full_page=True)
    admin.goto(BASE + '/account.php')
    admin.check('#compact_tables')
    admin.click('form:has(input[value=display]) button[type=submit]')
    admin.wait_for_load_state()
    admin.goto(BASE + '/admin/users.php')
    check('admin pages use compact tables too', 'compact-tables' in admin.get_attribute('body', 'class'))

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
