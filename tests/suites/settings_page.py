"""Admin > Settings."""
import subprocess, sys, os, json, time
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))


def php(code):
    return subprocess.run(['php', '-r', f'require "{APP}/src/bootstrap.php"; {code}'], capture_output=True, text=True).stdout.strip()

def saved(key):
    return sql(f"select setting_value from settings where setting_key='cfg.{key}'")

def login(page, email, pw):
    page.goto(BASE + '/login.php')
    page.fill('#email', email)
    page.fill('#password', pw)
    page.click('button[type=submit]')
    page.wait_for_load_state()

def save(page):
    with page.expect_navigation():
        page.click('form:has(input[name=action][value=save]) button[type=submit]')

key_file = f'{APP}/storage/secret.key'
if os.path.exists(key_file):
    os.remove(key_file)
config_before = open(f'{APP}/config.php').read()

with sync_playwright() as p:
    browser = chrome(p)
    page = browser.new_context(viewport={'width': 1360, 'height': 1000}).new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    login(page, 'admin@pittpc.test', 'AdminPass123!')

    page.click('nav >> text=Admin')
    page.click('.dropdown-menu >> text=Settings')
    page.wait_for_load_state()
    check('Settings in the Admin menu, opens on General', page.url.endswith('/admin/settings.php') and page.locator('.list-group-item.active', has_text='General').count() == 1)
    check('shows config.php values to start', page.input_value('#f_app_name') == 'PittPC Fax' and page.input_value('#f_timezone') == 'America/New_York')
    check('read-only config.php card', 'Set in config.php' in page.content() and '/usr/bin/qpdf' in page.content())
    page.screenshot(path='shots/35_settings_general.png', full_page=True)

    # Save one change: only that field is stored, and it shows everywhere
    page.fill('#f_app_name', 'Smith Fax Online')
    save(page)
    check('saved message names the field', 'Saved portal name' in page.content(), page.inner_text('.alert'))
    check('only the changed field is stored', sql("select group_concat(setting_key) from settings where setting_key like 'cfg.%'") == 'cfg.app_name')
    check('top bar uses it', page.inner_text('.navbar-brand').strip() == 'Smith Fax Online')
    check('config.php untouched', open(f'{APP}/config.php').read() == config_before)
    save(page)
    check('saving without changes says so', 'Nothing changed' in page.content())

    # Bad input: nothing saved, typed values kept, field marked
    page.fill('#f_company_name', 'Changed Co')
    page.fill('#f_base_url', 'not a web address')
    page.click('form:has(input[name=action][value=save]) button[type=submit]')
    page.wait_for_load_state()
    check('bad address refused with a message', 'must start with https://' in page.content() and page.locator('#f_base_url.is-invalid').count() == 1)
    check('typed values kept on the page', page.input_value('#f_company_name') == 'Changed Co')
    check('nothing saved when one field is wrong', saved('company_name') == '')

    # Skyetel: secret stored encrypted, test button works, blank keeps it
    page.click('.list-group >> text=Skyetel')
    page.wait_for_load_state()
    check('tab has its own address', 'tab=skyetel' in page.url)
    check('secret field empty and says not set', page.input_value('#f_skyetel__secret') == '' and 'Not set' in page.content() or 'Saved' in page.content())
    page.fill('#f_skyetel__sid', 'NEWSID123')
    page.fill('#f_skyetel__secret', 'TopSecretValue987')
    page.select_option('#f_skyetel__number_format', '10')
    save(page)
    stored = saved('skyetel.secret')
    check('secret stored encrypted', stored.startswith('"enc:') and 'TopSecretValue987' not in stored, stored[:40])
    check('key file created, owner-only', os.path.exists(key_file) and oct(os.stat(key_file).st_mode)[-3:] == '600', oct(os.stat(key_file).st_mode) if os.path.exists(key_file) else 'missing')
    check('the app reads the real secret', php('echo config("skyetel.secret"), "|", config("skyetel.sid"), "|", skyetelNumber("4125551234");') == 'TopSecretValue987|NEWSID123|4125551234')
    check('secret never shown back', 'TopSecretValue987' not in page.content() and 'Saved. Leave blank to keep it.' in page.content())
    before = saved('skyetel.secret')
    save(page)
    check('blank secret keeps the saved one', saved('skyetel.secret') == before)
    with page.expect_navigation():
        page.click('text=Test Skyetel')
    check('Test Skyetel with saved keys', 'Skyetel answered' in page.content())
    page.screenshot(path='shots/36_settings_skyetel.png', full_page=True)

    # Email
    page.goto(BASE + '/admin/settings.php?tab=email')
    page.fill('#f_mail__smtp_port', '70000')
    page.click('form:has(input[name=action][value=save]) button[type=submit]')
    page.wait_for_load_state()
    check('port out of range refused', 'from 1 to 65535' in page.content())
    page.fill('#f_mail__smtp_port', '1025')
    page.fill('#f_mail__from_name', 'Smith Fax Desk')
    save(page)
    with page.expect_navigation():
        page.click('button:has-text("Send a test email")')
    check('test email with saved settings', 'Test email sent' in page.content())

    # Faxes: retention notice appears right away
    page.goto(BASE + '/admin/settings.php?tab=faxes')
    page.fill('#f_retention_days', '45')
    page.uncheck('#f_allow_pdf_attachments')
    save(page)
    check('bool saved as false', saved('allow_pdf_attachments') == 'false')
    page.goto(BASE + '/inbox.php')
    check('retention notice uses the new value', 'Fax documents are kept for 45 days, unless a client has its own period' in page.content())

    # Security: bad and good proxy lists, trust switch reflected in System status
    page.goto(BASE + '/admin/settings.php?tab=security')
    page.fill('#f_trusted_proxies', '192.0.2.50\nnot-an-ip')
    page.click('form:has(input[name=action][value=save]) button[type=submit]')
    page.wait_for_load_state()
    check('bad proxy entry refused', 'isn\'t an IP address or range' in page.content())
    page.fill('#f_trusted_proxies', '192.0.2.50\n10.0.0.0/8\n2001:db8::/32')
    page.uncheck('#f_trust_this_server')
    save(page)
    check('proxy list saved as a list', json.loads(saved('trusted_proxies')) == ['192.0.2.50', '10.0.0.0/8', '2001:db8::/32'])
    r = page.request.get(BASE + '/admin/system.php', headers={'X-Forwarded-For': '198.51.100.9', 'X-Real-IP': '198.51.100.9'})
    check('System status points to Settings > Security', 'Turn it back on under Settings &gt; Security' in r.text())
    page.goto(BASE + '/admin/settings.php?tab=security')
    page.check('#f_trust_this_server')
    save(page)

    # Time zone: PHP and the database clock follow the saved setting
    page.goto(BASE + '/admin/settings.php?tab=general')
    page.select_option('#f_timezone', 'America/Los_Angeles')
    save(page)
    out = php('echo date_default_timezone_get(), "|", date("H:i") === substr((string) val("SELECT NOW()"), 11, 5) ? "same" : "differs";')
    check('time zone applied to PHP and the database', out == 'America/Los_Angeles|same', out)
    page.select_option('#f_timezone', 'America/New_York')
    save(page)

    # Audit log records which settings changed, never secret values
    log = sql("select group_concat(log_details separator ' || ') from audit_log where log_action='settings_changed'")
    check('audit log lists changes', 'Skyetel: API SID, API secret, Number format' in log, log)
    check('audit log has no secret', 'TopSecretValue987' not in log)

    # Lost key file: secret can't be read, page says so, entering it again fixes it
    os.remove(key_file)
    page.goto(BASE + '/admin/settings.php?tab=skyetel')
    check('lost key: page asks to enter it again', "can't be read" in page.content())
    check('lost key: app falls back to config.php value', php('echo json_encode(config("skyetel.secret"));') == '"testsecret"')
    page.fill('#f_skyetel__secret', 'TopSecretValue987')
    save(page)
    check('entered again: readable', php('echo config("skyetel.secret");') == 'TopSecretValue987' and os.path.exists(key_file))

    # Non-admins can't get in
    user = browser.new_context().new_page()
    login(user, 'dana@smithdental.test', 'ClientPass123!')
    check('client users blocked', user.request.get(BASE + '/admin/settings.php').status == 403)
    r = user.request.post(BASE + '/admin/settings.php', form={'tab': 'general', 'action': 'save', 'app_name': 'Hacked'})
    check('client users can\'t post settings', r.status in (400, 403) and saved('app_name') == '"Smith Fax Online"')

    check('no JS errors', not errors, errors)
    browser.close()

# Put things back for the other tests
sql("DELETE FROM settings WHERE setting_key LIKE 'cfg.%'")
print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
