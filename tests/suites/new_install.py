"""What another MSP sees first: sample settings, reminders until they're filled in, the version"""
from lib import *

# config.php the way the README says: the sample, with only the database filled in
was = open(APP + '/config.php').read()
db = re.search(r"'db' => \[.*?\],", was, re.S)[0]
sample = open(APP + '/config.sample.php').read()
sql("DELETE FROM settings WHERE setting_key LIKE 'cfg.%'")
open(APP + '/config.php', 'w').write(re.sub(r"'db' => \[.*?\],", lambda _: db, sample, count=1, flags=re.S))
time.sleep(3)

with sync_playwright() as p:
    b = chrome(p)
    page = b.new_page(viewport={'width': 1360, 'height': 950})
    page.goto(BASE + '/login.php')
    check('signed out: no MSP\'s name', 'Fax Portal' in page.inner_text('body') and 'pittpc' not in page.content().lower(), page.inner_text('body'))
    a = login(b, *ADMIN)
    todo = a.locator('.card:has-text("Needs attention") li').all_inner_texts()
    t = ' '.join(todo)
    check('the dashboard lists what to fill in', all(x in t for x in ("company's name isn't filled in", "portal's address isn't filled in", 'no support email or phone', 'emails are sent from', 'API keys')), t)
    a.screenshot(path='shots/new_install.png')
    a.goto(BASE + '/admin/system.php')
    v = re.search(r"APP_VERSION = '([\d.]+)'", open(APP + '/src/version.php').read())[1]
    check('System status: the version, and the same reminders', f'Fax Portal {v}' in a.inner_text('main') and a.locator('li:has-text("Settings filled in")').count() == 4)
    check('the version is in the changelog', f'## {v}' in open(APP + '/CHANGELOG.md').read())

    def fill(tab, **fields):
        a.goto(BASE + '/admin/settings.php?tab=' + tab)
        for k, value in fields.items():
            a.fill('#f_' + k, value)
        a.click('.card-footer button[type=submit]')
        a.wait_for_load_state()
        return a.inner_text('main')

    fill('general', company_name='Example IT', base_url='http://127.0.0.1:18080', support_phone='412-555-0000')
    fill('email', mail__from_email='fax@msp.test')
    a.goto(BASE + '/')
    t = a.inner_text('.card:has-text("Needs attention")')
    check('filled in: the reminders go away', "isn't filled in" not in t and 'support email' not in t, t)
    a.goto(BASE + '/help.php')
    check('no link to source code unless they changed it', 'source code' not in a.inner_text('main'))
    fill('general', source_url='https://git.msp.test/fax-portal')
    d = login(b, *DANA)
    d.goto(BASE + '/help.php')
    check('a changed version can link to its code, as the license asks', d.get_attribute('a:has-text("Get its source code")', 'href') == 'https://git.msp.test/fax-portal')
    d.goto(BASE + '/')
    check('clients never see the reminders', 'filled in' not in d.inner_text('main') and 'Needs attention' not in d.inner_text('main'))
    b.close()

open(APP + '/config.php', 'w').write(was)
time.sleep(3)

# A web root set to the whole folder says so instead of listing it
r = subprocess.run(['php', APP + '/index.php'], capture_output=True, text=True)
check('wrong web root: says to fix it', 'Point it at the public folder' in r.stdout, r.stdout)

# Nobody's company is built in. Three internal names stay, since changing them would lock faxes or sign everyone out.
kept = ('pittpc fax key check', "'pittpcfax_device'", "session_name('pittpcfax')", 'https://github.com/pittpc/fax-portal')
r = subprocess.run(['grep', '-rniE', 'pittpc', 'src', 'public', 'bin', 'cron', 'sql', 'config.sample.php', '--exclude-dir=vendor'], cwd=APP, capture_output=True, text=True)
left = [line for line in r.stdout.splitlines() if not any(k in line for k in kept)]
check('no MSP\'s name in the code', not left, left)
done()
