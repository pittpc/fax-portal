"""A second fax provider next to Skyetel."""
from lib import *
import glob, shutil, datetime, atexit
FILE = APP + '/src/providers/AcmeProvider.php'
atexit.register(lambda: os.path.exists(FILE) and os.remove(FILE))
for f in glob.glob('acme/acme*'): os.remove(f)
now = lambda: datetime.datetime.now().astimezone().isoformat()
def acme(fn):
    d = json.load(open('acme/acme.json')); fn(d); json.dump(d, open('acme/acme.json', 'w'))
json.dump({'faxes': [], 'sent': [], 'numbers': [{'id': 'num-Aa1', 'digits': '4125557711', 'fax': True, 'note': 'Back office'}, {'id': 'num-Bb2', 'digits': '4125557722', 'fax': False}]}, open('acme/acme.json', 'w'))
os.chmod('acme/acme.json', 0o666)
SMITH = sql("select client_id from clients where client_name='Smith Dental'")
sql("DELETE FROM login_attempts; DELETE FROM settings WHERE setting_key LIKE 'cfg.acme%'; UPDATE clients SET client_quota=NULL, client_encrypt_faxes=0")
sql(f"UPDATE users SET user_notify_received=1, user_notify_sent=1, user_notify_problems=1 WHERE user_email='{DANA[0]}'; DELETE un FROM user_numbers un JOIN users u USING (user_id) WHERE u.user_email='{DANA[0]}'")
def came_in(i, frm='4125558881', to='4125557711', **k):
    shutil.copy(PDF, f'acme/acme_{i}.pdf'); acme(lambda d: d['faxes'].append({'uuid': i, 'way': 'inbound', 'src': frm, 'dst': to, 'state': 'done', 'pages': 2, 'at': now(), 'price': 0.03, **k}))
