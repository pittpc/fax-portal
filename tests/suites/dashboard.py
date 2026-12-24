"""The dashboard, for admins and clients."""
import subprocess, sys, datetime, re
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def num(q):
    return int(sql(q) or 0)

today = datetime.date.today()
since = (today - datetime.timedelta(days=29)).isoformat()
smith = sql("select client_id from clients where client_name='Smith Dental'")
billing = sql("select number_id from fax_numbers where number_digits='4125550102'")

# Seed a spread of faxes, including some today, so the chart and tiles have something to show
rows = []
for days, direction, status, pages, read in [(0, 'in', 'received', 3, 0), (0, 'in', 'received', 1, 1), (0, 'out', 'delivered', 2, 1),
                                           (3, 'in', 'received', 4, 1), (3, 'out', 'failed', 1, 1), (12, 'out', 'delivered', 5, 1),
                                           (40, 'in', 'received', 2, 1), (45, 'out', 'delivered', 1, 1)]:
    frm, to = ('4125557001', '4125550102') if direction == 'in' else ('4125550102', '4125557002')
    rows.append(f"({smith},{billing},'{direction}','{status}','{frm}','{to}',{pages},NOW() - INTERVAL {days} DAY - INTERVAL 1 MINUTE,"
                + ('NOW()' if read else 'NULL') + ",NOW(),NOW(),NOW(),'faxes/seed.pdf')")
sql("INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_pages,fax_time,fax_read_at,fax_notified_at,fax_created_at,fax_updated_at,fax_file) VALUES " + ','.join(rows))

# A client user with no faxes at all
sql("INSERT INTO clients (client_name, client_created_at) VALUES ('Quiet Clinic', NOW())")
quiet = sql("select client_id from clients where client_name='Quiet Clinic'")
pw = subprocess.run(['php', '-r', 'echo password_hash("QuietPass123!", PASSWORD_DEFAULT);'], capture_output=True, text=True).stdout
sql(f"INSERT INTO users (user_client_id, user_name, user_email, user_password_hash, user_created_at) VALUES ({quiet}, 'Quinn Quiet', 'quinn@quiet.test', '{pw}', NOW())")

def expected(scope):
    base = f"fax_deleted_at IS NULL AND fax_client_id IS NOT NULL AND {scope}"
    w = f"{base} AND fax_time >= '{since}'"
    return {
        'unread': num(f"select count(*) from faxes where {base} and fax_direction='in' and fax_status='received' and fax_read_at is null"),
        'in': num(f"select count(*) from faxes where {w} and fax_direction='in'"),
        'pages': num(f"select coalesce(sum(fax_pages),0) from faxes where {w} and fax_direction='in'"),
        'out': num(f"select count(*) from faxes where {w} and fax_direction='out'"),
        'delivered': num(f"select count(*) from faxes where {w} and fax_direction='out' and fax_status='delivered'"),
        'failed': num(f"select count(*) from faxes where {w} and fax_direction='out' and fax_status='failed'"),
        'in_today': num(f"select count(*) from faxes where {base} and fax_direction='in' and fax_time >= CURDATE()"),
        'out_today': num(f"select count(*) from faxes where {base} and fax_direction='out' and fax_time >= CURDATE()"),
        'latest_in': sql(f"select fax_id from faxes where {base} and fax_direction='in' order by fax_time desc, fax_id desc limit 5").split(),
        'latest_out': sql(f"select fax_id from faxes where {base} and fax_direction='out' order by fax_time desc, fax_id desc limit 5").split(),
        'latest_all': sql(f"select fax_id from faxes where {base} order by fax_time desc, fax_id desc limit 8").split(),
    }

def tile(page, label):
    return int(page.locator('.stat-tile', has=page.locator('.stat-label', has_text=label)).locator('.stat-value').inner_text().replace(',', ''))

def tile_href(page, label):
    return page.locator('.stat-tile', has=page.locator('.stat-label', has_text=label)).get_attribute('href')

