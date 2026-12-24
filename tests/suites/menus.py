"""Row menus near the bottom of a list."""
"""Every row action menu on the admin lists must show all of its items, even with one or two rows."""
import sys
from playwright.sync_api import sync_playwright
from lib import APP, BASE, MOCK, NP, SHOTS, TZ, chrome, sql

results = []

def check(name, cond, extra=''):
    results.append(bool(cond))
    print(('PASS ' if cond else 'FAIL ') + name + (' -- ' + str(extra) if extra and not cond else ''))

def menu_fully_visible(page):
    """True when every item in the open menu is on screen and is the topmost element at its centre (not clipped or covered)."""
    return page.evaluate("""() => {
        const menu = document.querySelector('.menu.show');
        if (!menu) return 'no menu open';
        const bad = [];
        for (const item of menu.querySelectorAll('.menu-item')) {
            const r = item.getBoundingClientRect();
            const x = r.left + r.width / 2, y = r.top + r.height / 2;
            const hit = document.elementFromPoint(x, y);
            if (y > window.innerHeight || !hit || !menu.contains(hit)) bad.push(item.textContent.trim());
        }
        return bad.length ? 'hidden: ' + bad.join(', ') : true;
    }""")

with sync_playwright() as p:
    browser = chrome(p)
    for width, height in [(1360, 900), (390, 800)]:
        page = browser.new_context(viewport={'width': width, 'height': height}).new_page()
        page.goto(BASE + '/login.php')
        page.fill('#email', 'admin@msp.test')
        page.fill('#password', 'AdminPass123!')
        page.click('button[type=submit]')
        page.wait_for_load_state()

        for path in ['/admin/users.php?client=2', '/admin/users.php?role=admin', '/admin/clients.php?archived=1', '/admin/numbers.php?client=2', '/admin/clients.php']:
            page.goto(BASE + path)
            toggles = page.locator('table [data-bs-toggle="menu"]')
            n = toggles.count()
            for i in [n - 1, 0] if n > 1 else [0]:
                toggles.nth(i).click()
                page.wait_for_selector('.menu.show')
                page.wait_for_timeout(150)
                result = menu_fully_visible(page)
                check(f'{width}px {path} row {i + 1}/{n}', result is True, result)
                if width == 1360 and path == '/admin/users.php?client=2' and i == n - 1:
                    page.screenshot(path='shots/27_menu_last_row.png')
                page.keyboard.press('Escape')
                page.wait_for_timeout(100)
        # the menu still scrolls away with the page and closes normally
        page.goto(BASE + '/admin/users.php?role=admin')
        page.locator('table [data-bs-toggle="menu"]').first.click()
        page.wait_for_selector('.menu.show')
        page.mouse.click(5, 5)
        page.wait_for_timeout(150)
        check(f'{width}px menu closes on outside click', page.locator('.menu.show').count() == 0)
    # A phone's browser zooms out and jumps to the top when something sticks out of the page, even for a moment
    for n in range(10, 24):
        sql(f"INSERT INTO contacts (contact_client_id, contact_name, contact_fax, contact_created_at, contact_updated_at) SELECT client_id, 'Row {n}', '41255503{n}', NOW(), NOW() FROM clients WHERE client_name='Smith Dental'")
    phone = browser.new_context(viewport={'width': 390, 'height': 800}, is_mobile=True, has_touch=True).new_page()
    phone.goto(BASE + '/login.php')
    phone.fill('#email', 'admin@msp.test')
    phone.fill('#password', 'AdminPass123!')
    phone.click('button[type=submit]')
    phone.wait_for_load_state()
    phone.goto(BASE + '/contacts.php')
    last = phone.locator('table [data-bs-toggle="menu"]').last
    last.scroll_into_view_if_needed()
    phone.wait_for_timeout(200)
    before = phone.evaluate('scrollY')
    last.tap()
    phone.wait_for_selector('.menu.show')
    phone.wait_for_timeout(300)
    after = phone.evaluate('scrollY')
    check('phone: the page stays where it was', before > 0 and after == before, (before, after))
    check('phone: the whole menu shows', menu_fully_visible(phone) is True, menu_fully_visible(phone))
    phone.screenshot(path='shots/27_menu_phone.png')
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
