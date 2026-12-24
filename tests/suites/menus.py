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
        const menu = document.querySelector('.dropdown-menu.show');
        if (!menu) return 'no menu open';
        const bad = [];
        for (const item of menu.querySelectorAll('.dropdown-item')) {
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
        page.fill('#email', 'admin@pittpc.test')
        page.fill('#password', 'AdminPass123!')
        page.click('button[type=submit]')
        page.wait_for_load_state()

        for path in ['/admin/users.php?client=2', '/admin/users.php?role=admin', '/admin/clients.php?archived=1', '/admin/numbers.php?client=2', '/admin/clients.php']:
            page.goto(BASE + path)
            toggles = page.locator('table [data-bs-toggle="dropdown"]')
            n = toggles.count()
            for i in [n - 1, 0] if n > 1 else [0]:
                toggles.nth(i).click()
                page.wait_for_selector('.dropdown-menu.show')
                page.wait_for_timeout(150)
                result = menu_fully_visible(page)
                check(f'{width}px {path} row {i + 1}/{n}', result is True, result)
                if width == 1360 and path == '/admin/users.php?client=2' and i == n - 1:
                    page.screenshot(path='shots/27_menu_last_row.png')
                page.keyboard.press('Escape')
                page.wait_for_timeout(100)
        # the menu still scrolls away with the page and closes normally
        page.goto(BASE + '/admin/users.php?role=admin')
        page.locator('table [data-bs-toggle="dropdown"]').first.click()
        page.wait_for_selector('.dropdown-menu.show')
        page.mouse.click(5, 5)
        page.wait_for_timeout(150)
        check(f'{width}px menu closes on outside click', page.locator('.dropdown-menu.show').count() == 0)
    browser.close()

print(f'\n{sum(results)}/{len(results)} passed')
sys.exit(0 if all(results) else 1)
