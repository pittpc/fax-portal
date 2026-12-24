"""Confirmation pages, keep-for per client, the audit log download."""
from lib import *
import csv, io, datetime, requests as rq
sql("DELETE FROM login_attempts; UPDATE clients SET client_quota=NULL, client_encrypt_faxes=0, client_retention_days=NULL, client_require_two_step=0; DELETE FROM faxes WHERE fax_to LIKE '41255541%' OR fax_from LIKE '41255541%'")
SMITH = sql("select client_id from clients where client_name='Smith Dental'")
def pdftext(data):
    open('tmp/c.pdf', 'wb').write(data); return subprocess.run(['pdftotext', '-layout', 'tmp/c.pdf', '-'], capture_output=True, text=True).stdout
def picture(data, name):
    open('tmp/c.pdf', 'wb').write(data); subprocess.run(['pdftoppm', '-r', '70', '-png', '-singlefile', 'tmp/c.pdf', f'shots/{name}'])
pagecount = lambda data: (open('tmp/n.pdf', 'wb').write(data), subprocess.run(['qpdf', '--show-npages', 'tmp/n.pdf'], capture_output=True, text=True).stdout.strip())[1]
with sync_playwright() as p:
    b = chrome(p); dana = login(b, *DANA); dana.on('dialog', lambda d: d.accept()); admin = login(b, *ADMIN); admin.on('dialog', lambda d: d.accept())
    get = lambda pg, u: pg.context.request.get(BASE + u)
    # ================ Confirmation page
    dana.goto(BASE + '/send.php'); dana.fill('#to', '4125554101'); dana.fill('#to_name', 'Dr. O’Neill – Cardiology'); dana.fill('#subject', 'Referral'); dana.set_input_files('#files', PDF); dana.click('#sendButton'); dana.wait_for_load_state()
    f = sql("select fax_id from faxes where fax_to='4125554101'"); check('still sending: no confirmation yet', dana.locator('text=Confirmation').count() == 0 and get(dana, f'/confirmation.php?id={f}').status == 404)
    poll(); advance(f); poll(); check('delivered: when we heard is kept', sql(f"select concat(fax_status,' ',fax_finished_at >= fax_time) from faxes where fax_id={f}") == 'delivered 1', sql(f"select fax_status, fax_finished_at, fax_time from faxes where fax_id={f}"))
    m = mails(DANA[0], 'delivered to (412) 555-4101'); check('delivered email links to it', len(m) == 1 and f'confirmation.php?id={f}' in m[-1]['html'], [x['subject'] for x in mails(DANA[0])][-3:])
    dana.goto(BASE + f'/fax.php?id={f}'); check('delivered: button on the fax page', dana.locator('a:has-text("Confirmation")').get_attribute('href') == f'/confirmation.php?id={f}'); dana.screenshot(path='shots/j0_fax.png')
    r = get(dana, f'/confirmation.php?id={f}'); t = pdftext(r.body()); picture(r.body(), 'j1_confirmation')
    check('one page, with everything on it', r.headers['content-type'] == 'application/pdf' and pagecount(r.body()) == '1' and all(x in t for x in ('Fax confirmation', 'DELIVERED', 'Smith Dental', '(412) 555-4101', 'O’Neill', '(412) 555-010', 'Referral', 'Dana', f'Fax {f}')) and 'NOT DELIVERED' not in t, t)
    check('picture of the first page is in it (its text too)', 'FAX' in t and 'including this cover page' in t, t[-900:])
    check('no carrier named', 'skyetel' not in t.lower() and b'skyetel' not in r.body().lower())
    check('download has a name', 'attachment; filename="confirmation-20' in get(dana, f'/confirmation.php?id={f}&dl=1').headers['content-disposition'])
    check('in the audit log', sql(f"select count(*) from audit_log where log_action='fax_confirmation' and log_fax_id={f}") == '2')
    sql(f"UPDATE faxes SET fax_status='failed', fax_remote_error='Skyetel said: Busy', fax_remote_id='x{f}' WHERE fax_id={f}"); r = get(dana, f'/confirmation.php?id={f}'); t = pdftext(r.body()); picture(r.body(), 'j2_failed')
    check('failed: says so and why, no carrier', 'NOT DELIVERED' in t and 'Busy' in t and 'Reason' in t and 'skyetel' not in t.lower(), t[:900])
    A = inbound('4125554102'); poll(); poll(); a = sql("select fax_id from faxes where fax_from='4125554102'"); check('not for received faxes', get(dana, f'/confirmation.php?id={a}').status == 404)
    other = sql(f"select fax_id from faxes where fax_client_id<>{SMITH} and fax_client_id is not null limit 1"); sql(f"UPDATE faxes SET fax_status='delivered', fax_direction='out' WHERE fax_id={other}") if False else None
    # Awkward documents: compressed structure, landscape, encrypted at rest, gone
    import subprocess as sp
    path = f"{APP}/storage/" + sql(f'select fax_file from faxes where fax_id={f}')
    sp.run(['qpdf', '--object-streams=generate', '--compress-streams=y', '--rotate=+90', path, 'tmp/rot.pdf']); keep = open(path, 'rb').read(); open(path, 'wb').write(open('tmp/rot.pdf', 'rb').read())
    r = get(dana, f'/confirmation.php?id={f}'); t = pdftext(r.body()); check('newer-style, sideways PDF: still has its picture', 'First page of the fax' in t, t[-300:]); picture(r.body(), 'j3_sideways'); open(path, 'wb').write(keep)
    open(path, 'wb').write(b'not a pdf'); t = pdftext(get(dana, f'/confirmation.php?id={f}').body()); check('unreadable document: page without a picture', 'NOT DELIVERED' in t and "couldn't be made" in t.replace('’', "'"), t[-300:]); open(path, 'wb').write(keep)
    sql(f'UPDATE clients SET client_encrypt_faxes=1 WHERE client_id={SMITH}'); php('try { prepareFaxEncryption(); } catch (Throwable $e) { echo $e->getMessage(); }'); poll(); t = pdftext(get(dana, f'/confirmation.php?id={f}').body()); check('encrypted fax: works, nothing left in the work folder', 'First page of the fax' in t and not [x for x in os.listdir(APP + '/storage/tmp') if not x.startswith('.')], os.listdir(APP + '/storage/tmp'))
    sql('UPDATE clients SET client_encrypt_faxes=0'); poll()
    # Several at once
    dana.goto(BASE + '/inbox.php?box=sent'); tk = dana.get_attribute('[name=csrf]', 'value'); jar = {k['name']: k['value'] for k in dana.context.cookies()}
    sent = sql(f"select fax_id from faxes where fax_client_id={SMITH} and fax_direction='out' and fax_status in ('delivered','failed') and fax_deleted_at is null order by fax_id desc limit 3").split()
    check('button on the Sent list only', dana.locator('#bulkForm button[value=confirm]').count() == 1); dana.goto(BASE + '/inbox.php'); check('not on Received', dana.locator('#bulkForm button[value=confirm]').count() == 0)
    r = rq.post(BASE + '/fax_bulk.php', data=[('csrf', tk), ('action', 'confirm'), ('ids[]', a)] + [('ids[]', i) for i in sent], cookies=jar, proxies=NP); check('several picked: one page each, others skipped', r.headers['content-type'] == 'application/pdf' and pagecount(r.content) == str(len(sent)), (len(sent), r.headers))
    ctx = b.new_context(); pg = ctx.new_page(); pg.goto(BASE + f'/confirmation.php?id={f}'); check('the link asks to sign in first', 'login.php' in pg.url and 'confirmation.php' in pg.url)

    # ================ Keep-for period per client
    def form(v):
        admin.goto(BASE + '/admin/clients.php'); r = admin.locator('tr', has_text='Smith Dental'); r.locator('button[aria-label=Actions]').click(); r.locator('button', has_text='Edit').click(); admin.wait_for_selector('#clientModal[open]'); admin.fill('#clientKeep', v)
        admin.locator('#clientKeep').scroll_into_view_if_needed(); admin.wait_for_timeout(250); admin.screenshot(path='shots/j4_keep.png'); admin.click('#clientModal button[type=submit]'); admin.wait_for_load_state(); return admin.inner_text('main')
    old = {}
    for i, (frm, days, cl) in enumerate((('4125554110', 40, SMITH), ('4125554111', 10, SMITH), ('4125554112', 400, SMITH))):
        inbound(frm); poll(); poll(); old[frm] = sql(f"select fax_id from faxes where fax_from='{frm}'"); sql(f"UPDATE faxes SET fax_time=NOW() - INTERVAL {days} DAY WHERE fax_id={old[frm]}")
    AC = sql("select client_id from clients where client_name like 'Acme%'"); inbound('4125554113'); poll(); poll(); old['x'] = sql("select fax_id from faxes where fax_from='4125554113'"); sql(f"UPDATE faxes SET fax_time=NOW() - INTERVAL 400 DAY, fax_client_id={AC} WHERE fax_id={old['x']}")
    dana.goto(BASE + '/inbox.php'); check('kept forever by default', 'kept here for' not in dana.inner_text('main'))
    n = sql(f'select count(*) from faxes where fax_client_id={SMITH} and fax_file is not null and fax_time < NOW() - INTERVAL 30 DAY'); t = form('30')
    check('shorter: says how many go, and when', f'{n} stored fax documents are older than 30 days and will be removed shortly after midnight' in t, t[:300]); check('shown in the list, and in the audit log', 'Documents kept 30 days' in t and 'documents kept 30 days' in sql("select log_details from audit_log where log_action='client_updated' order by log_id desc limit 1"))
    dana.goto(BASE + '/inbox.php'); check('their people are told', 'kept here for 30 days' in dana.inner_text('main')); dana.goto(BASE + f"/fax.php?id={old['4125554111']}"); check('and when a fax goes', 'Kept until' in dana.inner_text('.fax-details'.replace('.', '.')) or 'KEPT UNTIL' in dana.inner_text('.fax-details').upper())
    admin.goto(BASE + '/inbox.php'); check('admins: no period for everyone, so no notice', 'kept' not in admin.inner_text('main').lower().split('from')[0]); admin.goto(BASE + f'/inbox.php?client={SMITH}'); check('admins looking at one client see its period', 'kept here for 30 days' in admin.inner_text('main'))
    has = lambda k: sql(f'select fax_file is not null from faxes where fax_id={old[k]}') == '1'
    sql("DELETE FROM settings WHERE setting_key='housekeeping_date'"); poll()
    check('cleanup: past 30 days gone, newer kept, other clients kept', not has('4125554110') and has('4125554111') and not has('4125554112') and has('x'))
    check('logged for the client', sql(f"select log_client_id from audit_log where log_action='retention_purge' order by log_id desc limit 1") == SMITH)
    # A setting for everyone, and a client that keeps forever
    set_config('retention_days', 5)
    try:
        form('0'); sql("DELETE FROM settings WHERE setting_key='housekeeping_date'"); poll(); check('0 is forever, whatever everyone else has', has('4125554111') and not has('x') and sql(f'select client_retention_days from clients where client_id={SMITH}') == '0')
        dana.goto(BASE + '/inbox.php'); check('so their people see no notice', 'kept here for' not in dana.inner_text('main')); admin.goto(BASE + '/inbox.php'); check('admins: the period for everyone, with the exception', 'kept for 5 days, unless a client has its own' in admin.inner_text('main'))
        t = form(''); check('empty follows everyone again, and warns', sql(f'select client_retention_days is null from clients where client_id={SMITH}') == '1' and 'older than 5 days' in t, t[:200])
    finally:
        set_config('retention_days', 0)

    # ================ Audit log
    sql(f"INSERT INTO audit_log (log_user_id, log_client_id, log_fax_id, log_action, log_details, log_ip, log_created_at) SELECT user_id, user_client_id, {a}, 'fax_viewed', '=HYPERLINK(1)', '1.2.3.4', NOW() - INTERVAL 45 DAY FROM users WHERE user_email='{DANA[0]}'")
    dana.goto(BASE + f'/fax.php?id={a}'); admin.goto(BASE + f'/fax.php?id={a}'); admin.click('main [data-bs-toggle=menu]'); admin.click('text=Who opened it'); admin.wait_for_load_state(); t = admin.inner_text('main')
    check('one fax\'s history from its page', f'Only fax #{a}' in t and 'Dana' in t and 'Fax opened' in t); admin.screenshot(path='shots/j5_audit.png')
    def table(q): return list(csv.reader(io.StringIO(get(admin, '/admin/audit.php?csv=1&' + q).text())))
    r = get(admin, f'/admin/audit.php?csv=1&client={SMITH}'); rows = list(csv.reader(io.StringIO(r.text()))); n = int(sql(f'select count(*) from audit_log where log_client_id={SMITH}'))
    check('CSV for one client: named after it, all of its rows', 'fax-audit-smith-dental-' in r.headers['content-disposition'] and len(rows) - 1 == n and {x[5] for x in rows[1:]} == {'Smith Dental'}, (len(rows), n, r.headers.get('content-disposition')))
    rows = table(f'fax={a}'); v = [x for x in rows if x[4] == 'Fax opened']; check('who opened a fax: name, email, numbers, address', ['Dana' in x[1] and x[2] == DANA[0] and x[8] == '(412) 555-4102' and x[9] == '(412) 555-0101' for x in v if x[2] == DANA[0]] and any(x[10] == '1.2.3.4' for x in v), rows[:4])
    check('text that would run as a formula is made safe', any(x[6] == "'=HYPERLINK(1)" for x in rows)); check('dates narrow it down', not any(x[10] == '1.2.3.4' for x in table(f'fax={a}&date=30d')) and len(table(f'fax={a}&from={datetime.date.today() - datetime.timedelta(days=46)}&to={datetime.date.today() - datetime.timedelta(days=44)}')) == 2)
    admin.goto(BASE + '/admin/audit.php'); admin.select_option('#dateRange', '7d'); admin.wait_for_url('**date=7d**'); check('date filter on the page', admin.input_value('#dateRange') == '7d')
    sql(f"INSERT INTO audit_log (log_action, log_created_at, log_ip) SELECT 'bulk_test', NOW(), '9.9.9.9' FROM audit_log a JOIN audit_log b JOIN audit_log c LIMIT 5200"); check('a long log comes out whole', len(table('action=bulk_test')) == 5201); sql("DELETE FROM audit_log WHERE log_action='bulk_test'")
    check('downloading it is logged', sql("select count(*) from audit_log where log_action='audit_downloaded'") != '0'); check('admins only', get(dana, '/admin/audit.php?csv=1').status == 403)
    r = get(admin, '/admin/usage.php?csv=1'); check('usage CSV still works', r.text().startswith('Month,Client'))
    check('no script errors', not (dana.errors + admin.errors), dana.errors + admin.errors); b.close()
sql("UPDATE clients SET client_retention_days=NULL")
done()
