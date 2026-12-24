"""An MSP's own logo, icon and color"""
from lib import *
import io
from PIL import Image, ImageDraw

sql("DELETE FROM settings WHERE setting_key LIKE 'cfg.brand%'")


def picture(name, size, draw=None, mode='RGBA', fmt='PNG', bg=(0, 0, 0, 0)):
    im = Image.new(mode, size, bg if mode == 'RGBA' else (20, 120, 80))
    if draw:
        draw(ImageDraw.Draw(im))
    im.save(f'tmp/{name}', fmt)
    return f'tmp/{name}'


def leaf(d):
    d.rounded_rectangle((20, 20, 230, 230), 60, fill=(255, 255, 255, 255))
    d.ellipse((290, 60, 420, 190), fill=(255, 255, 255, 255))


wide = picture('logo.png', (1200, 250), leaf)
square = picture('icon.png', (800, 800), lambda d: d.ellipse((40, 40, 760, 760), fill=(200, 40, 90, 255)))
fetch = lambda path: requests.get(BASE + path, proxies=NP)
img = lambda path: Image.open(io.BytesIO(fetch(path).content))
pixel = lambda im, x, y: im.convert('RGBA').getpixel((x, y))
near = lambda a, b: all(abs(x - y) <= 3 for x, y in zip(a, b))

# ================ As it comes
r = fetch('/login.php').text
check('standard look: nothing extra in the page', '<style>:root' not in r and '/assets/icons/icon-48.png' in r and 'content="#1e3a5f"' in r)
check('an icon address with nothing behind it still works', fetch('/brand.php?f=icon-192').headers['Content-Type'] == 'image/png' and img('/brand.php?f=icon-192').size == (192, 192))
check('no logo: not found. Anything else: not found', [fetch('/brand.php?f=' + f).status_code for f in ('logo', 'icon', '../config', '../../secret', 'logo.png', '')] == [404] * 6)

