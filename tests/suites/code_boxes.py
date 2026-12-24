"""The six code boxes are there from the first frame."""
from lib import *
import pyotp, sys, io
from PIL import Image, ImageChops
pw = sql("select user_password_hash from users where user_email='dana@smithdental.test'")
sql(f"UPDATE users SET user_disabled_at=NULL, user_totp_secret=NULL, user_totp_enabled_at=NULL WHERE user_email='{DANA[0]}'; UPDATE clients SET client_require_two_step=0; DELETE FROM login_attempts; DELETE FROM trusted_devices")
unstep = lambda: sql("UPDATE users SET user_totp_last_step=NULL")
WATCH = """window.__s=[]; (function f(){ var i=document.querySelector('[data-code-boxes] input'), c=document.querySelector('.code-cells');
  if (i && c) { var s=[getComputedStyle(i).opacity, getComputedStyle(c).display, Math.round(i.getBoundingClientRect().height), document.querySelectorAll('.code-cells .active').length, document.activeElement===i].slice(0, 4).join(' '); if (window.__s[window.__s.length-1]!==s) window.__s.push(s); }
  requestAnimationFrame(f); })();"""
held = []; hold = [False]
def slow(route): held.append(route) if hold[0] else route.continue_()
with sync_playwright() as p:
    b = chrome(p)
    dana = login(b, *DANA); dana.goto(BASE + '/two_step_setup.php'); dana.click('summary'); totp = pyotp.TOTP(dana.inner_text('details code').replace(' ', ''))
    with dana.expect_navigation(): dana.fill('#code', totp.now())
    dana.wait_for_load_state(); dana.click("text=I've saved them"); dana.wait_for_load_state()
    for name, size, touch in (('computer', {'width': 1360, 'height': 950}, False), ('phone', {'width': 390, 'height': 800}, True)):
        ctx = b.new_context(viewport=size, has_touch=touch); pg = ctx.new_page(); errs = []; pg.on('pageerror', lambda e: errs.append(str(e)))
        ctx.add_init_script(WATCH); pg.route('**/app.js*', slow)
        unstep(); pg.goto(BASE + '/login.php'); pg.fill('#email', DANA[0]); pg.fill('#password', DANA[1]); hold[0] = True; pg.click('button:has-text("Sign in")', no_wait_after=True); pg.wait_for_url('**/two_step.php*', wait_until='commit')
        pg.wait_for_selector('.code-boxes', state='attached'); time.sleep(.3); early = pg.screenshot(animations='disabled', path=f'shots/i_{name}_before.png'); loaded = pg.evaluate("document.readyState"); hold[0] = False; [r.continue_() for r in held]; held.clear()
        pg.wait_for_load_state(); time.sleep(.4); late = pg.screenshot(animations='disabled', path=f'shots/i_{name}_after.png'); seen = pg.evaluate('window.__s')
        diff = ImageChops.difference(*(Image.open(io.BytesIO(x)).convert('RGB') for x in (early, late))).getbbox()
        check(f'{name}: the first picture was taken before the script ran', loaded != 'complete', loaded)
        check(f'{name}: the boxes look the same in every frame', len(seen) == 1, seen)
        check(f'{name}: the page looks the same before and after', diff is None, diff)
        with pg.expect_navigation(): pg.keyboard.type('000000')
        pg.wait_for_load_state(); time.sleep(.4); seen = pg.evaluate('window.__s'); check(f'{name}: nor after a wrong code', len(seen) == 1 and pg.locator('.code-boxes.wrong').count() == 1, seen)
        unstep()
        with pg.expect_navigation(): pg.keyboard.type(totp.now())
        pg.wait_for_load_state(); check(f'{name}: still signs in by itself', 'two_step' not in pg.url and not errs, (pg.url, errs)); ctx.close()
    sql('DELETE FROM login_attempts'); unstep()
    ctx = b.new_context(java_script_enabled=False, viewport={'width': 1360, 'height': 950}); pg = ctx.new_page()
    pg.goto(BASE + '/login.php'); pg.fill('#email', DANA[0]); pg.fill('#password', DANA[1]); pg.click('button:has-text("Sign in")'); pg.wait_for_load_state(); pg.screenshot(path='shots/i_nojs.png')
    pg.fill('#code', totp.now()); check('without JavaScript: one plain box', not pg.is_visible('.code-cells') and pg.locator('#code').bounding_box()['height'] > 30)
    pg.click('form:has(#code) button[type=submit]'); pg.wait_for_load_state(); check('without JavaScript: works', 'two_step' not in pg.url, pg.url)
    b.close()
sql(f"UPDATE users SET user_totp_secret=NULL, user_totp_enabled_at=NULL WHERE user_email='{DANA[0]}'")
done()
