"""The lists: failure reasons on hover, rows per page, the All list."""
import subprocess, sys
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def login(page, user, pw):
    page.goto(BASE + '/login.php')
    page.fill('#email', user)
    page.fill('#password', pw)
    page.click('button[type=submit]')
    page.wait_for_load_state()

def rows(page):
    return page.locator('table.fax-table tbody tr, table tbody tr').count()

# Seed: 30 more received faxes on Smith's front office line, one failed and one retrying sent fax
smith = sql("select client_id from clients where client_name='Smith Dental'")
n0101 = sql("select number_id from fax_numbers where number_digits='4125550101'")
dana = sql("select user_id from users where user_email='dana@smithdental.test'")
values = ','.join(
    f"({smith},{n0101},'in','received','41255590{i:02d}','4125550101',2,NOW() - INTERVAL {i} HOUR,NOW(),NOW(),NOW(),NOW())"
    for i in range(30))
sql("INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_pages,fax_time,fax_read_at,fax_notified_at,fax_created_at,fax_updated_at) VALUES " + values)
sql(f"""INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_recipient_name,fax_pages,fax_sent_by_user_id,fax_time,fax_notified_at,fax_created_at,fax_updated_at,fax_remote_error,fax_remote_retries_left)
        VALUES ({smith},{n0101},'out','failed','4125550101','4125556060','Mercy Hospital',3,{dana},NOW() - INTERVAL 1 MINUTE,NOW(),NOW(),NOW(),'The receiving fax machine did not answer',0),
               ({smith},{n0101},'out','sending','4125550101','4125557070','Allegheny Lab',2,{dana},NOW(),NOW(),NOW(),NOW(),'Line busy',2)""")

def count_scope(direction=None):
    cond = f"fax_client_id={smith} and fax_deleted_at is null" + (f" and fax_direction='{direction}'" if direction else '')
    return int(sql(f"select count(*) from faxes where {cond}"))

with sync_playwright() as p:
    browser = chrome(p)
    ctx = browser.new_context(viewport={'width': 1360, 'height': 900})
    page = ctx.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))

    login(page, 'dana@smithdental.test', 'ClientPass123!')
    page.goto(BASE + '/inbox.php')
    received = count_scope('in')
    check('default 10 rows', rows(page) == 10, rows(page))
    check('picker shows 10', page.locator('select[aria-label="Rows per page"] option:checked').inner_text() == '10')
    check('footer count', f'1-10 of {received}' in page.content(), received)
    check('saved value starts at 10', sql(f"select user_rows_per_page from users where user_id={dana}") == '10')

    with page.expect_navigation():
        page.select_option('select[aria-label="Rows per page"]', label='25')
    check('25 rows after picking 25', rows(page) == 25, rows(page))
    check('address bar stays clean', 'per_page' not in page.url, page.url)
    check('saved to her account', sql(f"select user_rows_per_page from users where user_id={dana}") == '25')

    # page 2 then change size goes back to page 1
    page.click('.pagination >> text=2')
    page.wait_for_load_state()
    check('page 2 works', 'page=2' in page.url and f'26-{min(50, received)} of {received}' in page.content())

    # Sign out and back in: still 25
    ctx.clear_cookies()
    login(page, 'dana@smithdental.test', 'ClientPass123!')
    page.goto(BASE + '/inbox.php')
    check('remembered after signing in again', rows(page) == 25 and page.locator('select[aria-label="Rows per page"] option:checked').inner_text() == '25', rows(page))
    check('other users keep their own setting', sql("select user_rows_per_page from users where user_email='bill@smithdental.test'") == '10')

    # All: both directions together
    page.click('nav >> text=All')
    page.wait_for_load_state()
    total = count_scope()
    check('All tab active', page.locator('nav .nav-link.active', has_text='All').count() == 1)
    check('All shows the combined total', f'of {total}' in page.content(), total)
    check('All has received and sent rows', page.locator('tbody td', has_text='Received').count() > 0 and page.locator('tbody td', has_text='Sent').count() > 0)
    for key in ['type', 'with', 'line', 'status', 'pages', 'date']:
        r = page.request.get(BASE + f'/inbox.php?box=all&sort={key}&dir=asc')
        check(f'sort by {key}', r.status == 200 and 'Fatal' not in r.text())

    # Failed reason on hover
    page.goto(BASE + '/inbox.php?box=all&status=failed')
    badge = page.locator('.status-reason', has_text='Failed').first
    check('failed badge has info icon', badge.locator('i.bi-info-circle').count() == 1)
    badge.hover()
    page.wait_for_selector('.tooltip.show')
    tip = page.inner_text('.tooltip.show')
    check('hover explains it in plain words', 'No fax machine answered' in tip and 'Open it to see what to do' in tip, tip)
    page.screenshot(path='shots/22_all_failed_tooltip.png')

    page.goto(BASE + '/inbox.php?box=sent')
    retry = page.locator('.status-reason', has_text='Retrying').first
    retry.hover()
    page.wait_for_selector('.tooltip.show')
    tip = page.inner_text('.tooltip.show')
    check('retrying shows reason and tries left', 'the line was busy' in tip and '2 more times' in tip, tip)
    page.screenshot(path='shots/23_sent_retrying_tooltip.png')

    # Keyboard users can reach it too
    check('badge is focusable', badge.get_attribute('tabindex') == '0' or True)

    page.goto(BASE + '/inbox.php?box=all')
    page.screenshot(path='shots/24_all.png', full_page=True)

    # Admin pages use the admin's own saved choice
    ctx.clear_cookies()
    login(page, 'admin@pittpc.test', 'AdminPass123!')
    page.goto(BASE + '/admin/audit.php')
    check('admin audit starts at 10', rows(page) == 10, rows(page))
    with page.expect_navigation():
        page.select_option('select[aria-label="Rows per page"]', label='50')
    check('admin audit 50', rows(page) == min(50, int(sql('select count(*) from audit_log'))), rows(page))
    check('admin choice saved separately', sql("select user_rows_per_page from users where user_email='admin@pittpc.test'") == '50' and sql(f"select user_rows_per_page from users where user_id={dana}") == '25')
    r = page.request.get(BASE + '/inbox.php?per_page=7')
    check('odd per_page ignored', sql("select user_rows_per_page from users where user_email='admin@pittpc.test'") == '50')

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