fx = lambda i, c='fax_id': sql(f"select {c} from faxes where fax_provider='acme' and fax_remote_id='{i}'")
clean = lambda t: 'skyetel' not in t.lower() and 'acme' not in t.lower()
def pages(p, links): return [x for x in links if p.context.request.get(BASE + x).status != 200]
with sync_playwright() as p:
    b = chrome(p)
    admin = login(b, *ADMIN); admin.on('dialog', lambda d: d.accept()); dana = login(b, *DANA); dana.on('dialog', lambda d: d.accept())
    admin.goto(BASE + '/admin/settings.php'); tabs = admin.locator('.list-group-item-action').all_inner_texts()
    check('only Skyetel at first', 'Acme Fax' not in ' '.join(tabs) and 'Skyetel' in ' '.join(tabs))
    admin.goto(BASE + '/admin/numbers.php'); check('one provider: nothing to pick', admin.locator('#numberProvider').count() == 0 and admin.locator('#editProvider').count() == 0)
    # ================ Dropping the file in
    shutil.copy(TESTS + '/AcmeProvider.php', FILE)
    admin.goto(BASE + '/admin/settings.php?tab=acme'); check('its own Settings tab', admin.inner_text('.list-group-item-action.active').strip() == 'Acme Fax' and admin.is_visible('text=API token')); admin.screenshot(path='shots/h1_settings.png')
    admin.goto(BASE + '/admin/system.php'); check('not used until it\'s filled in', 'Checking Skyetel for faxes' in admin.inner_text('main') and 'Acme' not in admin.inner_text('main') and 'acme' not in poll())
    def token(t):
        admin.goto(BASE + '/admin/settings.php?tab=acme'); admin.fill('[name=acme__token]', t); admin.click('main button:has-text("Save")'); admin.wait_for_load_state()
    token('tok_wrong'); check('token saved encrypted', sql("select setting_value like '\"enc:%' from settings where setting_key='cfg.acme.token'") == '1')
    admin.click('button:has-text("Test Acme Fax")'); admin.wait_for_load_state(); check('test says what\'s wrong', 'Acme Fax test failed: Acme Fax said: bad token' in admin.inner_text('main'))
    token('tok_right'); admin.click('button:has-text("Test Acme Fax")'); admin.wait_for_load_state(); check('test works', 'Acme Fax answered. 2 numbers.' in admin.inner_text('main'))
    admin.goto(BASE + '/admin/system.php'); t = admin.inner_text('main'); check('System status has both', 'Checking Skyetel and Acme Fax for faxes' in t and 'Acme Fax region' in t and 'Newest Skyetel fax id seen' in t); admin.screenshot(path='shots/h2_system.png')
    admin.click('button:has-text("Test Skyetel and Acme Fax")'); admin.wait_for_load_state(); t = admin.inner_text('main'); check('both tested at once', 'Skyetel answered.' in t and 'Acme Fax answered.' in t)
    # ================ Numbers
    def add(digits, provider=None):
        admin.goto(BASE + '/admin/numbers.php'); admin.click('button:has-text("Add a number")'); admin.wait_for_selector('#addNumberModal[open]')
        if provider: admin.select_option('#numberProvider', label=provider)
        admin.wait_for_function("document.querySelectorAll('#providerNumber option').length > 2"); return admin.locator('#providerNumber option', has_text=digits).first
    o = add('(412) 555-0101'); check('Skyetel\'s numbers first', o.count() == 1 and admin.locator('#providerNumber option', has_text='555-7711').count() == 0)
    o = add('(412) 555-7722', 'Acme Fax'); names = set(admin.locator('#addNumberForm [data-provider-name]').all_text_contents())
    check('picking Acme loads its numbers and changes the words', o.count() == 1 and admin.locator('#providerNumber option', has_text='555-0101').count() == 0 and names == {'Acme Fax'}, names)
    admin.select_option('#providerNumber', o.get_attribute('value')); check('offers to turn fax on', admin.is_visible('#enableFaxWrap')); admin.screenshot(path='shots/h3_add.png')
    admin.select_option('#addNumberForm [name=client_id]', label='Smith Dental'); admin.click('#addNumberForm button[type=submit]'); admin.wait_for_load_state()
    check('added, fax turned on there', 'Acme Fax fax is turned on for it' in admin.inner_text('main') or 'Acme Fax' in admin.inner_text('.alert.theme-success'), admin.inner_text('main')[:300])
    check('stored with its provider and id', sql("select concat(number_provider,' ',number_remote_id) from fax_numbers where number_digits='4125557722'") == 'acme num-Bb2' and json.load(open('acme/acme.json'))['numbers'][1]['fax'])
    o = add('(412) 555-7711', 'Acme Fax'); admin.select_option('#providerNumber', o.get_attribute('value')); check('label from the provider, no fax offer', admin.input_value('#addNumberForm [name=number_label]') == 'Back office' and not admin.is_visible('#enableFaxWrap'))
    admin.select_option('#addNumberForm [name=client_id]', label='Smith Dental'); admin.click('#addNumberForm button[type=submit]'); admin.wait_for_load_state()
    t = admin.locator('tr', has_text='555-7711').inner_text(); check('the list says which', 'Acme Fax' in t and 'Skyetel' in admin.locator('tr', has_text='555-0101').inner_text()); admin.screenshot(path='shots/h4_numbers.png')
    # ================ Coming in
    came_in('fx_AbC'); came_in('fx_abc', '4125558882'); came_in('1001', '4125558883'); s = inbound('4125558884'); log = poll()
    check('both are checked', 'poll acme: 3 new' in log and 'poll skyetel: 1 new' in log, log); poll()
    check('received, downloaded, for the right client', fx('fx_AbC', "concat(fax_status,' ',fax_client_id,' ',fax_file is not null,' ',fax_pages)") == f'received {SMITH} 1 2', fx('fx_AbC', "concat(fax_status,' ',fax_client_id,' ',fax_file is not null,' ',fax_pages)"))
    check('ids that differ only in case are two faxes', fx('fx_AbC') != fx('fx_abc') and fx('fx_abc') != '')
    check('the same id at two providers is two faxes', fx('1001') != '' and sql("select count(*) from faxes where fax_remote_id='1001'") in ('1', '2') and fid(s) != '')
    m = mails(DANA[0], '555-8881'); check('emailed, no carrier named', len(m) == 1 and clean(m[0]['html']), m[:1])
    poll(); check('nothing new, nothing twice', sql("select count(*) from faxes where fax_provider='acme'") == '3')
    i = fx('fx_AbC'); dana.goto(BASE + f'/fax.php?id={i}'); check('opens for the client, no carrier named', dana.context.request.get(BASE + f'/file.php?id={i}').body()[:4] == b'%PDF' and clean(dana.content()))
    # ================ Going out
    num = sql("select number_id from fax_numbers where number_digits='4125557711'")
    def send(page, frm, to):
        page.goto(BASE + '/send.php'); page.select_option('#number_id', frm); page.fill('#to', to); page.set_input_files('#files', PDF); page.uncheck('#cover'); page.click('#sendButton'); page.wait_for_load_state(); return page.inner_text('main')
    t = send(dana, num, '4125556611'); d = json.load(open('acme/acme.json')); sid = d['sent'][-1]
    check('sent through Acme, its id kept right away', 'on its way' in t and fx(sid, 'fax_status') == 'sending' and open(f'acme/acme_{sid}.pdf', 'rb').read(4) == b'%PDF', t[:200])
    n = len(json.load(open('skyetel/state.json'))['faxes']); send(dana, sql("select number_id from fax_numbers where number_digits='4125550101'"), '4125556612')
    check('Skyetel numbers still go through Skyetel', len(json.load(open('skyetel/state.json'))['faxes']) == n + 1 and sql("select fax_provider from faxes where fax_to='4125556612'") == 'skyetel')
    acme(lambda d: next(x for x in d['faxes'] if x['uuid'] == sid).update(state='done', pages=2, price=0.05)); poll()
    check('delivered, one fax, emailed', fx(sid, 'fax_status') == 'delivered' and sql("select count(*) from faxes where fax_to='4125556611'") == '1' and len(mails(DANA[0], 'delivered to (412) 555-6611')) == 1)
    t = send(dana, num, '4125579999'); f = sql("select fax_id from faxes where fax_to='4125579999'")
    check('refused: the client reads plain words', sql(f'select fax_status from faxes where fax_id={f}') == 'failed' and clean(dana.content()) and 'fax service' in t, t[:300])
    admin.goto(BASE + f'/fax.php?id={f}'); check('the admin reads Acme\'s', 'Acme Fax said' in admin.inner_text('main'), admin.inner_text('main')[:500]); admin.screenshot(path='shots/h5_failed.png')
    send(dana, num, '4125556613'); sid2 = json.load(open('acme/acme.json'))['sent'][-1]; acme(lambda d: next(x for x in d['faxes'] if x['uuid'] == sid2).update(state='error', reason='Acme Fax: line busy', info='Submitted by Acme ATA')); poll()
    check('failed later: read from its words', php(f'echo faxCause(one("SELECT * FROM faxes WHERE fax_remote_id = ?", ["{sid2}"]));') == 'busy' and clean(mails(DANA[0], "555-6613")[0]['html']))
    check('Skyetel\'s fax machine rules aren\'t used on it', php(f'var_export(isMachineHandoff(one("SELECT * FROM faxes WHERE fax_remote_id = ?", ["{sid2}"])));') == 'false' and fx(sid2, 'fax_deleted_at is null') == '1')
    t = php('echo carrierless("Acme Fax\'s server said the Acme Fax portal is down. Skyetel is up. acme");'); check('every carrier\'s name is taken out', clean(t), t)
    # ================ Debug view
    admin.goto(BASE + f'/admin/fax_debug.php?id={i}'); t = admin.inner_text('main'); check('debug: its live record', 'Acme Fax\'s record, live' in t and 'fx_AbC' in t and 'Matches what\'s stored here' in t and 'Skyetel' not in t, t[:900]); admin.screenshot(path='shots/h6_debug.png')
    acme(lambda d: next(x for x in d['faxes'] if x['uuid'] == 'fx_AbC').update(pages=5)); admin.reload(); check('debug: shows what differs', 'Different from' in admin.inner_text('main'))
    admin.click('button:has-text("Check with Acme Fax now")'); admin.wait_for_load_state(); check('debug: check now', 'Checked with Acme Fax: updated' in admin.inner_text('main') and fx('fx_AbC', 'fax_pages') == '5')
    # ================ One of them down
    acme(lambda d: d.update(down=1)); s = inbound('4125558885'); log = poll()
    check('Acme down: Skyetel carries on, and it\'s said', fid(s) != '' and 'poll acme: Could not reach Acme Fax' in log, log)
    admin.goto(BASE + '/admin/system.php'); check('System status opens and shows the error', 'Could not reach Acme Fax' in admin.inner_text('main')); acme(lambda d: d.pop('down')); poll()
    # ================ Moving a number
    old = sql("select fax_id from faxes where fax_to='4125556612'"); admin.goto(BASE + '/admin/numbers.php'); r = admin.locator('tr', has_text='555-0101'); r.locator('button[aria-label=Actions]').click(); r.locator('button', has_text='Edit').click(); admin.wait_for_selector('#editNumberModal[open]')
    check('edit shows where it is now', admin.input_value('#editProvider') == 'skyetel'); admin.select_option('#editProvider', 'acme'); admin.screenshot(path='shots/h7_move.png'); admin.click('#editNumberModal button[type=submit]'); admin.wait_for_load_state()
    check('moved, and in the audit log', sql("select number_provider from fax_numbers where number_digits='4125550101'") == 'acme' and 'moved from Skyetel to Acme Fax' in sql("select log_details from audit_log where log_action='number_updated' order by log_id desc limit 1"))
    send(dana, sql("select number_id from fax_numbers where number_digits='4125550101'"), '4125556614'); poll()
    check('new faxes go through Acme, past ones stay Skyetel\'s', sql("select fax_provider from faxes where fax_to='4125556614'") == 'acme' and sql(f'select fax_provider from faxes where fax_id={old}') == 'skyetel')
    s = inbound('4125558886'); poll(); check('a last one from Skyetel still finds the number', sql(f"select fax_client_id from faxes where fax_id={fid(s)}") == SMITH)
    sql("UPDATE fax_numbers SET number_provider='skyetel' WHERE number_digits='4125550101'")
    # ================ With the rest
    admin.goto(BASE + '/admin/usage.php'); check('usage adds both', 'Cost' in admin.inner_text('thead') and 'Skyetel cost' not in admin.inner_text('thead') and 'Skyetel or Acme Fax reports' in admin.inner_text('main'))
    sql(f'UPDATE clients SET client_encrypt_faxes=1 WHERE client_id={SMITH}'); came_in('fx_enc', '4125558887'); poll(); check('encryption works with it', fx('fx_enc', 'fax_encrypted') == '1' and dana.context.request.get(BASE + f"/file.php?id={fx('fx_enc')}").body()[:4] == b'%PDF'); sql(f'UPDATE clients SET client_encrypt_faxes=0'); poll()
    came_in('fx_new', '4125558888', to='4125557733'); poll(); check('faxes on a number nobody has yet are unassigned', fx('fx_new', 'fax_client_id is null') == '1')
    # ================ Only Acme
    sql("""REPLACE INTO settings VALUES ('cfg.skyetel.sid', '""')"""); admin.goto(BASE + '/admin/system.php'); log = poll()
    check('Skyetel turned off: only Acme is checked, no errors', 'Checking Acme Fax for faxes' in admin.inner_text('main') and 'Skyetel' not in log, log); admin.goto(BASE + '/admin/numbers.php'); check('new numbers are Acme\'s, others say Skyetel', admin.locator('#numberProvider').count() == 0 and 'Skyetel' in admin.locator('tr', has_text='555-0102').inner_text())
    sql("DELETE FROM settings WHERE setting_key='cfg.skyetel.sid'")
    # ================ Not set up any more
    sql("DELETE FROM settings WHERE setting_key='cfg.acme.token'"); came_in('fx_later'); log = poll(); check('Acme turned off: left alone', 'acme' not in log.lower(), log); shots = ['/', '/inbox.php?box=all', '/admin/numbers.php', '/admin/system.php', '/admin/settings.php', '/admin/usage.php', f'/fax.php?id={f}', f'/admin/fax_debug.php?id={f}']
    os.remove(FILE); check('its file gone: every page still opens', pages(admin, shots) == [] and pages(dana, ['/', '/inbox.php?box=all', '/send.php', f'/fax.php?id={i}']) == [], pages(admin, shots))
    t = send(dana, num, '4125556615'); check('sending from its number: refused in plain words', "can't be sent from this number right now" in t and clean(dana.content()) and sql("select count(*) from faxes where fax_to='4125556615'") == '0', t[:300])
    t = send(admin, num, '4125556615'); check('and the admin is told why', 'This number is with Acme' in t, t[:300])
    check('no script errors', not (dana.errors + admin.errors), dana.errors + admin.errors)
    b.close()
sql("DELETE FROM settings WHERE setting_key LIKE 'cfg.acme%' OR setting_key LIKE 'acme%'; DELETE FROM faxes WHERE fax_provider='acme'; DELETE FROM fax_numbers WHERE number_provider='acme'")
done()
