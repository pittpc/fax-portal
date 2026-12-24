"""Medical offices: the one-press setup, emails that name nobody, signing out when idle, https only"""
from lib import *
import glob

SMITH = sql("select client_id from clients where client_name='Smith Dental'")
pw = sql(f"select user_password_hash from users where user_email='{DANA[0]}'")
sql(f"UPDATE users SET user_password_hash='{pw}', user_notify_received=1, user_notify_sent=1, user_notify_problems=1, user_attach_pdf=1 WHERE user_role<>'admin'")
sql("DELETE FROM login_attempts; UPDATE users SET user_role='client_admin' WHERE user_email='dana@smithdental.test'; UPDATE clients SET client_encrypt_faxes=0, client_allow_attachments=1, client_require_two_step=0")
front = sql(f"select number_digits from fax_numbers where number_client_id={SMITH} and number_label<>'Billing' limit 1")
sql(f"INSERT INTO contacts (contact_client_id, contact_name, contact_fax, contact_created_at, contact_updated_at) VALUES ({SMITH}, 'Oncology Partners', '4125554901', NOW(), NOW()), ({SMITH}, 'Jane Patient', '4125554902', NOW(), NOW())")
poll(); poll()
col = lambda c: sql(f'select {c} from clients where client_id={SMITH}')
NAMED = re.compile(r'555-?49|Oncology|Jane|Patient|MRI|Valley|records@')


def edit(page, name='Smith Dental'):
    page.goto(BASE + '/admin/clients.php')
    row = page.locator('tr', has_text=name)
    row.locator('button[aria-label=Actions]').click()
    row.locator('button:has-text("Edit")').click()
    page.wait_for_selector('#clientModal.show')
    page.wait_for_timeout(300)


def send(page, to, name, subject):
    page.goto(BASE + '/send.php')
    page.fill('#to', to); page.fill('#to_name', name); page.fill('[name=subject]', subject)
    page.set_input_files('input[type=file]', PDF)
    page.click('#sendButton')
    page.wait_for_load_state()
    return sql('select max(fax_id) from faxes')


