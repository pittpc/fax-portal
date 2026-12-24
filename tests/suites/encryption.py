"""Encrypted faxes."""
from lib import *
sql("DELETE FROM faxes WHERE fax_file='faxes/seed.pdf'") # planted by other suites, with no file behind them
import glob, hashlib, shutil, time, zipfile, io
ST = APP + '/storage'; KEY = ST + '/secret.key'
sql("DELETE FROM login_attempts; UPDATE clients SET client_encrypt_faxes=0, client_allow_attachments=1, client_require_two_step=0, client_quota=NULL")
sql("DELETE FROM faxes WHERE fax_from LIKE '41255537%' OR fax_to LIKE '41255537%'")
SMITH = sql("select client_id from clients where client_name='Smith Dental'")
pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
sql(f"UPDATE users SET user_attach_pdf=1, user_notify_received=1 WHERE user_email='{DANA[0]}'; UPDATE users SET user_password_hash='{pw}' WHERE user_email='bill@smithdental.test'")
st = json.load(open('skyetel/state.json')); st['faxes'] = []; json.dump(st, open('skyetel/state.json', 'w'))
def clearmail():
    for d in ('cur', 'new'):
        for f in os.listdir('mail/' + d): os.remove(f'mail/{d}/{f}')
clearmail(); poll()
row = lambda i: dict(zip(('file', 'enc', 'size'), sql(f"select fax_file, fax_encrypted, fax_file_size from faxes where fax_id={i}").split('\t')))
raw = lambda i: open(f"{ST}/{row(i)['file']}", 'rb').read()
sha = lambda b: hashlib.sha256(b).hexdigest()
status = lambda: json.loads(php('echo json_encode(portalStatus());'))
plain_left = lambda: [f for f in glob.glob(ST + '/tmp/**/*', recursive=True) if os.path.isfile(f)]
with sync_playwright() as p:
    b = chrome(p)
    dana = login(b, *DANA); admin = login(b, *ADMIN); admin.on('dialog', lambda d: d.accept()); dana.on('dialog', lambda d: d.accept())
    get = lambda page, i, q='': page.context.request.get(BASE + f'/file.php?id={i}{q}')
    A = inbound('4125553701', pages=3); ata('4125550101', '4125553702'); poll(); poll()

    a = sql("select fax_id from faxes where fax_from='4125553701'")
    check('off by default: stored as a plain PDF, attached to the email', raw(a)[:4] == b'%PDF' and row(a)['enc'] == '0' and mails(DANA[0], '555-3701')[0]['files'], mails(DANA[0], '555-3701')[:1])
    before = {i: sha(get(admin, i).body()) for i in sql("select fax_id from faxes where fax_file is not null and fax_deleted_at is null").split()}
    gone = {i: sha(raw(i)) for i in sql("select fax_id from faxes where fax_file is not null and fax_deleted_at is not null").split()} # deleted by hand in another suite, file kept
    n = int(sql(f"select count(*) from faxes where fax_client_id={SMITH} and fax_file is not null"))
    def form(on):
        admin.goto(BASE + '/admin/clients.php'); r = admin.locator('tr', has_text='Smith Dental'); r.locator('button[aria-label=Actions]').click(); r.locator('button', has_text='Edit').click(); admin.wait_for_selector('#clientModal[open]')
        admin.set_checked('#clientEncrypt', on)
    # ================ Turning it on
    form(True); admin.wait_for_timeout(300)
    check('says to back up the key, and where it is', admin.is_visible('#clientEncryptWarning') and KEY in admin.inner_text('#clientEncryptWarning'))
    check('email attachments greyed out, with why', admin.is_disabled('#clientAttachments') and admin.is_visible('#clientAttachmentsOff'))
    admin.locator('#clientEncrypt').scroll_into_view_if_needed(); admin.screenshot(path='shots/f1_switch.png')
    admin.click('#clientModal button[type=submit]'); admin.wait_for_load_state(); t = admin.inner_text('main')
    check('saved, says how many will be encrypted', f'{n} stored faxes will be encrypted' in t and f'Encrypting stored faxes, {n} to go' in t, t[:300]); admin.screenshot(path='shots/f2_clients.png')
    check('attachment choice kept for later', sql(f'select client_allow_attachments from clients where client_id={SMITH}') == '1')
    check('opens meanwhile', sha(get(dana, a).body()) == before[a])
    old = {i: row(i)['file'] for i in before}
    log = poll(); ids = sql(f"select fax_id from faxes where fax_client_id={SMITH} and fax_file is not null").split()
    check('the next check encrypts them all', f'{n} stored faxes converted' in log and all(row(i)['enc'] == '1' and raw(i)[:4] == b'PFX1' and row(i)['file'].endswith('.pdf.enc') for i in ids), log)
    check('nothing readable left: no plain copies, no PDF text inside', not any(os.path.exists(f'{ST}/{old[i]}') for i in ids) and not any(b'%PDF' in raw(i) or b'endobj' in raw(i) for i in ids) and not plain_left(), plain_left())
    check('other clients\' stay plain', all(row(i)['enc'] == '0' and raw(i)[:4] == b'%PDF' for i in before if i not in ids) and len(before) > len(ids), (len(before), len(ids)))
    check('every one opens exactly as before', all(sha(get(admin, i).body()) == before[i] for i in ids if i in before))
    check('audit has the change and the finish', 'stored faxes encrypted' in sql("select log_details from audit_log where log_action='client_updated' order by log_id desc limit 1") and sql("select count(*) from audit_log where log_action='faxes_converted' and log_details like 'All stored faxes are now encrypted for Smith%'") == '1')
    check('later checks have nothing to do', 'converted' not in poll())
    # ================ Everyday use
    r = get(dana, a); check('right type and size, not kept by the browser', r.headers['content-type'] == 'application/pdf' and int(r.headers['content-length']) == len(r.body()) == int(row(a)['size']) and 'no-store' in r.headers['cache-control'])
    r = get(dana, a, '&dl=1'); check('download works', 'attachment' in r.headers['content-disposition'] and sha(r.body()) == before[a])
    dana.goto(BASE + f'/fax.php?id={a}'); check('fax page says it\'s encrypted', 'Encrypted' in dana.inner_text('.fax-details') and 'skyetel' not in dana.content().lower()); dana.screenshot(path='shots/f3_fax.png')
    clearmail(); inbound('4125553703', pages=2); poll(); poll(); c = sql("select fax_id from faxes where fax_from='4125553703'"); m = mails(DANA[0], '555-3703')
    check('new faxes are encrypted as they arrive', row(c)['enc'] == '1' and raw(c)[:4] == b'PFX1' and not plain_left())
    check('emailed with a link, not the fax', len(m) == 1 and not m[0]['files'] and 'attached' not in m[0]['text'])
    dana.goto(BASE + '/account.php'); check('My account doesn\'t offer attaching', dana.locator('[name=attach_pdf]').count() == 0)
    dana.goto(BASE + '/send.php'); dana.fill('#to', '4125553704'); dana.set_input_files('#files', PDF); dana.uncheck('#cover'); dana.click('#sendButton'); dana.wait_for_load_state()
    s = sql("select fax_id from faxes where fax_to='4125553704'"); sent = json.load(open('skyetel/state.json'))['faxes'][-1]
    check('sent faxes: stored encrypted, Skyetel gets a real PDF', 'on its way' in dana.inner_text('main') and row(s)['enc'] == '1' and get(dana, s).body()[:4] == b'%PDF' and not plain_left(), str(sent)[:300])
    up = [f for f in glob.glob('skyetel/**/*', recursive=True) if os.path.isfile(f) and open(f, 'rb').read(4) == b'PFX1']; check('nothing encrypted was sent out', not up, up)
    P = int(sql(f'select fax_pages from faxes where fax_id={s}')); check('page count right', P > 0)
    dana.goto(BASE + f'/send.php?forward={a}'); dana.fill('#to', '4125553705'); dana.uncheck('#cover'); dana.click('#sendButton'); dana.wait_for_load_state(); f = sql("select fax_id from faxes where fax_to='4125553705'")
    check('forwarding works', f and sql(f'select fax_pages from faxes where fax_id={f}') == '2' and not plain_left(), dana.inner_text('main')[:200])
    sql(f"UPDATE faxes SET fax_status='failed' WHERE fax_id={s}"); dana.goto(BASE + f'/fax.php?id={s}'); dana.click('button:has-text("Send again")'); dana.wait_for_load_state(); check('sending again works', 'Sending it again' in dana.inner_text('main') and not plain_left())
    tk = dana.get_attribute('[name=csrf]', 'value')
    r = dana.context.request.post(BASE + '/fax_bulk.php', form={'csrf': tk, 'action': 'print', 'ids[]': a}); check('print one', sha(r.body()) == before[a])
    import requests as rq; jar = {k['name']: k['value'] for k in dana.context.cookies()}
    r = rq.post(BASE + '/fax_bulk.php', data=[('csrf', tk), ('action', 'print'), ('ids[]', a), ('ids[]', c)], cookies=jar, proxies=NP); open('tmp/j.pdf', 'wb').write(r.content)
    check('print two as one', subprocess.run(['qpdf', '--show-npages', 'tmp/j.pdf'], capture_output=True, text=True).stdout.strip() == '4')
    r = rq.post(BASE + '/fax_bulk.php', data=[('csrf', tk), ('action', 'download'), ('ids[]', a), ('ids[]', c)], cookies=jar, proxies=NP); z = zipfile.ZipFile(io.BytesIO(r.content))
    check('ZIP holds real PDFs', len(z.namelist()) == 2 and all(z.read(x)[:4] == b'%PDF' for x in z.namelist())); check('no decrypted copies left behind', not plain_left(), plain_left())
    # A crash's leftovers
    os.makedirs(ST + '/tmp/open-dead', exist_ok=True); open(ST + '/tmp/open-dead/1.pdf', 'w').write('x'); os.utime(ST + '/tmp/open-dead', (1, 1)); poll(); check('leftovers from a crash are cleared', not os.path.exists(ST + '/tmp/open-dead'))
    # Sizes around the 64 KB pieces
    big = {}
    for size in (0, 1, 65535, 65536, 65537, 131072, 1500000):
        open('tmp/x.bin', 'wb').write(b'%PDF' [:min(4, size)] + os.urandom(max(0, size - 4)))
        big[size] = php(f'@unlink("tmp/x.enc"); @unlink("tmp/x.out"); encryptFaxFile("tmp/x.bin","tmp/x.enc",7); decryptFaxFile("tmp/x.enc","tmp/x.out",7); echo faxPlainSize("tmp/x.enc"), hash_file("sha256","tmp/x.bin") === hash_file("sha256","tmp/x.out") ? "ok" : "bad";')
    check('any size comes back the same', all(v == f'{k}ok' for k, v in big.items()), big)
    # ================ Damage
    def tamper(data): open('tmp/t.enc', 'wb').write(data); return php('try { @unlink("tmp/t.out"); decryptFaxFile("tmp/t.enc","tmp/t.out",7); echo "opened"; } catch (RuntimeException $e) { echo $e->getMessage(), is_file("tmp/t.out") ? " LEFT" : ""; }')
    e = open('tmp/x.enc', 'rb').read(); P1 = 65536 + 17
    res = [tamper(e[:200000] + bytes([e[200000] ^ 1]) + e[200001:]), tamper(e[:28 + P1 * 3]), tamper(e[:28 + P1] + e[28 + P1 * 2:]), tamper(e + b'x'), tamper(e[:20]), tamper(e[:4]), tamper(e[:-1])]
    check('changed, cut short, missing piece, added to: refused', all('damaged' in x and 'LEFT' not in x for x in res), res)
    check('a file under another fax\'s id is refused', 'damaged' in php('try { @unlink("tmp/t.out"); decryptFaxFile("tmp/x.enc","tmp/t.out",8); echo "opened"; } catch (RuntimeException $e) { echo $e->getMessage(); }'))
    fa = f"{ST}/{row(a)['file']}"; good = open(fa, 'rb').read(); open(fa, 'wb').write(good[:100] + bytes([good[100] ^ 1]) + good[101:])
    r = get(dana, a); check('damaged one: error, not a broken PDF', r.status == 500 and 'can\'t be opened right now' in r.text() and 'damaged' not in r.text() and 'damaged' in get(admin, a).text()); open(fa, 'wb').write(good)
    # ================ The key goes missing
    check('monitoring: fine', status()['encryption_key_missing'] == 0)
    shutil.move(KEY, 'tmp/secret.key.bak')
    s1 = status(); check('key gone: monitoring says critical', s1['status'] == 'critical' and s1['encryption_key_missing'] == 1 and 'The key for encrypted faxes is missing or wrong' in s1['problems'], s1)
    admin.goto(BASE + '/admin/system.php'); check('System status names the file', KEY + ' is missing' in admin.inner_text('main')); admin.screenshot(path='shots/f4_status.png', full_page=True)
    admin.goto(BASE + '/'); check('dashboard says so', 'key for encrypted faxes is missing' in admin.inner_text('main'))
    r = get(dana, a); check('opening: plain words for the client, no file names', r.status == 500 and 'Example IT' in r.text() and 'secret' not in r.text(), r.text()[:200])
    dana.goto(BASE + '/send.php'); dana.fill('#to', '4125553706'); dana.set_input_files('#files', PDF); dana.click('#sendButton'); dana.wait_for_load_state()
    check('sending: refused before anything is recorded', 'can\'t be sent right now' in dana.inner_text('main') and sql("select count(*) from faxes where fax_to='4125553706'") == '0', dana.inner_text('main')[:200])
    inbound('4125553707'); acme = sql("select number_digits from fax_numbers join clients on client_id=number_client_id where client_name like 'Acme%' limit 1"); st = json.load(open('skyetel/state.json')); inbound('4125553708', to=acme) if 'to' in inbound.__code__.co_varnames else None
    log = poll(); k = sql("select concat(fax_id,' ',fax_download_attempts,' ',fax_file is null) from faxes where fax_from='4125553707'").split()
    check('new faxes wait without using up tries', k[1:] == ['0', '1'] and 'being downloaded' in (log + (sql("select setting_value from settings where setting_key='poll_last_error'") or '')), (k, log))
    php('try { encryptSecret("x"); } catch (RuntimeException $e) {}'); check('no new key is ever made', not os.path.exists(KEY))
    admin.goto(BASE + '/admin/settings.php?tab=email'); admin.fill('[name=mail__smtp_pass]', 'secret123'); admin.click('main button[type=submit]:has-text("Save")'); admin.wait_for_load_state(); check('saving a password says why it can\'t', 'Put it back from a backup' in admin.inner_text('main'), admin.inner_text('main')[:300])
    open(KEY, 'w').write('ab' * 32); check('a different key is noticed', 'isn\'t the key' in php('echo faxKeyProblem();'))
    form(False); admin.click('#clientModal button[type=submit]'); admin.wait_for_load_state(); check('can\'t be turned off with the wrong key', 'Nothing was saved' in admin.inner_text('main') and sql(f'select client_encrypt_faxes from clients where client_id={SMITH}') == '1')
    open(KEY, 'w').write('nonsense'); check('a damaged key is noticed', 'is damaged' in php('echo faxKeyProblem();'))
    shutil.move('tmp/secret.key.bak', KEY); poll(); poll()
    check('key back: carries on by itself', row(k[0])['enc'] == '1' and status()['encryption_key_missing'] == 0 and get(dana, a).status == 200 and sql("select setting_value from settings where setting_key='poll_last_error'") in ('', 'NULL'), sql("select setting_value from settings where setting_key='poll_last_error'"))
    # Key kept elsewhere
    os.makedirs('tmp/private', exist_ok=True); C = lambda c: php(f'configSet("secret_key_path", "{WORK}/tmp/private/secret.key"); {c}')
    check('path set but not moved yet: says to move it', f'Move it to {WORK}/tmp/private/secret.key' in C('echo faxKeyProblem();')); shutil.move(KEY, 'tmp/private/secret.key'); check('moved: works', C(f'echo faxKeyProblem() ?? "fine", decryptSecret(encryptSecret("abc"));') == 'fineabc'); shutil.move('tmp/private/secret.key', KEY)
    # ================ Odd ones
    os.rename(fa, fa + '.gone'); sql(f"UPDATE clients SET client_encrypt_faxes=0 WHERE client_id={SMITH}"); log = poll(); admin.goto(BASE + '/admin/system.php')
    check('one file missing: the rest still go, and it\'s named', 'converted, 1 left' in log and f'Fax {a}: its file is missing' in admin.inner_text('main'), log)
    os.rename(fa + '.gone', fa); log2 = poll(); ids = sql(f"select fax_id from faxes where fax_client_id={SMITH} and fax_file is not null").split()
    check('turned off: all plain again and the same as at first', all(raw(i)[:4] == b'%PDF' and row(i)['enc'] == '0' for i in ids) and all(sha(raw(i)) == (before | gone)[i] for i in (before | gone) if i in ids) and not glob.glob(ST + '/faxes/**/*.enc', recursive=True), {'log': log, 'log2': log2, 'notplain': [(i, row(i), raw(i)[:4]) for i in ids if raw(i)[:4] != b'%PDF' or row(i)['enc'] != '0'], 'changed': [(i, row(i)) for i in before if i in ids and sha(raw(i)) != before[i]], 'gone': gone, 'enc': glob.glob(ST + '/faxes/**/*.enc', recursive=True)})
    check('and attaching is back as it was', 'name="attach_pdf"' in (dana.goto(BASE + '/account.php'), dana.content())[1])
    # A number given to an encrypted client brings its faxes along
    sql(f"UPDATE faxes SET fax_client_id=NULL WHERE fax_id={a}; UPDATE clients SET client_encrypt_faxes=1 WHERE client_id={SMITH}"); poll(); check('faxes nobody owns stay plain', row(a)['enc'] == '0')
    sql(f'UPDATE faxes SET fax_client_id={SMITH} WHERE fax_id={a}'); poll(); check('and are encrypted once they\'re the client\'s', row(a)['enc'] == '1' and sha(get(admin, a).body()) == before[a])
    dana.goto(BASE + f'/fax.php?id={a}'); path = f"{ST}/{row(a)['file']}"; dana.click('main [data-bs-toggle=menu], main [aria-label="More"]'); dana.click('button:has-text("Delete")'); dana.wait_for_load_state(); check('deleting removes the file', not os.path.exists(path))
    # Many: a batch ends on time and picks up again
    src = sql(f"select concat(fax_file) from faxes where fax_client_id<>{SMITH} and fax_file is not null limit 1")
    t0 = time.time(); left = php(f'convertStoredFaxes(0); echo array_sum(faxesToConvert());'); check('a batch stops when its time is up', time.time() - t0 < 5)
    check('no script errors', not (dana.errors + admin.errors), dana.errors + admin.errors)
    b.close()
sql("UPDATE clients SET client_encrypt_faxes=0"); poll()
done()