def list_rows(page, href):
    page.goto(BASE + href + '&per_page=100' if '?' in href else BASE + href + '?per_page=100')
    return page.locator('table.fax-table tbody tr').count()

def row_ids(page, card_title):
    card = page.locator('.card', has=page.locator('.card-header', has_text=card_title))
    return [re.sub(r'\D', '', h) for h in card.locator('tbody tr').evaluate_all('els => els.map(e => e.dataset.href)')]

def login(ctx, email, pw):
    page = ctx.new_page()
    page.goto(BASE + '/')
    page.fill('#email', email)
    page.fill('#password', pw)
    page.click('button[type=submit]')
    page.wait_for_load_state()
    return page

def check_chart(page, who, exp):
    check(f'{who}: 30 day columns', page.locator('.act-day').count() == 30)
    totals = [t.strip() for t in page.locator('.act-table tfoot th').all_text_contents()]
    check(f'{who}: chart table totals match the tiles', totals[1:] == [str(exp['in']), str(exp['out'])], (totals, exp['in'], exp['out']))
    tip = page.locator('.act-day').last.get_attribute('data-bs-title')
    want = f"{today.strftime('%a, %b')} {today.day}: {exp['in_today']} received, {exp['out_today']} sent"
    check(f"{who}: today's column says {exp['in_today']} received, {exp['out_today']} sent", tip == want, (tip, want))
    check(f'{who}: last column labelled Today', page.locator('.act-x > span').last.inner_text() == 'Today')