with sync_playwright() as p:
    b = chrome(p)
    admin, dana = login(b, *ADMIN), login(b, *DANA)

    # ================ Emails that name nobody
    edit(admin)
    admin.check('#clientPrivate')
    admin.click('#clientModal button[type=submit]')
    admin.wait_for_load_state()
    check('one switch', col('client_private_alerts') == '1' and 'No names in emails' in admin.inner_text('main') and 'names and numbers kept out of emails' in sql("select log_details from audit_log where log_action='client_updated' order by log_id desc limit 1"))
    had = len(mails(DANA[0]))
    inbound('4125554901', front)
    poll()
    m = mails(DANA[0], 'New fax')
    check('a new fax: no name or number, and not attached though they asked for it', len(mails(DANA[0])) == had + 1 and not NAMED.search(m[-1]['subject'] + m[-1]['text']) and 'View the fax' in m[-1]['text'] and m[-1]['files'] == [], (m[-1]['subject'], m[-1]['text'], m[-1]['files']))
    f = send(dana, '4125554902', 'Jane Patient', 'MRI results')
    poll(); advance(f); poll(); poll()
    m = mails(DANA[0], 'Your fax was delivered')
    check('delivered', len(m) == 1 and not NAMED.search(m[0]['text']), [x['text'] for x in m])
    f = send(dana, '4125554902', 'Jane Patient', 'MRI results')
    poll(); advance(f, 'failed'); poll(); poll()
    m = mails(DANA[0], "Your fax didn't go through")
    check('failed', len(m) == 1 and not NAMED.search(m[0]['text']) and 'Open it to see why' in m[0]['text'], [x['text'] for x in m])
    for n, st in (('4125554902', 'failed'), ('4125554901', 'delivered')):
        sql(f"INSERT INTO faxes (fax_client_id, fax_number_id, fax_direction, fax_status, fax_from, fax_to, fax_recipient_name, fax_subject, fax_pages, fax_time, fax_batch, fax_sent_by_user_id, fax_provider, fax_created_at, fax_updated_at) SELECT {SMITH}, number_id, 'out', '{st}', number_digits, '{n}', 'Jane Patient', 'MRI results', 1, NOW(), 'medbatch0001', (select user_id from users where user_email='{DANA[0]}'), 'skyetel', NOW(), NOW() FROM fax_numbers WHERE number_digits='{front}'")
    poll()
    m = mails(DANA[0], '1 of 2 faxes delivered')
    check('several at once', len(m) == 1 and not NAMED.search(m[0]['text']) and '1 of 2 faxes were delivered' in m[0]['text'], [x['text'] for x in m])
    inbound('4125554902', front, 'FAILED', 'FAILED', 'Call dropped')
    poll()
    sql("update faxes set fax_created_at = now() - interval 1 hour where fax_from='4125554902'")
    poll()
    m = mails(DANA[0], "A fax to you didn't come through")
    check('one that didn\'t come through', len(m) == 1 and not NAMED.search(m[0]['text']) and 'Open it in the portal to see who it was' in m[0]['text'], [x['subject'] for x in mails(DANA[0])][-3:])
    handoff = ata(front, '4125554902', 'later')
    requests.post(MOCK + '/_test/ata_deliver', data={'id': handoff, 'result': 'failed'}, proxies=NP)
    poll(); poll()
    m = [x for x in mails(DANA[0]) if x['subject'].startswith('Fax from your fax')]
    check('one from the fax machine', len(m) >= 1 and not any(NAMED.search(x['subject'] + x['text']) for x in m), [(x['subject'], x['text']) for x in m])
    fax = sql("select fax_id from faxes where fax_from='4125554901' and fax_direction='in'")
    php(f"q(\"INSERT INTO fax_links (link_token_hash, link_fax_id, link_user_id, link_user_name, link_for, link_email, link_phone, link_max_views, link_views, link_expires_at, link_ended_at, link_ended_why, link_created_at) VALUES ('x', {fax}, (select user_id from users where user_email='{DANA[0]}'), 'Dana Front', 'Jane Patient', 'records@valley.test', '(412) 555-0100', 3, 1, NOW() + INTERVAL 1 DAY, NOW(), 'not_me', NOW())\");")
    poll()
    m = [x for x in mails(DANA[0]) if x['subject'].startswith('Your link')]
    check('and about secure links', sorted(x['subject'] for x in m) == ['Your link reached the wrong person', 'Your link was opened'] and not any(NAMED.search(x['text']) for x in m), [(x['subject'], x['text']) for x in m])
    check('the portal itself still says it all', 'Oncology Partners' in dana.goto(BASE + '/inbox.php').text())

    # ================ The one-press setup
    sql(f'update clients set client_private_alerts=0 where client_id={SMITH}')
    edit(admin)
    check('nothing\'s on yet', not admin.is_checked('#clientTwoStep') and not admin.is_checked('#clientEncrypt') and not admin.is_visible('#medicalNote'))
    admin.click('#medicalPreset')
    check('fills in the careful choice for each', admin.is_checked('#clientTwoStep') and admin.is_checked('#clientEncrypt') and admin.is_checked('#clientPrivate') and admin.input_value('#clientIdle') == '30' and admin.input_value('#clientLinks') == '2')
    check('shows which key to back up, and where to read on', admin.is_visible('#clientEncryptWarning') and 'docs/hipaa.md' in admin.locator('#medicalNote a').get_attribute('href'))
    admin.locator('#medicalPreset').scroll_into_view_if_needed()
    admin.screenshot(path='shots/med_preset.png')
    check('nothing\'s saved before Save', col("concat(client_require_two_step, client_encrypt_faxes, client_private_alerts)") == '000')
    admin.click('#clientModal button[type=submit]')
    admin.wait_for_load_state()
    check('then it is', col("concat_ws('/', client_require_two_step, client_encrypt_faxes, client_private_alerts, client_idle_minutes, client_links)") == '1/1/1/30/2', col("concat_ws('/', client_require_two_step, client_encrypt_faxes, client_private_alerts, client_idle_minutes, client_links)"))
    t = admin.inner_text('tbody')
    check('the list says so', all(x in t for x in ('Two-step sign-in required', 'Stored faxes encrypted', 'No names in emails', 'Signed out after 30 idle minutes', 'Links need a password')), t)
    admin.screenshot(path='shots/med_list.png')
    edit(admin)
    check('a stricter idle time is kept', admin.fill('#clientIdle', '10') is None and admin.click('#medicalPreset') is None and admin.input_value('#clientIdle') == '10')
    dana.goto(BASE + '/inbox.php')
    check('their people set up two-step sign-in next', 'two_step_setup.php' in dana.url)
    poll()
    check('their faxes are encrypted', sql(f'select count(*) from faxes where fax_client_id={SMITH} and fax_file is not null and fax_encrypted=0') == '0')

    # ================ Signed out when idle
    sql(f"UPDATE clients SET client_require_two_step=0, client_idle_minutes=30 WHERE client_id={SMITH}; DELETE FROM login_attempts")
    ctx = b.new_context(viewport={'width': 1360, 'height': 950})
    page = ctx.new_page()
    page.errors = []
    page.on('pageerror', lambda e: page.errors.append(str(e)))
    page.clock.install()
    page.goto(BASE + '/login.php')
    page.fill('#email', DANA[0]); page.fill('#password', DANA[1])
    page.click('button[type=submit]')
    page.wait_for_load_state()
    page.goto(BASE + f'/fax.php?id={fax}')
    check('the client\'s own time counts', page.get_attribute('body', 'data-idle') == '1800' and admin.goto(BASE + '/') and admin.get_attribute('body', 'data-idle') == '7200')
    sid = [c['value'] for c in ctx.cookies() if c['name'] == 'pittpcfax'][0]
    session = f'sessions/sess_{sid}'
    seen = lambda: int(re.search(r'last_activity\|i:(\d+)', open(session).read())[1])

    def pass_time(minutes):
        """On the page and on the server"""
        s = open(session).read()
        open(session, 'w').write(re.sub(r'last_activity\|i:(\d+)', lambda m: f'last_activity|i:{int(m[1]) - round(minutes * 60)}', s))
        page.clock.run_for(round(minutes * 60000))
        page.wait_for_timeout(700)

    asks = []
    page.on('request', lambda r: asks.append(r.method) if '/idle.php' in r.url else None)
    pass_time(20)
    check('nothing to see for 20 minutes', not page.locator('.idle-warning').count() and not asks)
    before = seen()
    page.keyboard.press('Shift')
    pass_time(9.5)
    page.wait_for_timeout(500)
    check('typing on the page counts, from when they typed', asks == ['POST'] and seen() > before and not page.locator('.idle-warning').count(), (asks, seen() - before))
    pass_time(20)
    page.clock.run_for(2000); page.wait_for_timeout(500); page.clock.run_for(1000)
    check('a warning in the last minute', page.locator('.idle-warning').count() == 1 and "You'll be signed out in" in page.inner_text('.idle-warning'), page.inner_text('body')[-200:])
    page.screenshot(path='shots/med_idle.png')
    page.click('.idle-warning button')
    page.clock.run_for(1500); page.wait_for_timeout(600); page.clock.run_for(1500)
    check('Stay signed in', not page.locator('.idle-warning').count() and page.url.endswith(f'id={fax}'))
    before = seen()
    ctx.request.get(BASE + '/idle.php')
    check('asking how long is left isn\'t activity', seen() == before)
    pass_time(31)
    page.clock.run_for(3000)
    page.wait_for_url('**/login.php**')
    check('then the fax is off the screen', 'signed out after being idle' in page.inner_text('main') and page.input_value('input[name=next]') == f'/fax.php?id={fax}', page.url)
    check('in the log', sql("select concat(log_user_name,'|',log_details,'|',log_client_id) from audit_log where log_action='sign_out' order by log_id desc limit 1") == f'Dana Front|After being idle for 30 minutes|{SMITH}')
    page.fill('#email', DANA[0]); page.fill('#password', DANA[1])
    page.click('button[type=submit]')
    page.wait_for_load_state()
    check('and signing in goes back to it', page.url.endswith(f'/fax.php?id={fax}'))
    check('no errors on the way', page.errors == [] and dana.errors == [], page.errors)
    r = requests.get(BASE + '/idle.php', proxies=NP)
    check('signed out: nothing left', r.json() == {'left': 0})

    # ================ https only
    open('tmp/https.php', 'w').write("<?php $_SERVER['HTTPS'] = 'on';")
    web = subprocess.Popen(['php', '-d', f'auto_prepend_file={WORK}/tmp/https.php', '-S', '127.0.0.1:18081', '-t', APP + '/public'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    time.sleep(1)
    try:
        r = requests.get('http://127.0.0.1:18081/login.php', proxies=NP)
        check('over https, browsers are told to never use http again', r.headers.get('Strict-Transport-Security') == 'max-age=31536000' and 'secure' in r.headers['Set-Cookie'].lower())
        check('over http they aren\'t', 'Strict-Transport-Security' not in requests.get(BASE + '/login.php', proxies=NP).headers)
        token = 'ab' * 20
        sql(f"update fax_links set link_token_hash=sha2('{token}', 256), link_ended_at=null, link_ended_why=null; update clients set client_links=1, client_encrypt_faxes=0")
        r = requests.post('http://127.0.0.1:18081/shared.php', data={'token': token, 'step': 'open', 'mine': '1'}, proxies=NP)
        check('a link\'s cookie is https only too', 'fax_link_' in r.headers.get('Set-Cookie', '') and 'secure' in r.headers['Set-Cookie'].lower(), r.text[-600:])
    finally:
        web.terminate()
    b.close()
done()
