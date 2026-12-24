"""Mark all as received."""
import subprocess, sys
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


smith = sql("select client_id from clients where client_name='Smith Dental'")
n1 = sql("select number_id from fax_numbers where number_digits='4125550101'")
n2 = sql("select number_id from fax_numbers where number_digits='4125550102'")
bill = sql("select user_id from users where user_email='bill@smithdental.test'")
dana = sql("select user_id from users where user_email='dana@smithdental.test'")
pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
sql(f"UPDATE users SET user_password_hash='{pw}' WHERE user_id={bill}")

# Unread faxes on both of Smith's numbers, and one on another client's
rows = []
for i, num in enumerate([n1, n1, n1, n2, n2]):
    rows.append(f"({smith},{num},'in','received','41255577{i:02d}','4125550101',1,NOW(),NULL,NOW(),NOW(),NOW())")
sql("INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_pages,fax_time,fax_read_at,fax_notified_at,fax_created_at,fax_updated_at) VALUES " + ','.join(rows))
other = sql("select client_id from clients where client_id <> " + smith + " order by client_id limit 1")
if other:
    sql(f"INSERT INTO faxes (fax_client_id,fax_direction,fax_status,fax_from,fax_to,fax_time,fax_created_at,fax_updated_at) VALUES ({other},'in','received','4125557799','4125550201',NOW(),NOW(),NOW())")

unread = lambda cond: int(sql(f"select count(*) from faxes where fax_direction='in' and fax_status='received' and fax_read_at is null and fax_deleted_at is null and fax_client_id is not null and {cond}"))
other_before = unread(f"fax_client_id={other}") if other else 0

def login(browser, email):
    page = browser.new_context(viewport={'width': 1360, 'height': 900}).new_page()
    page.goto(BASE + '/login.php')
    page.fill('#email', email)
    page.fill('#password', 'ClientPass123!' if 'smith' in email else 'AdminPass123!')
    page.click('button[type=submit]')
    page.wait_for_load_state()
    return page

with sync_playwright() as p:
    browser = chrome(p)
    errors = []

    # Bill only sees Billing: marking all read only touches those
    b = login(browser, 'bill@smithdental.test')
    b.on('pageerror', lambda e: errors.append(str(e)))
    billing_unread = unread(f"fax_client_id={smith} and fax_number_id={n2}")
    b.goto(BASE + '/inbox.php')
    btn = b.locator('button:has-text("Mark all as read")')
    check(f'limited user: button counts only their {billing_unread}', btn.count() == 1 and f'({billing_unread})' in btn.inner_text(), btn.all_inner_texts())
    front_before = unread(f"fax_client_id={smith} and fax_number_id={n1}")
    b.once('dialog', lambda d: d.accept())
    with b.expect_navigation():
        btn.click()
    check('limited user: their faxes marked read', unread(f"fax_client_id={smith} and fax_number_id={n2}") == 0)
    check("limited user: other numbers' faxes untouched", unread(f"fax_client_id={smith} and fax_number_id={n1}") == front_before)

    # Dana: everything for Smith
    page = login(browser, 'dana@smithdental.test')
    page.on('pageerror', lambda e: errors.append(str(e)))
    total = unread(f"fax_client_id={smith}")
    page.goto(BASE + '/inbox.php?q=555&sort=from&dir=asc')
    btn = page.locator('button:has-text("Mark all as read")')
    check(f'button shows {total} unread', f'({total})' in btn.inner_text(), btn.inner_text())
    page.screenshot(path='shots/62_mark_all_read.png')
    page.once('dialog', lambda d: d.dismiss())
    btn.click()
    page.wait_for_timeout(500)
    check('cancelling the confirm changes nothing', unread(f"fax_client_id={smith}") == total)
    msg = []
    page.once('dialog', lambda d: (msg.append(d.message), d.accept()))
    with page.expect_navigation():
        btn.click()
    check('asks first, with the count', msg == [f'Mark all {total} new faxes as read?'], msg)
    check('all of Smith\'s faxes marked read', unread(f"fax_client_id={smith}") == 0)
    check('marked as read by Dana', int(sql(f"select count(*) from faxes where fax_read_by_user_id={dana} and fax_read_at = (select max(fax_read_at) from faxes where fax_read_by_user_id={dana})")) == total)
    check('says how many', f'Marked {total} faxes as read.' in page.inner_text('.alert.theme-success'))
    check('stays on the same list with its filters', 'q=555' in page.url and 'sort=from' in page.url, page.url)
    check('button gone', page.locator('button:has-text("Mark all as read")').count() == 0)
    check('New badge gone from the menu', page.locator('.navbar .nav-link:has-text("Received") .badge').count() == 0)
    check('audit log records it', sql(f"select log_details from audit_log where log_action='faxes_marked_read' and log_user_id={dana} order by log_id desc limit 1") == f'Marked {total} faxes as read')
    if other:
        check("other clients' faxes untouched", unread(f"fax_client_id={other}") == other_before)
    page.goto(BASE + '/inbox.php?box=sent')
    check('not on the Sent list', page.locator('button:has-text("Mark all as read")').count() == 0)

    # On the All list too
    sql(f"INSERT INTO faxes (fax_client_id,fax_number_id,fax_direction,fax_status,fax_from,fax_to,fax_time,fax_created_at,fax_updated_at) VALUES ({smith},{n1},'in','received','4125557788','4125550101',NOW(),NOW(),NOW())")
    page.goto(BASE + '/inbox.php?box=all')
    check('on the All list too', '(1)' in page.locator('button:has-text("Mark all as read")').inner_text())
    check('All list: singular wording', page.locator('form:has(button:has-text("Mark all as read"))').get_attribute('data-confirm') == 'Mark all 1 new fax as read?')

    # Admins don't get it, and posting it does nothing
    admin = login(browser, 'admin@msp.test')
    admin.goto(BASE + '/inbox.php')
    check('admins: no button', admin.locator('button:has-text("Mark all as read")').count() == 0)
    token = admin.evaluate("() => document.querySelector('input[name=csrf]') && document.querySelector('input[name=csrf]').value")
    if token:
        admin.request.post(BASE + '/inbox.php', form={'csrf': token, 'action': 'mark_all_read'})
    check('admins: posting it marks nothing', unread(f"fax_client_id={smith}") == 1)

    # Without the form's token nothing happens
    r = page.request.post(BASE + '/inbox.php', form={'action': 'mark_all_read'})
    check('needs the form token', r.status in (400, 403) and unread(f"fax_client_id={smith}") == 1, r.status)

    check('no JS errors', not errors, errors)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
