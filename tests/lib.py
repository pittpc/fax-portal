"""What the suites share. tests/run.sh sets the environment and starts them in the work folder, so 'files/', 'mail/',
'shots/', 'skyetel/' and 'tmp/' are folders in there."""
import email, json, mailbox, os, re, shlex, subprocess, sys, time
from email import policy

import requests
from playwright.sync_api import sync_playwright

if 'FAX_TEST_APP' not in os.environ:
    sys.exit('Start the tests with tests/run.sh. It makes a copy of the portal for them, so nothing real is touched.')

BASE = 'http://127.0.0.1:18080'  # the portal
MOCK = 'http://127.0.0.1:18090'  # the stand-in Skyetel (tests/mock_skyetel.php)
APP = os.environ['FAX_TEST_APP']
WORK = os.getcwd()
TESTS = os.path.dirname(os.path.abspath(__file__))
SHOTS = 'shots'
PDF = 'files/referral.pdf'
NP = {'http': None, 'https': None}  # never through a proxy
MYSQL = shlex.split(os.environ['FAX_TEST_MYSQL'])
DB = os.environ['FAX_TEST_DB']

ADMIN = ('admin@pittpc.test', 'AdminPass123!')
DANA = ('dana@smithdental.test', 'ClientPass123!')
LATEST = max(int(f[:4]) for f in os.listdir(APP + '/sql/updates'))

results = []


def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra)[:600] if extra != '' and not cond else ''))


def done():
    print(f'\n{sum(results)}/{len(results)} passed')
    sys.exit(0 if results and all(results) else 1)


def php(code):
    """Runs PHP with the portal loaded, like its command line scripts"""
    r = subprocess.run(['php', '-r', f'require "{APP}/src/bootstrap.php"; ' + code], capture_output=True, text=True)
    return (r.stdout + r.stderr).strip()


TZ = php('echo (new DateTime())->format("P");')


def mysql(text):
    return subprocess.run([*MYSQL, '--default-character-set=utf8mb4', '-N', DB], input=f"SET time_zone = '{TZ}';\n{text}", capture_output=True, text=True)


def sql(q):
    r = mysql(q)
    errors = [line for line in r.stderr.splitlines() if 'Using a password' not in line]
    if errors:
        print('SQL', '\n'.join(errors), q)
    return r.stdout.strip()


def poll():
    """The every-minute job"""
    r = subprocess.run(['php', f'{APP}/cron/poll.php', '-v'], capture_output=True, text=True)
    return r.stdout + r.stderr


def set_config(key, value):
    """Changes a number in the portal's config.php"""
    path = APP + '/config.php'
    was = open(path).read()
    now, n = re.subn(rf"('{key}'\s*=> )\d+,", rf'\g<1>{value},', was)
    assert n == 1, key
    open(path, 'w').write(now)
    time.sleep(3)  # PHP's code cache rechecks files every 2 seconds


# ---------------------------------------------------------------- the stand-in Skyetel

def inbound(frm, to='4125550101', status='SUCCESS', state='DELIVERED', error='', pages=None, pdf=PDF):
    """Someone faxes the client. Returns Skyetel's id for it."""
    data = {'from': frm, 'to': to, 'status': status, 'state': state, 'error': error}
    if pages is not None:
        data['pages'] = pages
    with open(pdf, 'rb') as f:
        return requests.post(MOCK + '/_test/inbound', data=data, files={'file': ('fax.pdf', f, 'application/pdf')}, proxies=NP).json()['id']


def off(frm, to='4125550101'):
    """It came in, but the office's fax box was off"""
    return inbound(frm, to, 'FAILED', 'FAILED', 'Not Found')


def ata(frm, to, deliver='now', ago=0):
    """Someone sends a fax from the office's fax machine"""
    with open(PDF, 'rb') as f:
        return requests.post(MOCK + '/_test/ata', data={'from': frm, 'to': to, 'deliver': deliver, 'ago': ago}, files={'file': ('fax.pdf', f, 'application/pdf')}, proxies=NP).json()['id']


def advance(fax_id, result='delivered', **more):
    """Moves a fax sent from the portal along: delivered, failed or retry"""
    return requests.post(MOCK + '/_test/advance', data={'id': sql(f'select fax_remote_id from faxes where fax_id={fax_id}'), 'result': result, **more}, proxies=NP).status_code


def fid(sky):
    """The portal's id for one of Skyetel's"""
    return sql(f"select fax_id from faxes where fax_remote_id={sky}")


# ---------------------------------------------------------------- email and browsers

def mails(to='', subject=''):
    out = []
    if not os.path.isdir('mail'):
        return out
    for _, msg in mailbox.Maildir('mail', factory=None, create=False).items():
        m = email.message_from_bytes(msg.as_bytes(), policy=policy.default)
        if to in (m['To'] or '') and subject in (m['Subject'] or ''):
            body = m.get_body(preferencelist=('html',)).get_content()
            out.append({'to': m['To'], 'subject': m['Subject'], 'html': body, 'text': re.sub(r'\s+', ' ', re.sub('<[^>]+>', ' ', body).replace('&#039;', "'")),
                        'files': [p.get_filename() for p in m.walk() if p.get_filename()]})
    return out


def chrome(p):
    path = os.environ.get('FAX_TEST_CHROME')
    return p.chromium.launch(executable_path=path or None, args=['--no-sandbox'])


def login(browser, user, pw, wait='/'):
    ctx = browser.new_context(viewport={'width': 1360, 'height': 950})
    page = ctx.new_page()
    page.errors = []
    page.on('pageerror', lambda e: page.errors.append(str(e)))
    page.goto(BASE + '/login.php')
    page.fill('#email', user)
    page.fill('#password', pw)
    page.click('button[type=submit]')
    page.wait_for_load_state()
    return page
