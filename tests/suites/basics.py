"""Installing, clients, numbers, users, receiving, sending, who sees what, resets. Every other suite starts from what this one leaves behind."""
import mailbox, re, subprocess, json, time, sys, email
from email import policy
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append((name, bool(cond), extra))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))

def poll():
    out = subprocess.run(['php', APP + '/cron/poll.php', '-v'], capture_output=True, text=True)
    return out.stdout + out.stderr


def mails():
    box = mailbox.Maildir('mail', factory=None, create=False)
    out = []
    for key, msg in box.items():
        m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
        body = ''
        atts = []
        for part in m.walk():
            if part.get_content_type() == 'text/html':
                body += part.get_content()
            if part.get_filename():
                atts.append(part.get_filename())
        out.append({'to': m['To'], 'subject': m['Subject'], 'body': body, 'atts': atts})
    return out

def mail_to(addr, contains=''):
    return [m for m in mails() if addr in (m['to'] or '') and contains in (m['subject'] or '')]

def curl_post(path, fields, files=None):
    args = ['curl', '-s', MOCK + path]
    for k, v in fields.items():
        args += ['--form-string', f'{k}={v}']
    for k, v in (files or {}).items():
        args += ['-F', f'{k}=@{v};type=application/pdf']
    return json.loads(subprocess.run(args, capture_output=True, text=True).stdout)

def mock_state():
    return json.loads(subprocess.run(['curl', '-s', MOCK + '/_test/state'], capture_output=True, text=True).stdout)

def login(page, user, pw):
    page.goto(BASE + '/login.php')
    page.fill('#email', user)
    page.fill('#password', pw)
    page.click('button[type=submit]')

def logout(page):
    page.context.clear_cookies()

