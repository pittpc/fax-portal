"""Junk faxes and blocked senders."""
from lib import *
SMITH = sql("select client_id from clients where client_name='Smith Dental'"); ACME = sql("select client_id from clients where client_name like 'Acme%'")
pw = sql(f"select user_password_hash from users where user_email='{DANA[0]}'")
sql(f"DELETE FROM login_attempts; UPDATE clients SET client_quota=NULL, client_encrypt_faxes=0, client_archived_at=NULL, client_require_two_step=0; DELETE FROM blocked_senders; DELETE FROM faxes WHERE fax_from LIKE '41255542%'; UPDATE users SET user_notify_received=1, user_notify_problems=1, user_disabled_at=NULL WHERE user_client_id={SMITH}; DELETE FROM users WHERE user_email='lee@acme.test'; INSERT INTO users (user_client_id,user_role,user_name,user_email,user_password_hash,user_created_at) VALUES ({ACME},'user','Lee Acme','lee@acme.test','{pw}',NOW())")
AN = sql(f"select number_digits from fax_numbers where number_client_id={ACME} limit 1")
fx = lambda frm, c='fax_id', cl=SMITH: sql(f"select {c} from faxes where fax_from='{frm}' and fax_client_id={cl} order by fax_id")
def come(frm, **k): inbound(frm, **k); poll(); poll()
with sync_playwright() as p:
    b = chrome(p); dana = login(b, *DANA); admin = login(b, *ADMIN); lee = login(b, 'lee@acme.test', DANA[1])
    for x in (dana, admin, lee): x.on('dialog', lambda d: (x.dialogs.append(d.message) if hasattr(x, 'dialogs') else None, d.accept()))
    unread = lambda pg: int(re.sub(r'\D', '', pg.locator('.navbar .nav-link:has-text("Received")').inner_text()) or 0)
    SP, OK, EV = '4125554201', '4125554202', '4125554203'
    come(SP); come(SP); come(OK); a, a2 = fx(SP).split(); ok = fx(OK)
    dana.goto(BASE + '/inbox.php'); n0 = unread(dana); check('nothing blocked: no Junk button', dana.locator('a:has-text("Junk (")').count() == 0)
    msgs = []; dana.on('dialog', lambda d: msgs.append(d.message)); dana.goto(BASE + f'/fax.php?id={a}'); n0 -= 1  # opening one reads it
    dana.click('main [data-bs-toggle=menu]'); dana.screenshot(path='shots/k0_menu.png'); check('clients don\'t get the every-client button', dana.locator('button:has-text("Block for every client")').count() == 0); dana.click('button:has-text("Block sender")'); dana.wait_for_load_state(); t = dana.inner_text('main')
    check('asks first, and says it\'s for the office', any('your whole office' in m for m in msgs), msgs); check('both of its faxes moved, says so', '2 of its faxes are in Junk' in t and fx(SP, 'fax_junk') == '1\n1', t[:200])
    check('gone from Received and the count', '555-4201' not in dana.inner_text('table') and '555-4202' in dana.inner_text('table') and unread(dana) == n0 - 1, (unread(dana), n0)); check('Junk button with a count', dana.locator('a:has-text("Junk (2)")').count() == 1); dana.screenshot(path='shots/k1_received.png')
    dana.goto(BASE + '/inbox.php?box=all'); check('not in All', '555-4201' not in dana.inner_text('main')); told = lambda: len(mails(DANA[0], 'New fax from (412) 555-4201')); before = told()
    come(SP); check('a new one: straight to Junk, no email', fx(SP, 'fax_junk') == '1\n1\n1' and told() == before and fx(SP, 'fax_file is not null').endswith('1')); come(OK); check('others still emailed', len([m for m in mails(DANA[0]) if '555-4202' in m['subject']]) >= 2)
    dana.goto(BASE + '/'); check('dashboard leaves it out', '555-4201' not in dana.inner_text('main'))
    dana.goto(BASE + '/inbox.php?box=junk'); t = dana.inner_text('main'); check('Junk folder: the faxes, and who\'s blocked', t.count('(412) 555-4201') == 4 and 'Blocked senders' in t and 'Dana' in dana.inner_text('#blocked') and 'fax machine on your number still prints' in t, t.count('(412) 555-4201')); dana.screenshot(path='shots/k2_junk.png', full_page=True)
    dana.goto(BASE + f'/fax.php?id={a2}'); check('opening a junk fax: says why, stays new', 'is in Junk because (412) 555-4201 is blocked' in dana.inner_text('main') and sql(f'select fax_read_at is null from faxes where fax_id={a2}') == '1'); dana.screenshot(path='shots/k3_fax.png')
    # quotas and usage
    used = lambda: int(php(f"echo quotaUsed({SMITH}, 'faxes');")); u = used(); sql("REPLACE INTO settings VALUES ('cfg.junk_counts','true')"); check('quota leaves junk out, unless turned on', used() == u + 3, (used(), u)); sql("DELETE FROM settings WHERE setting_key='cfg.junk_counts'")
    admin.goto(BASE + '/admin/settings.php?tab=faxes'); check('the setting is there, off', admin.locator('text=Count junk faxes toward quotas').count() == 1 and not admin.is_checked('[name=junk_counts][type=checkbox]'))
    r = int(admin.goto(BASE + '/admin/usage.php') and admin.locator('tr', has_text='Smith Dental').locator('td').nth(1).inner_text().replace(',', '')); check('usage counts it', r == int(sql(f"select count(*) from faxes where fax_client_id={SMITH} and fax_direction='in' and fax_status='received' and fax_time >= DATE_FORMAT(NOW(),'%Y-%m-01')")))
    # failed calls from a blocked sender don't email either
    x = inbound(SP, status='FAILED', state='FAILED', error='Call dropped', pages=0); poll(); sql(f"UPDATE faxes SET fax_created_at=NOW() - INTERVAL 20 MINUTE WHERE fax_remote_id='{x}'"); poll(); check('a failed try by a blocked sender: no email', not [m for m in mails(DANA[0]) if "didn't come through" in m['subject'] and '555-4201' in m['subject']])
    # another client isn't touched
    come(SP, to=AN); check('other clients still get it', fx(SP, 'fax_junk', ACME) == '0')
    # undo
    dana.goto(BASE + '/inbox.php?box=junk'); dana.click('table.fax-table button:has-text("Not junk")'); dana.wait_for_load_state(); check('Not junk: all of them back, as new as they were', set(fx(SP, 'fax_junk').split()) == {'0'} and sql(f'select count(*) from blocked_senders') == '0'); poll(); check('no late emails for them', told() == before)
    # ================ For every client
    come(EV); come(EV, to=AN); e1 = fx(EV); admin.goto(BASE + f'/fax.php?id={e1}'); admin.click('main [data-bs-toggle=menu]'); admin.click('button:has-text("Block for every client")'); admin.wait_for_load_state()
    check('blocked everywhere', fx(EV, 'fax_junk') == '1' and fx(EV, 'fax_junk', ACME) == '1' and 'for every client' in admin.inner_text('main')); admin.goto(BASE + '/inbox.php?box=junk'); check('admin sees both, and "Every client"', admin.inner_text('#blocked').count('Every client') == 1 and admin.inner_text('table.fax-table').count('555-4203') == 2); admin.screenshot(path='shots/k4_admin.png', full_page=True)
    lee.goto(BASE + '/inbox.php?box=junk'); check('a client sees its own junk, not the everyone list', lee.inner_text('main').count('555-4203') == 1 and lee.locator('#blocked').count() == 0)
    lee.click('table.fax-table button:has-text("Not junk")'); lee.wait_for_load_state(); check('that client wants them: only theirs come back', fx(EV, 'fax_junk', ACME) == '0' and fx(EV, 'fax_junk') == '1'); come(EV, to=AN); come(EV); check('and stays that way for new ones', fx(EV, 'fax_junk', ACME) == '0\n0' and fx(EV, 'fax_junk') == '1\n1')
    l2 = fx(EV, 'fax_id', ACME).split()[0]; lee.goto(BASE + f'/fax.php?id={l2}'); lee.click('main [data-bs-toggle=menu]'); lee.click('button:has-text("Block sender")'); lee.wait_for_load_state(); check('changes their mind: junk again', fx(EV, 'fax_junk', ACME) == '1\n1' and sql(f'select count(*) from blocked_senders where block_client_id={ACME}') == '0')
    admin.goto(BASE + '/inbox.php?box=junk'); admin.click('#blocked button:has-text("Unblock")'); admin.wait_for_load_state(); check('unblocked everywhere', fx(EV, 'fax_junk') == '0\n0' and fx(EV, 'fax_junk', ACME) == '0\n0')
    # ================ Edges
    dana.goto(BASE + f'/fax.php?id={ok}'); tk = dana.get_attribute('[name=csrf]', 'value'); po = lambda pg, t, path='/fax.php', **f: pg.context.request.post(BASE + path, form={'csrf': t, **f})
    po(dana, tk, id=ok, action='junk_everywhere'); check('a client can\'t block for everyone by hand', sql('select count(*) from blocked_senders') == '0'); po(dana, tk, id=fx(EV, 'fax_id', ACME).split()[0], action='junk'); check('nor from another client\'s fax', sql('select count(*) from blocked_senders') == '0')
    sql(f"INSERT INTO blocked_senders (block_client_id, block_digits, block_created_at) VALUES ({ACME}, '4125554299', NOW())"); bid = sql('select block_id from blocked_senders'); po(dana, tk, '/inbox.php', action='unblock', block_id=bid); check('nor unblock another client\'s', sql('select count(*) from blocked_senders') == '1'); sql('DELETE FROM blocked_senders')
    inbound(''); poll(); h = sql("select max(fax_id) from faxes where fax_from in ('','1')"); dana.goto(BASE + f'/fax.php?id={h}'); dana.click('main [data-bs-toggle=menu]'); check('hidden number: nothing to block', dana.locator('button:has-text("Block sender")').count() == 0)
    sql(f"INSERT INTO contacts (contact_client_id, contact_name, contact_fax, contact_created_at, contact_updated_at) VALUES ({SMITH}, 'Valley Lab X', '{OK}', NOW(), NOW())"); dana.goto(BASE + f'/fax.php?id={ok}'); msgs.clear(); dana.click('main [data-bs-toggle=menu]'); dana.click('button:has-text("Block sender")'); dana.wait_for_load_state(); check('blocking a contact: says it\'s one', any('Valley Lab X, one of your contacts' in m for m in msgs), msgs)
    # A number given to a client later: its blocks apply to the faxes that come along
    sql(f"INSERT INTO blocked_senders (block_client_id, block_digits, block_created_at) VALUES ({SMITH}, '4125554205', NOW())"); inbound('4125554205', to='4125554290'); poll(); check('unassigned: not junk yet', sql("select fax_junk from faxes where fax_from='4125554205'") == '0')
    php(f"q(\"INSERT INTO fax_numbers (number_client_id, number_digits, number_created_at) VALUES ({SMITH}, '4125554290', NOW())\"); assignUnassignedFaxes(one(\"SELECT * FROM fax_numbers WHERE number_digits='4125554290'\"));"); check('given to the client: junk', sql("select concat(fax_client_id,fax_junk) from faxes where fax_from='4125554205'") == f'{SMITH}1')
    check('audit has who', 'sender_blocked' in sql(f"select group_concat(log_action) from audit_log where log_client_id={SMITH}")); dana.goto(BASE + '/help.php'); check('help has it', 'You keep getting junk faxes' in dana.inner_text('main'))
    check('no script errors', not (dana.errors + admin.errors + lee.errors), dana.errors + admin.errors + lee.errors); b.close()
sql(f"DELETE FROM blocked_senders; UPDATE faxes SET fax_junk=0; DELETE FROM contacts WHERE contact_name='Valley Lab X'; DELETE FROM users WHERE user_email='lee@acme.test'; UPDATE faxes SET fax_number_id=NULL WHERE fax_from='4125554205'; DELETE FROM fax_numbers WHERE number_digits='4125554290'")
done()
