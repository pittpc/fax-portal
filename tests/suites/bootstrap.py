"""Bootstrap: one version everywhere, no classes it doesn't have, and colors that older browsers can read"""
from lib import *
import glob

ROOT = 'app/public/assets/'
folders = [os.path.basename(f) for f in glob.glob(ROOT + 'vendor/bootstrap-[0-9]*')]
check('one version is here', len(folders) == 1, folders)
folder = folders[0]
css = open(f'{ROOT}vendor/{folder}/bootstrap.min.css').read()
app = open(ROOT + 'app.css').read()
older = open(ROOT + 'older-browsers.css').read()
start = open(f'{ROOT}vendor/{folder}/bootstrap.bundle.min.js').read(300)
check('its files are the version its folder says', f"v{folder.split('-', 1)[1]} " in start, start)

pages = {f: open(f).read() for pattern in ('app/src/**/*.php', 'app/public/**/*.php', ROOT + '*.js') for f in glob.glob(pattern, recursive=True)}
named = {(os.path.relpath(f, 'app'), v) for f, text in pages.items() for v in re.findall(r'vendor/(bootstrap-[0-9][\w.-]*)/', text)}
check('and the one the pages ask for', named and {v for _, v in named} == {folder}, named)

# A class nothing has a style for is a typo, or left over from an older Bootstrap. These only mark an element for a script or a test.
HOOKS = {'act-key', 'admin-only', 'auth-card', 'contact-add', 'more-recipient', 'new-only', 'plain-user-only', 'rank-name', 'role-help', 'user-only'}
icons = open(ROOT + 'vendor/bootstrap-icons/bootstrap-icons.min.css').read()
known = {re.sub(r'\\(.)', r'\1', c) for c in re.findall(r'\.((?:[\w-]|\\.)+)', css + app + older + icons)} | HOOKS
unknown = {}
for f, text in pages.items():
    for classes in re.findall(r'class(?:Name)?\s*=\s*\\?["\']([^"\']*)["\']', text):
        for c in re.sub(r'<\?.*?\?>', ' ', classes).split():
            if re.fullmatch(r'[\w:-]*\w', c) and c not in known:
                unknown.setdefault(c, os.path.relpath(f, 'app'))
check('every class in the pages exists', not unknown, unknown)

# light-dark() is from 2024. What Bootstrap colors with it needs a plain value in older-browsers.css.
root = re.findall(r':root,\s*:host\{([^}]*)\}', css)
modern = {m[1] for block in root for m in re.finditer(r'(--bs-[\w-]+):([^;]*light-dark\([^;]*)', block)}
plain = set(re.findall(r'(--bs-[\w-]+):', older))
used = {v for v in modern if re.search(rf'var\({v}[,)]', app + ''.join(pages.values()))} | {f'--bs-{t}-{part}' for t in ('primary', 'success', 'danger', 'warning', 'info', 'secondary', 'inverse') for part in ('fg', 'fg-emphasis', 'bg-subtle', 'border')} | {'--bs-bg-body', '--bs-bg-1', '--bs-bg-2', '--bs-fg-body', '--bs-fg-2', '--bs-fg-3', '--bs-border-color', '--bs-link-color'}
missing = sorted((used & modern) - plain - set(re.findall(r'(--bs-[\w-]+): #', app)))
check('older browsers get plain colors', len(modern) > 30 and not missing, missing or len(modern))

with sync_playwright() as p:
    b = chrome(p)
    # As such a browser sees it: without light-dark(), with the rules it would use switched on
    def before_2024(route):
        text = route.fetch().text()
        text = re.sub(r'light-dark\(', 'unknown-dark(', text).replace('@supports not (color: unknown-dark(#000, #fff))', '@supports (color: red)')
        route.fulfill(body=text, content_type='text/css')
    colors = """el => { const s = getComputedStyle(el); return [s.color, s.backgroundColor] }"""
    seen = {}
    for name in ('now', 'older'):
        page = b.new_context(viewport={'width': 390, 'height': 800}).new_page()
        if name == 'older':
            page.route('**/*.css*', before_2024)
        page.goto(BASE + '/login.php')
        seen[name] = [page.locator(x).first.evaluate(colors) for x in ('.card', '#email', '.input-group-text', 'button[type=submit]', '.fg-secondary')]
        page.screenshot(path=f'shots/bs_{name}.png')
    as_rgb = lambda v: tuple(round(float(x)) for x in re.findall(r'[\d.]+', v)[:3]) if v.startswith('rgb') else v
    check('the sign-in page on a white card there too', as_rgb(seen['older'][0][1]) == (255, 255, 255) and as_rgb(seen['older'][1][1]) == (255, 255, 255), seen['older'])
    check('with dark text on it', sum(as_rgb(seen['older'][0][0])) < 150 and all('rgba(0, 0, 0, 0)' != c[1] for c in seen['older'][:4]), seen['older'])

    # Windows and menus
    dana = login(b, *DANA)
    dana.goto(BASE + '/contacts.php')
    dana.click('button:has-text("New contact")')
    dana.wait_for_selector('#contactModal[open]')
    dana.wait_for_timeout(400)
    check('a window dims and locks the page behind it', dana.evaluate("document.querySelector('#contactModal').matches(':modal')"))
    dana.keyboard.press('Escape')
    dana.wait_for_timeout(500)
    check('Escape closes it', not dana.locator('#contactModal[open]').count())
    phone = b.new_context(viewport={'width': 390, 'height': 800}, is_mobile=True, has_touch=True, storage_state=dana.context.storage_state()).new_page()
    phone.goto(BASE + '/')
    check('phone: the menu is closed at first', not phone.is_visible('#mainNav'))
    phone.tap('.navbar-toggler')
    phone.wait_for_timeout(500)
    phone.tap('#mainNav a[data-bs-toggle=menu] >> nth=-1')
    phone.wait_for_selector('#mainNav .menu.show')
    phone.wait_for_timeout(300)
    phone.screenshot(path='shots/bs_phone_menu.png')
    with phone.expect_navigation():
        phone.tap('#mainNav .menu.show >> text=My account')
    check('and goes where it says', phone.url.endswith('/account.php'), phone.url)
    phone.tap('.navbar-toggler')
    phone.wait_for_timeout(500)
    phone.tap('#mainNav .btn-close')
    phone.wait_for_timeout(600)
    check('its cross closes it', not phone.is_visible('#mainNav') and phone.evaluate("getComputedStyle(document.documentElement).overflowY") != 'hidden')
    check('no errors', dana.errors == [], dana.errors)
    b.close()
done()