with sync_playwright() as p:
    browser = chrome(p)
    errors = []
    def ctx(width=1360):
        c = browser.new_context(viewport={'width': width, 'height': 1000})
        c.on('page', lambda pg: pg.on('pageerror', lambda e: errors.append(str(e))))
        return c

    # ---- Dana: whole client
    page = login(ctx(), 'dana@smithdental.test', 'ClientPass123!')
    check('sign-in lands on the dashboard', page.url == BASE + '/' and page.title().startswith('Dashboard'), page.url)
    check('Dashboard is the active nav item', page.locator('.navbar .nav-link.active', has_text='Dashboard').count() == 1)
    check('greets by first name', re.match(r'Good (morning|afternoon|evening), Dana$', page.inner_text('h1')) is not None, page.inner_text('h1'))
    exp = expected(f'fax_client_id={smith}')
    got = {k: tile(page, l) for k, l in [('unread', 'New faxes'), ('in', 'Received'), ('out', 'Sent'), ('failed', 'Failed sends')]}
    check('tiles match the database', got == {k: exp[k] for k in got}, (got, exp))
    sub = page.locator('.stat-tile', has=page.locator('.stat-label', has_text='Received')).locator('.stat-sub').inner_text()
    check('received tile counts pages', f"{exp['pages']} pages" in sub, sub)
    sub = page.locator('.stat-tile', has=page.locator('.stat-label', has_text='Sent')).locator('.stat-sub').inner_text()
    check('sent tile counts delivered', f"{exp['delivered']} delivered" in sub, sub)
    check('failed tile marked when there are failures', ('stat-critical' in page.get_attribute('.stat-tile:has-text("Failed sends")', 'class')) == (exp['failed'] > 0))
    check_chart(page, 'dana', exp)
    check('latest received newest first', row_ids(page, 'Latest received') == exp['latest_in'], (row_ids(page, 'Latest received'), exp['latest_in']))
    check('latest sent newest first', row_ids(page, 'Latest sent') == exp['latest_out'])
    check('unread faxes marked New', page.locator('.card:has-text("Latest received") .badge:has-text("New")').count() == num(
        f"select count(*) from faxes where fax_id in ({','.join(exp['latest_in']) or 0}) and fax_status='received' and fax_read_at is null"))
    check('both numbers listed', page.locator('.card:has-text("Your fax numbers") .list-group-item').count() == 2)
    page.screenshot(path='shots/40_dashboard_client.png', full_page=True)

    # Each tile opens a list with the same count
    hrefs = {l: tile_href(page, l) for l in ['New faxes', 'Received', 'Sent', 'Failed sends']}
    for label, key in [('New faxes', 'unread'), ('Received', 'in'), ('Sent', 'out'), ('Failed sends', 'failed')]:
        n = list_rows(page, hrefs[label])
        check(f'{label} tile opens a list of {exp[key]}', n == exp[key], (hrefs[label], n))
    page.goto(BASE + '/')
    page.locator('.card:has-text("Latest sent") tbody tr').first.locator('td').nth(1).click()
    page.wait_for_load_state()
    check('clicking a row opens the fax', '/fax.php?id=' + exp['latest_out'][0] in page.url, page.url)

    # Hover shows the day's numbers
    page.goto(BASE + '/')
    page.locator('.act-day').last.hover()
    page.wait_for_selector('.tooltip')
    check('hovering a day shows its counts', 'received' in page.inner_text('.tooltip'))
    page.click('.act-table summary')
    check('table view opens', page.is_visible('.act-table table'))

    # ---- Bill: limited to Billing
    bill = login(ctx(), 'bill@smithdental.test', 'ClientPass123!')
    if bill.url.endswith('/login.php'):
        sql("update users set user_password_hash=(select h from (select user_password_hash h from users where user_email='dana@smithdental.test') x) where user_email='bill@smithdental.test'")
        bill = login(ctx(), 'bill@smithdental.test', 'ClientPass123!')
    expb = expected(f'fax_client_id={smith} AND fax_number_id IN (select number_id from user_numbers where user_id=(select user_id from users where user_email="bill@smithdental.test"))')
    gotb = {k: tile(bill, l) for k, l in [('unread', 'New faxes'), ('in', 'Received'), ('out', 'Sent'), ('failed', 'Failed sends')]}
    check('limited user: tiles count only their numbers', gotb == {k: expb[k] for k in gotb}, (gotb, expb))
    check('limited user: only their number listed', bill.locator('.card:has-text("Your fax number") .list-group-item').all_inner_texts() == [t for t in bill.locator('.card:has-text("Your fax number") .list-group-item').all_inner_texts() if 'Billing' in t] and bill.locator('.card:has-text("Your fax number") .list-group-item').count() == 1)
    check_chart(bill, 'bill', expb)

    # ---- A client with no faxes yet
    q = login(ctx(), 'quinn@quiet.test', 'QuietPass123!')
    check('empty: tiles are zero', all(tile(q, l) == 0 for l in ['New faxes', 'Received', 'Sent', 'Failed sends']))
    check('empty: friendly notes', "all caught up" in q.content() and 'No faxes in the last 30 days' in q.content() and 'No faxes received yet' in q.content())
    check('empty: no numbers message', 'No fax numbers are set up for you yet' in q.content())
    q.screenshot(path='shots/41_dashboard_empty.png', full_page=True)

    # ---- Admin
    sql("UPDATE settings SET setting_value=NOW() WHERE setting_key='poll_last_run'")
    sql("INSERT INTO settings (setting_key, setting_value) VALUES ('poll_last_run', NOW()) ON DUPLICATE KEY UPDATE setting_value=NOW()")
    sql("DELETE FROM settings WHERE setting_key IN ('poll_last_error', 'mail_last_error')")
    sql("UPDATE faxes SET fax_deleted_at=NOW() WHERE fax_client_id IS NULL")
    sql("UPDATE faxes SET fax_download_attempts=0")
    sql("UPDATE faxes SET fax_time=NOW() WHERE fax_status='sending'")
    admin = login(ctx(), 'admin@pittpc.test', 'AdminPass123!')
    expa = expected('1=1')
    gota = {k: tile(admin, l) for k, l in [('in', 'Received'), ('out', 'Sent'), ('failed', 'Failed sends')]}
    check('admin: tiles count every client', gota == {k: expa[k] for k in gota}, (gota, expa))
    check('admin: clients tile', tile(admin, 'Clients') == num('select count(*) from clients where client_archived_at is null'))
    check_chart(admin, 'admin', expa)
    check('admin: nothing needs attention', 'Nothing needs attention' in admin.content())
    want = sql(f"select c.client_name from faxes f join clients c on c.client_id=f.fax_client_id where f.fax_deleted_at is null and f.fax_time >= '{since}' group by c.client_id, c.client_name order by count(*) desc, c.client_name limit 6").split('\n')
    check('admin: busiest clients in order', admin.locator('.rank-name').all_inner_texts() == want, (admin.locator('.rank-name').all_inner_texts(), want))
    check('admin: latest faxes across clients', row_ids(admin, 'Latest faxes') == expa['latest_all'])
    check('admin: client name on latest rows', 'Smith Dental' in admin.inner_text('.card:has-text("Latest faxes")'))
    admin.screenshot(path='shots/42_dashboard_admin.png', full_page=True)
    admin.click('.rank-name >> nth=0')
    admin.wait_for_load_state()
    check('busiest client opens their faxes', 'client=' in admin.url and 'date=30d' in admin.url and 'box=all' in admin.url, admin.url)

    # Problems show up, each with a way to fix it
    sql("UPDATE settings SET setting_value=NOW() - INTERVAL 20 MINUTE WHERE setting_key='poll_last_run'")
    sql("INSERT INTO faxes (fax_client_id,fax_direction,fax_status,fax_from,fax_to,fax_time,fax_created_at,fax_updated_at) VALUES (NULL,'in','received','4125558888','4125559999',NOW(),NOW(),NOW())")
    sql(f"INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_time,fax_created_at,fax_updated_at) VALUES ({smith},{billing},'out','sending','4125550102','4125557003',NOW() - INTERVAL 2 HOUR,NOW(),NOW())")
    sql("INSERT INTO settings (setting_key, setting_value) VALUES ('mail_last_error', CONCAT(NOW(), ' SMTP refused')) ON DUPLICATE KEY UPDATE setting_value=CONCAT(NOW(), ' SMTP refused')")
    admin.goto(BASE + '/')
    items = admin.locator('.card:has-text("Needs attention") .list-group-item').all_inner_texts()
    check('stale check flagged', any('last checked 20 min ago' in i for i in items), items)
    check('unassigned flagged', any('1 fax on numbers' in i for i in items), items)
    check('stuck send flagged', any('sending for over an hour' in i for i in items), items)
    check('email error flagged', any('email failed' in i for i in items), items)
    admin.screenshot(path='shots/43_dashboard_attention.png', full_page=True)
    admin.click('.card:has-text("Needs attention") a:has-text("View") >> nth=0')
    admin.wait_for_load_state()
    check('attention link opens the list', 'box=sent&status=sending' in admin.url or 'box=unassigned' in admin.url, admin.url)
    sql("UPDATE settings SET setting_value=CONCAT(NOW() - INTERVAL 2 DAY, ' SMTP refused') WHERE setting_key='mail_last_error'")
    admin.goto(BASE + '/')
    check('old email error not flagged', not any('email failed' in i for i in admin.locator('.card:has-text("Needs attention") .list-group-item').all_inner_texts()))

    # Phone layout
    phone = login(ctx(390), 'dana@smithdental.test', 'ClientPass123!')
    wide = phone.evaluate('document.documentElement.scrollWidth')
    check('phone: no sideways scrolling', wide <= 390, wide)
    phone.screenshot(path='shots/44_dashboard_phone.png', full_page=True)
    aphone = login(ctx(390), 'admin@pittpc.test', 'AdminPass123!')
    check('phone admin: no sideways scrolling', aphone.evaluate('document.documentElement.scrollWidth') <= 390)
    aphone.screenshot(path='shots/45_dashboard_admin_phone.png', full_page=True)

    # Signed out: / goes to sign-in and back
    out = ctx().new_page()
    out.goto(BASE + '/')
    check('signed out: sent to sign-in', '/login.php' in out.url, out.url)

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