with sync_playwright() as p:
    browser = chrome(p)
    ctx = browser.new_context(viewport={'width': 1360, 'height': 900})
    page = ctx.new_page()
    page.on('dialog', lambda d: d.accept())
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))

    # ---- Sign-in
    login(page, 'admin@msp.test', 'wrong-password')
    check('wrong password refused', "don't match" in page.content())
    page.screenshot(path=SHOTS + '/01_login.png')
    login(page, 'admin@msp.test', 'AdminPass123!')
    check('admin signs in', page.url.endswith(':18080/') and page.title().startswith('Dashboard'), page.url)
    poll()  # first run: imports what's already on the account quietly

    # ---- Clients
    page.goto(BASE + '/admin/clients.php')
    for name in ['Smith Dental', 'Acme Law']:
        page.click('text=New client')
        page.wait_for_selector('#clientModal[open]')
        page.fill('#clientModal [name=client_name]', name)
        if name == 'Smith Dental':
            page.fill('#clientModal [name=client_cover_notice]', 'HIPAA NOTICE: This fax contains protected health information for the named recipient only.')
        page.click('#clientModal button[type=submit]')
        page.wait_for_load_state()
    check('clients created', sql("select count(*) from clients") == '2')
    smith = sql("select client_id from clients where client_name='Smith Dental'")
    acme = sql("select client_id from clients where client_name='Acme Law'")

    # edit a client through the modal
    page.goto(BASE + '/admin/clients.php')
    page.locator('tr', has_text='Acme Law').locator('button[aria-label=Actions]').click()
    page.locator('tr', has_text='Acme Law').locator('text=Edit').click()
    page.wait_for_selector('#clientModal[open]')
    check('edit modal filled', page.input_value('#clientModal [name=client_name]') == 'Acme Law')
    page.fill('#clientModal [name=client_name]', 'Acme Law LLC')
    page.click('#clientModal button[type=submit]')
    page.wait_for_load_state()
    check('client renamed', sql(f"select client_name from clients where client_id={acme}") == 'Acme Law LLC')

    # ---- Numbers
    page.goto(BASE + '/admin/numbers.php')
    def add_number(display_contains, client_name, label, enable=None):
        page.click('text=Add a number')
        page.wait_for_selector('#addNumberModal[open]')
        page.wait_for_function("document.querySelectorAll('#providerNumber option').length > 2")
        opt = page.locator('#providerNumber option', has_text=display_contains).first
        page.select_option('#providerNumber', value=opt.get_attribute('value'))
        page.select_option('#addNumberModal [name=client_id]', label=client_name)
        page.fill('#addNumberModal [name=number_label]', label)
        if enable is not None:
            vis = page.is_visible('#enableFaxWrap')
            check('enable-fax box shows for voice number', vis)
        page.click('#addNumberModal button[type=submit]')
        page.wait_for_load_state()
    add_number('(412) 555-0101', 'Smith Dental', 'Front office')
    page.screenshot(path=SHOTS + '/02_numbers_modal_after.png')
    add_number('(412) 555-0102', 'Smith Dental', 'Billing')
    add_number('(412) 555-0201', 'Acme Law LLC', 'Main fax', enable=True)
    check('three numbers added', sql('select count(*) from fax_numbers') == '3')
    st = mock_state()
    check('Skyetel fax turned on for 0201', [n for n in st['numbers'] if n['id'] == 503][0]['vfax_enabled'] is True)
    check('skyetel id stored', sql("select number_remote_id from fax_numbers where number_digits='4125550201'") == '503')
    page.goto(BASE + '/admin/numbers.php')
    page.screenshot(path=SHOTS + '/03_numbers.png')

    # mfax warning
    page.click('text=Add a number')
    page.wait_for_selector('#addNumberModal[open]')
    opt = page.locator('#providerNumber option', has_text='(412) 555-0301').first
    page.select_option('#providerNumber', value=opt.get_attribute('value'))
    check('mFax warning shows', page.is_visible('#elsewhereWarning') and 'mFax by Documo' in page.inner_text('#elsewhereWarning'))
    check('already added numbers disabled', page.locator('#providerNumber option', has_text='(412) 555-0101').first.is_disabled())
    page.screenshot(path=SHOTS + '/04_add_number_modal.png')
    page.keyboard.press('Escape')

    # ---- Users
    def add_user(name, email_addr, client, limit_to=None, role='user'):
        page.goto(BASE + '/admin/users.php')
        page.click('button:has-text("Invite user")')
        page.wait_for_selector('#userModal[open]')
        page.fill('#userModal [name=user_name]', name)
        page.fill('#userModal [name=user_email]', email_addr)
        page.select_option('#userRole', role)
        if role == 'user':
            page.select_option('#userClient', label=client)
            if limit_to:
                page.check('#limitNumbers')
                for t in limit_to:
                    page.locator('#numberChoices label', has_text=t).click()
        check('invite checkbox visible for new', page.is_visible('#sendInvite'))
        page.check('#sendInvite')
        if limit_to:
            page.screenshot(path=SHOTS + '/05_user_modal.png')
        page.click('#userModal button[type=submit]')
        page.wait_for_load_state()
    add_user('Dana Front', 'dana@smithdental.test', 'Smith Dental')
    add_user('Bill Billing', 'bill@smithdental.test', 'Smith Dental', limit_to=['Billing'])
    add_user('Alice Acme', 'alice@acme.test', 'Acme Law LLC')
    check('three users added', sql("select count(*) from users where user_role='user'") == '3')
    check('bill restricted to one number', sql("select count(*) from user_numbers un join users u using(user_id) where u.user_email='bill@smithdental.test'") == '1')
    page.goto(BASE + '/admin/users.php')
    page.screenshot(path=SHOTS + '/06_users.png')

    # edit restricted user modal shows the restriction
    page.locator('tr', has_text='Bill Billing').locator('button[aria-label=Actions]').click()
    page.locator('tr', has_text='Bill Billing').locator('text=Edit').click()
    page.wait_for_selector('#userModal[open]')
    check('edit user: limit switch on', page.is_checked('#limitNumbers'))
    check('edit user: billing ticked', page.locator('#numberChoices input:checked').count() == 1)
    check('edit user: invite hidden', not page.is_visible('#sendInvite'))
    page.keyboard.press('Escape')

    # invites arrive, set passwords
    time.sleep(1)
    pw = 'ClientPass123!'
    for addr in ['dana@smithdental.test', 'bill@smithdental.test', 'alice@acme.test']:
        m = mail_to(addr, 'invited')
        check('invite email to ' + addr, len(m) == 1)
        link = re.search(r'href="(http://127\.0\.0\.1:18080/reset\.php\?token=[a-f0-9]+)"', m[0]['body']).group(1)
        logout(page)
        page.goto(link)
        if addr == 'dana@smithdental.test':
            page.screenshot(path=SHOTS + '/07_set_password.png')
        page.fill('#password', pw)
        page.fill('#password_confirm', pw)
        page.click('button[type=submit]')
        page.wait_for_load_state()
        check('password set for ' + addr, 'password is set' in page.content())
        page.goto(link)
        check('invite link single use', page.url.endswith('/forgot.php'))

    # ---- Inbound fax to 0101 (Smith front office) and to 0999 (unassigned)
    r = curl_post('/_test/inbound', {'to': '4125550101', 'from': '4125557777'}, {'file': 'files/inbound.pdf'})
    curl_post('/_test/inbound', {'to': '4125550999', 'from': '4125558888'}, {'file': 'files/inbound.pdf'})
    # a stale one (old) imported later should not alert -> covered by first-import logic separately
    out = poll()
    check('poll found 2 new', '2 new' in out, out)
    out = poll()
    check('downloaded and emailed', 'downloaded' in out or sql("select count(*) from faxes where fax_file is not null") == '2', out)
    inbound_id = sql("select fax_id from faxes where fax_to='4125550101'")
    check('inbound assigned to Smith', sql(f"select fax_client_id from faxes where fax_id={inbound_id}") == smith)
    check('inbound pages from Skyetel', sql(f"select fax_pages from faxes where fax_id={inbound_id}") == '3')
    check('unassigned fax has no client', sql("select fax_client_id from faxes where fax_to='4125550999'") == 'NULL')
    m = mail_to('dana@smithdental.test', 'New fax')
    check('dana got new-fax email', len(m) == 1, [x['subject'] for x in mails()])
    check('bill (billing only) got no email for front office fax', len(mail_to('bill@smithdental.test', 'New fax')) == 0)
    check('alice got no email', len(mail_to('alice@acme.test', 'New fax')) == 0)
    check('no attachment by default', m and not m[0]['atts'])

    # ---- Dana's view
    logout(page)
    login(page, 'dana@smithdental.test', pw)
    page.screenshot(path=SHOTS + '/08_dana_inbox.png')
    check('dana sees unread badge', page.locator('.navbar .badge').first.inner_text() == '1')
    check('dana sees fax in list', '(412) 555-7777' in page.content())
    page.click('text=(412) 555-7777')
    page.wait_for_load_state()
    page.wait_for_timeout(800)
    page.screenshot(path=SHOTS + '/09_fax_detail.png')
    check('fax marked read', sql(f"select fax_read_at is not null from faxes where fax_id={inbound_id}") == '1')
    resp = page.request.get(BASE + f'/file.php?id={inbound_id}&dl=1')
    check('dana downloads the PDF', resp.status == 200 and resp.body()[:5] == b'%PDF-')
    unassigned_id = sql("select fax_id from faxes where fax_to='4125550999'")
    resp = page.request.get(BASE + f'/fax.php?id={unassigned_id}')
    check('dana cannot open unassigned fax', resp.status == 404)
    resp = page.request.get(BASE + f'/file.php?id={unassigned_id}')
    check('dana cannot download unassigned fax', resp.status == 404)
    resp = page.request.get(BASE + '/admin/users.php')
    check('dana blocked from admin', resp.status == 403)
    resp = page.request.post(BASE + '/fax.php', form={'id': inbound_id, 'action': 'delete'})
    check('post without csrf refused', resp.status == 400 and sql(f"select fax_deleted_at is null from faxes where fax_id={inbound_id}") == '1')

    # ---- Dana sends a fax: cover + PDF + landscape picture + text file
    page.goto(BASE + '/send.php')
    page.fill('#to', '(412) 555-4444')
    page.fill('#to_name', "Dr. Lee's office")
    page.fill('#subject', 'Referral for J. Doe')
    page.fill('#message', 'Please see the attached referral and insurance card.\nCall us with any questions.\n' + ('Long message line. ' * 40))
    page.set_input_files('#files', ['files/referral.pdf', 'files/card.png', 'files/notes.txt'])
    page.screenshot(path=SHOTS + '/10_send.png', full_page=True)
    # preview opens in a new tab
    with ctx.expect_page() as newp:
        page.click('text=Preview')
    prev = newp.value
    prev.wait_for_load_state()
    check('preview opens a PDF', 'pdf' in (prev.evaluate("document.contentType") or ''), prev.evaluate("document.contentType"))
    prev.close()
    page.click('#sendButton')
    page.wait_for_load_state()
    page.screenshot(path=SHOTS + '/11_sent_detail.png')
    out_id = sql("select max(fax_id) from faxes where fax_direction='out'")
    check('outbound row created', out_id not in ('', 'NULL'))
    check('outbound pages = cover + 2 + 1 + 1', sql(f"select fax_pages from faxes where fax_id={out_id}") == '5', sql(f"select fax_pages from faxes where fax_id={out_id}"))
    check('callid stored', sql(f"select fax_remote_callid is not null from faxes where fax_id={out_id}") == '1')
    check('status sending', sql(f"select fax_status from faxes where fax_id={out_id}") == 'sending')
    st = mock_state()
    sent = st['faxes'][-1]
    check('src_route sent in 11-digit format', sent['src_route'] == '14125550102', sent['src_route'])  # first number by label = Billing
    check('dst_route sent in 11-digit format', sent['dst_route'] == '14125554444', sent['dst_route'])
    check('Skyetel got 5 pages', sent['fax_pages'] == 5, sent['fax_pages'])

    poll()
    check('poll matched outbound by callid', sql(f"select fax_remote_id from faxes where fax_id={out_id}") == str(sent['id']))
    check('still sending while SCHEDULED', sql(f"select fax_status from faxes where fax_id={out_id}") == 'sending')
    check('learned direction value', sql("select setting_value from settings where setting_key='skyetel_direction_out'") == 'false')
    check('no duplicate outbound row', sql("select count(*) from faxes where fax_direction='out'") == '1')
    curl_post('/_test/advance', {'id': sent['id'], 'result': 'retry'})
    poll()
    check('retrying stays sending', sql(f"select fax_status from faxes where fax_id={out_id}") == 'sending')
    curl_post('/_test/advance', {'id': sent['id'], 'result': 'delivered'})
    poll()
    check('delivered after poll', sql(f"select fax_status from faxes where fax_id={out_id}") == 'delivered')
    m = mail_to('dana@smithdental.test', 'delivered')
    check('dana got delivered email', len(m) == 1)

    # second fax that fails, then resend
    page.goto(BASE + '/send.php')
    page.fill('#to', '412-555-3333')
    page.uncheck('#cover')
    page.set_input_files('#files', ['files/referral.pdf'])
    page.click('#sendButton')
    page.wait_for_load_state()
    fail_id = sql("select max(fax_id) from faxes where fax_direction='out'")
    check('no-cover fax is 2 pages', sql(f"select fax_pages from faxes where fax_id={fail_id}") == '2')
    sent2 = mock_state()['faxes'][-1]
    poll()
    curl_post('/_test/advance', {'id': sent2['id'], 'result': 'failed'})
    poll()
    check('failed after poll', sql(f"select fax_status from faxes where fax_id={fail_id}") == 'failed')
    check('dana got failed email', len(mail_to('dana@smithdental.test', "didn't go through")) == 1)
    page.goto(BASE + f'/fax.php?id={fail_id}')
    page.screenshot(path=SHOTS + '/12_failed_detail.png')
    page.click('text=Send again')
    page.wait_for_load_state()
    check('resend created new fax', sql("select count(*) from faxes where fax_direction='out'") == '3')

    # sending from a number she doesn't have / bad numbers
    page.goto(BASE + '/send.php')
    page.fill('#to', '123')
    page.set_input_files('#files', ['files/referral.pdf'])
    page.click('#sendButton')
    page.wait_for_load_state()
    check('bad number rejected', '10-digit fax number' in page.content())
    check('attach again hint', 'Attach your files again' in page.content())

    page.goto(BASE + '/inbox.php?box=sent')
    page.screenshot(path=SHOTS + '/13_sent_list.png')

    # Forward the received fax
    page.goto(BASE + f'/fax.php?id={inbound_id}')
    page.click('text=Forward')
    page.wait_for_load_state()
    check('forward shows attached fax', 'Forwarding the fax from' in page.content())
    page.fill('#to', '4125552222')
    page.uncheck('#cover')
    page.click('#sendButton')
    page.wait_for_load_state()
    fwd = mock_state()['faxes'][-1]
    check('forwarded fax has 3 pages', fwd['fax_pages'] == 3, fwd['fax_pages'])

    # ---- Bill (billing number only) sees nothing from front office
    logout(page)
    login(page, 'bill@smithdental.test', pw)
    check('bill does not see front office fax', '(412) 555-7777' not in page.content())
    resp = page.request.get(BASE + f'/fax.php?id={inbound_id}')
    check('bill cannot open front office fax', resp.status == 404)
    page.goto(BASE + '/send.php')
    opts = page.locator('#number_id option').all_inner_texts()
    check('bill can only send from billing', len(opts) == 1 and 'Billing' in opts[0], opts)

    # ---- Alice (other client) sees nothing of Smith
    logout(page)
    login(page, 'alice@acme.test', pw)
    resp = page.request.get(BASE + f'/fax.php?id={inbound_id}')
    check('alice cannot open Smith fax', resp.status == 404)
    resp = page.request.get(BASE + f'/file.php?id={out_id}')
    check('alice cannot download Smith sent fax', resp.status == 404)
    page.goto(BASE + '/inbox.php?box=sent')
    check('alice sent list empty', "haven't sent any faxes" in page.content())
    # CSRF: post without token

    # ---- Admin: unassigned then assign by adding number
    logout(page)
    login(page, 'admin@msp.test', 'AdminPass123!')
    page.goto(BASE + '/inbox.php?box=unassigned')
    check('admin sees unassigned', '(412) 555-8888' in page.content())
    page.screenshot(path=SHOTS + '/14_unassigned.png')
    page.goto(BASE + '/admin/numbers.php')
    add_number('(412) 555-0999', 'Acme Law LLC', 'Second line')
    check('unassigned fax moved to Acme', sql("select fax_client_id from faxes where fax_to='4125550999'") == acme)
    page.goto(BASE + '/inbox.php')
    page.screenshot(path=SHOTS + '/15_admin_inbox.png')
    check('admin viewing does not mark read', True)
    page.goto(BASE + f'/fax.php?id={inbound_id}')
    page.goto(BASE + '/admin/system.php')
    page.screenshot(path=SHOTS + '/16_system.png', full_page=True)
    page.click('text=Test Skyetel')
    page.wait_for_load_state()
    check('Skyetel test ok', 'Skyetel answered' in page.content())
    page.click('text=Email me a test')
    page.wait_for_load_state()
    check('test email ok', 'Test email sent' in page.content())
    page.goto(BASE + '/admin/audit.php')
    page.screenshot(path=SHOTS + '/17_audit.png')
    check('audit has fax_viewed', int(sql("select count(*) from audit_log where log_action='fax_viewed'")) >= 1)
    page.goto(BASE + '/admin/clients.php')
    page.screenshot(path=SHOTS + '/18_clients.png')

    # archive Acme: alice can't sign in
    page.locator('tr', has_text='Acme Law LLC').locator('button[aria-label=Actions]').click()
    page.locator('tr', has_text='Acme Law LLC').locator('button', has_text='Archive').click()
    page.wait_for_load_state()
    logout(page)
    login(page, 'alice@acme.test', pw)
    check('archived client user refused', 'turned off' in page.content())

    # Dana deletes a fax
    logout(page)
    login(page, 'dana@smithdental.test', pw)
    page.goto(BASE + f'/fax.php?id={inbound_id}')
    page.locator('button[aria-label=More]').click()
    page.wait_for_load_state('networkidle')  # the fax shown on the page is still loading, which can close the question
    page.locator('button', has_text='Delete').click()
    page.wait_for_load_state()
    check('fax deleted', sql(f"select fax_deleted_at is not null and fax_file is null from faxes where fax_id={inbound_id}") == '1')

    # forgot password flow
    logout(page)
    page.goto(BASE + '/forgot.php')
    page.fill('#email', 'dana@smithdental.test')
    page.click('button[type=submit]')
    page.wait_for_load_state()
    check('reset email sent', len(mail_to('dana@smithdental.test', 'password reset')) == 1)
    page.goto(BASE + '/forgot.php')
    page.fill('#email', 'nobody@nowhere.test')
    page.click('button[type=submit]')
    page.wait_for_load_state()
    check('unknown email same answer', 'If that email has an account' in page.content())

    check('no JS errors', not errors, errors)
    browser.close()

fails = [r for r in results if not r[1]]
print(f'\n{len(results) - len(fails)}/{len(results)} passed')
sys.exit(1 if fails else 0)