with sync_playwright() as p:
    b = chrome(p)
    a = login(b, *ADMIN)
    a.on('dialog', lambda d: d.accept())
    d = login(b, *DANA)

    def save(color=None, bar=None, logo=None, icon=None, remove=()):
        a.goto(BASE + '/admin/settings.php?tab=look')
        if color is not None:
            a.fill('#f_brand_color', color)
        if bar:
            a.select_option('#f_brand_bar', bar)
        if logo:
            a.set_input_files('#f_brand_logo', logo)
        if icon:
            a.set_input_files('#f_brand_icon', icon)
        for name in remove:
            a.check(f'#f_brand_{name}_remove')
        a.click('.card-footer button[type=submit]')
        a.wait_for_load_state()
        return a.inner_text('main')

    css = lambda page, sel, prop: page.evaluate('([s, p]) => getComputedStyle(document.querySelector(s))[p]', [sel, prop])
    rgb = lambda h: f"rgb({int(h[1:3], 16)}, {int(h[3:5], 16)}, {int(h[5:7], 16)})"

    # ================ Color
    a.goto(BASE + '/admin/settings.php?tab=look')
    a.screenshot(path='shots/look_settings.png', full_page=True)
    a.fill('#f_brand_color', '0f766e')
    check('the picker follows what\'s typed', a.input_value('[data-color-pick]') == '#0f766e')
    a.evaluate("document.querySelector('[data-color-pick]').value = '#112233'; document.querySelector('[data-color-pick]').dispatchEvent(new Event('input'))")
    check('and the other way round', a.input_value('#f_brand_color') == '#112233')
    t = save('teal')
    check('a color that isn\'t one: says so, saves nothing', 'must be six digits' in t and not sql("select 1 from settings where setting_key='cfg.brand_color'"), t[:200])
    check('nor anything that could break out of the page', 'must be six digits' in save('#0f7;}<') and '<style>:root' not in fetch('/login.php').text)
    t = save('0F766E')
    check('saved', 'Saved color' in t, t[:200])
    d.goto(BASE + '/')
    check('top bar and buttons', css(d, '.app-navbar', 'backgroundColor') == rgb('#0f766e') and css(d, '.btn-solid.theme-primary', 'backgroundColor') == rgb('#0f766e'), css(d, '.app-navbar', 'backgroundColor'))
    d.screenshot(path='shots/look_teal.png')
    check('the browser\'s own bar on phones', d.get_attribute('meta[name=theme-color]', 'content') == '#0f766e' and fetch('/manifest.php').json()['theme_color'] == '#0f766e')
    m = fetch('/manifest.php').json()['icons']
    ims = [img(i['src']) for i in m]
    check('icons in the color, in every size', [f'{i.width}x{i.height}' for i in ims] == [i['sizes'] for i in m] and all('/brand.php' in i['src'] for i in m) and near(pixel(ims[1], 256, 40), (15, 118, 110, 255)), pixel(ims[1], 256, 40))
    check('round corners on one, filled to the edge on the other', pixel(ims[1], 2, 2)[3] == 0 and near(pixel(ims[2], 2, 2), (15, 118, 110, 255)))
    check('with the printer on it', near(pixel(ims[2], 256, 190), (255, 255, 255, 255)), pixel(ims[2], 256, 190))
    ims[1].save('shots/look_icon.png')
    php("sendMail('look@office.test', 'Look', emailLayout('Look', emailButton('https://x.test', 'Open')));")
    h = mails('look@office.test')[0]['html']
    check('emails too', h.count('background:#0f766e;color:#ffffff') == 2 and '#1e3a5f' not in h)

    # ================ Light colors get dark text
    save('#facc15')
    d.goto(BASE + '/')
    check('yellow: dark text on buttons and bar', css(d, '.btn-solid.theme-primary', 'color') == rgb('#111827') and not d.locator('.navbar[data-bs-theme=dark]').count() and d.locator('.app-navbar .btn-solid.theme-inverse').count() == 1)
    ink = d.evaluate("getComputedStyle(document.documentElement).getPropertyValue('--app-brand-ink')").strip()
    check('and a darker shade where it\'s text on white', float(php(f"echo colorContrast('{ink}', '#ffffff');")) >= 4.5, ink)
    d.screenshot(path='shots/look_yellow.png')
    low = [c for c in ('#000000', '#ffffff', '#ff0000', '#808080', '#00ff00', '#0000ff', '#777777', '#e11d48', '#f97316', '#0ea5e9') if float(php(f"configSet('brand_color', '{c}'); echo colorContrast(brandColor(), onBrand());")) < 4]
    check('text can be read on any color', not low, low)
    check('dark printer on a yellow icon', near(pixel(img('/brand.php?f=maskable-512'), 256, 190), (17, 24, 39, 255)))

    # ================ Logo
    t = save('#0f766e', logo=wide)
    check('logo saved', 'logo' in t and 'Remove it' in t, t[:200])
    url = d.goto(BASE + '/') and d.get_attribute('.navbar-brand img', 'src')
    lg = img(url)
    check('kept its shape, made smaller', lg.size == (640, 133), lg.size)
    check('see-through stays see-through', pixel(lg, 630, 5)[3] == 0 and pixel(lg, 65, 65)[3] == 255)
    check('in place of the name, which screen readers still get', d.get_attribute('.navbar-brand img', 'alt') == 'Fax Portal' and 'Fax Portal' not in d.inner_text('.navbar-brand'))
    d.screenshot(path='shots/look_logo.png')
    s = b.new_page(viewport={'width': 1000, 'height': 760})
    s.goto(BASE + '/login.php')
    check('and on the sign-in page, on the color it was made for', s.locator('.auth-mark.in-color img').count() == 1 and s.locator('.auth-logo').count() == 0)
    s.screenshot(path='shots/look_signin.png')
    c = fetch(url).headers['Cache-Control']
    check('browsers keep it until it changes', 'immutable' in c, c)
    save(bar='white')
    d.goto(BASE + '/')
    check('white bar', css(d, '.app-navbar', 'backgroundColor') == 'rgb(255, 255, 255)' and d.locator('.app-navbar .btn-solid.theme-primary').count() == 1 and d.get_attribute('meta[name=theme-color]', 'content') == '#ffffff')
    d.screenshot(path='shots/look_white.png')

    # ================ Square icon
    before = d.get_attribute('link[rel=icon]', 'href')
    save(icon=square)
    d.goto(BASE + '/')
    after = d.get_attribute('link[rel=icon]', 'href')
    check('own icon, at a new address so it\'s fetched again', after != before and '/brand.php?f=icon-48' in after, (before, after))
    check('its colors', near(pixel(img('/brand.php?f=icon-512'), 256, 256), (200, 40, 90, 255)) and pixel(img('/brand.php?f=icon-512'), 3, 3)[3] == 0)
    check('on white, clear of the edges, where phones cut a shape out', near(pixel(img('/brand.php?f=maskable-512'), 3, 3), (255, 255, 255, 255)) and near(pixel(img('/brand.php?f=maskable-512'), 256, 60), (255, 255, 255, 255)) and near(pixel(img('/brand.php?f=apple-touch-icon'), 90, 90), (200, 40, 90, 255)))

    # ================ Files that aren't pictures
    files = lambda: sorted((f, os.path.getmtime(f'{APP}/storage/branding/{f}')) for f in os.listdir(APP + '/storage/branding'))
    was = files()
    open('tmp/evil.png', 'w').write('<?php echo 1; ?>')
    open('tmp/evil.svg', 'w').write('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>')
    picture('huge.png', (3200, 10))
    picture('ok.gif', (100, 100), mode='RGB', fmt='GIF')
    open('tmp/fat.png', 'wb').write(open(wide, 'rb').read() + b'\0' * (2 * 1048576))
    open('tmp/cut.png', 'wb').write(open(square, 'rb').read()[:400])
    msgs = [save(logo='tmp/' + f) for f in ('evil.png', 'evil.svg', 'huge.png', 'ok.gif', 'fat.png')]
    check('refused, each with why', all('Nothing was saved' in x for x in msgs) and [('Use a PNG or JPEG' in m, 'by 10 pixels' in m, 'too big' in m) for m in msgs] == [(True, False, False), (True, False, False), (False, True, False), (True, False, False), (False, False, True)], [m[-260:] for m in msgs])
    check('and nothing changed', files() == was)
    # Something hidden behind a real picture doesn't survive
    im = open(wide, 'rb').read() + b'<?php system($_GET[0]); ?>'
    open('tmp/tail.png', 'wb').write(im)
    save(logo='tmp/tail.png')
    check('pictures are redrawn, so nothing comes along', b'<?php' not in fetch('/brand.php?f=logo').content and 'logo' in a.inner_text('main'))
    photo = picture('photo.jpg', (900, 300), mode='RGB', fmt='JPEG')
    save(logo=photo)
    check('a JPEG works', img('/brand.php?f=logo').size == (480, 160), img('/brand.php?f=logo').size)

    # ================ Only for global admins
    tk = d.get_attribute('input[name=csrf]', 'value')
    r = d.context.request.post(BASE + '/admin/settings.php?tab=look', form={'csrf': tk, 'tab': 'look', 'action': 'save', 'brand_color': '#000000', 'brand_bar': 'color'})
    check('clients can\'t change it', r.status == 403 and sql("select setting_value from settings where setting_key='cfg.brand_color'") == '"#0f766e"')
    # Saving another tab leaves it alone
    a.goto(BASE + '/admin/settings.php?tab=general')
    a.click('.card-footer button[type=submit]')
    a.wait_for_load_state()
    check('other tabs leave it alone', 'Nothing changed' in a.inner_text('main') and files())

    # ================ Files gone (a restore without the storage folder), and back to standard
    os.rename(APP + '/storage/branding', APP + '/storage/branding.away')
    d.goto(BASE + '/')
    check('files gone: the name and standard icon are back, nothing broken', 'Fax Portal' in d.inner_text('.navbar-brand') and '/assets/icons/icon-48.png' in d.get_attribute('link[rel=icon]', 'href') and fetch('/brand.php?f=icon-192').status_code == 200)
    os.rename(APP + '/storage/branding.away', APP + '/storage/branding')
    save('#1e3a5f', 'color', remove=('logo', 'icon'))
    check('back to standard, with no files left', '<style>:root' not in fetch('/login.php').text and '/assets/icons/icon-48.png' in fetch('/login.php').text and not files(), files())
    check('in the audit log', int(sql("select count(*) from audit_log where log_action='settings_changed' and log_details like 'Logo and color:%'")) >= 6)
    check('no errors in the browser', not a.errors and not d.errors, (a.errors, d.errors))
    b.close()
done()
