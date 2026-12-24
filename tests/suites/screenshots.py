"""Takes the README's screenshots, with made-up data (only when asked for by name)"""
from lib import *
import lib
import random
from PIL import Image

random.seed(7)
# Mid-afternoon in the pictures, whenever they're taken
gmt = int(subprocess.run(['date', '-u', '+%H'], capture_output=True, text=True).stdout)
zone = (15 - gmt + 12) % 24 - 12
sql(f"""REPLACE INTO settings VALUES ('cfg.timezone', '"Etc/GMT{-zone:+d}"')""" if zone else "REPLACE INTO settings VALUES ('cfg.timezone', '\"UTC\"')")
lib.TZ = php('echo (new DateTime())->format("P");')
OUT = 'shots/docs'
os.makedirs(OUT, exist_ok=True)

# ---------------------------------------------------------------- a believable month
CLIENTS = {
    'Maple Street Dental': (['4125550140', 'Front desk', 1], ['4125550141', 'Billing', 0]),
    'Harmon Family Law': (['7245550118', 'Main', 0],),
    'Northside Physical Therapy': (['4125550166', 'Main', 1],),
    'Bright Smiles Orthodontics': (['4125550173', 'Main', 0],),
}
CONTACTS = [('Valley Imaging', '4125550121'), ('Dr. Amara Osei, DDS', '4125550122'), ('Keystone Dental Lab', '7245550123'), ('Three Rivers Pharmacy', '4125550124'),
            ('Delta Claims', '8005550125'), ('Westfield Oral Surgery', '4125550126'), ('County Records Office', '4125550127'), ('Laurel Pediatrics', '7245550128')]
SUBJECTS = ['Referral for M. Torres', 'X-ray request', 'Signed consent form', 'Claim 20931', 'Lab slip', 'Records request', 'Insurance verification']

sql("DELETE FROM faxes; DELETE FROM contacts; DELETE FROM user_numbers; DELETE FROM audit_log; DELETE FROM fax_numbers; DELETE FROM users WHERE user_role <> 'admin'; DELETE FROM clients; UPDATE users SET user_name='Alex Morgan'")
pw = php('echo password_hash("ClientPass123!", PASSWORD_DEFAULT);')
ids = {}
for name, lines in CLIENTS.items():
    sql(f"INSERT INTO clients (client_name, client_created_at) VALUES ('{name}', NOW())")
    c = ids[name] = sql(f"SELECT client_id FROM clients WHERE client_name='{name}'")
    for digits, label, machine in lines:
        sql(f"INSERT INTO fax_numbers (number_client_id, number_digits, number_label, number_has_machine, number_created_at) VALUES ({c}, '{digits}', '{label}', {machine}, NOW())")
    sql(f"INSERT INTO users (user_client_id, user_role, user_name, user_email, user_password_hash, user_created_at) VALUES ({c}, 'client_admin', 'Priya Nair', 'priya{c}@office.test', '{pw}', NOW())")
    for who, digits in CONTACTS:
        sql(f"INSERT INTO contacts (contact_client_id, contact_name, contact_fax, contact_created_at, contact_updated_at) VALUES ({c}, '{who}', '{digits}', NOW(), NOW())")

rows = []
for name, share in zip(CLIENTS, (1.0, .45, .6, .3)):
    c = ids[name]
    numbers = [line.split('\t') for line in sql(f'SELECT number_id, number_digits FROM fax_numbers WHERE number_client_id={c}').splitlines()]
    user = sql(f'SELECT user_id FROM users WHERE user_client_id={c}')
    for day in range(60):
        weekday = int(sql(f'SELECT WEEKDAY(NOW() - INTERVAL {day} DAY)')) if name == 'Maple Street Dental' else day % 7
        for _ in range(int((1 if weekday > 4 else random.randint(4, 11)) * share * (1 if day < 30 else .85))):
            nid, digits = random.choice(numbers)
            who, other = random.choice(CONTACTS)
            way = 'in' if random.random() < .6 else 'out'
            state = 'received' if way == 'in' else ('failed' if random.random() < .04 else 'delivered')
            when = f"DATE(NOW()) - INTERVAL {day} DAY + INTERVAL {random.randint(8 * 60, 16 * 60)} MINUTE" if day else f'NOW() - INTERVAL {random.randint(5, 240)} MINUTE'
            read = 'NULL' if way == 'in' and day == 0 and random.random() < .5 else 'NOW()'
            frm, to = (other, digits) if way == 'in' else (digits, other)
            subject = f"'{random.choice(SUBJECTS)}'" if way == 'out' else 'NULL'
            error = "'Busy'" if state == 'failed' else 'NULL'
            rows.append(f"('skyetel',{c},{nid},'{way}','{state}','{frm}','{to}',{subject},{error},{random.choice([1, 1, 2, 2, 3, 4, 6])},{user if way == 'out' else 'NULL'},{when},{read},NOW(),NOW(),NOW())")
sql('INSERT INTO faxes (fax_provider, fax_client_id, fax_number_id, fax_direction, fax_status, fax_from, fax_to, fax_subject, fax_remote_error, fax_pages, fax_sent_by_user_id, fax_time, fax_read_at, fax_notified_at, fax_created_at, fax_updated_at) VALUES ' + ','.join(rows))
maple = ids['Maple Street Dental']
sql(f"INSERT INTO faxes (fax_provider, fax_client_id, fax_number_id, fax_direction, fax_status, fax_from, fax_to, fax_subject, fax_remote_error, fax_pages, fax_sent_by_user_id, fax_time, fax_notified_at, fax_created_at, fax_updated_at) SELECT 'skyetel', {maple}, number_id, 'out', 'failed', number_digits, '4125550126', 'Referral for M. Torres', 'No answer', 2, (SELECT user_id FROM users WHERE user_client_id={maple}), NOW() - INTERVAL 3 MINUTE, NOW(), NOW(), NOW() FROM fax_numbers WHERE number_digits='4125550140'")
failed = sql('SELECT MAX(fax_id) FROM faxes')
php('''$p = new FPDF('P', 'pt', 'Letter'); $p->SetMargins(72, 72); foreach ([1, 2] as $n) { $p->AddPage(); $p->SetFont('Helvetica', 'B', 22); $p->Cell(0, 30, 'Maple Street Dental', 0, 1);
    $p->SetFont('Helvetica', '', 11); $p->Cell(0, 16, '120 Maple Street, Pittsburgh, PA', 0, 1); $p->Ln(20); $p->SetFont('Helvetica', 'B', 15); $p->Cell(0, 24, $n === 1 ? 'Referral' : 'Notes', 0, 1);
    $p->SetFont('Helvetica', '', 11); foreach ($n === 1 ? ['To: Westfield Oral Surgery', 'Patient: M. Torres', 'Reason: Evaluation of lower right third molar', 'Enclosed: Notes from the last visit'] : ['Seen for a routine cleaning. Mild soreness on the lower right.', 'X-rays will follow separately.'] as $l) { $p->Cell(0, 20, $l, 0, 1); }
    $p->Ln(14); $p->MultiCell(0, 17, 'Please see this patient at your earliest convenience and send your findings back to our office. Call the front desk with any questions.'); } $p->Output('F', 'tmp/referral.pdf');''')
php("foreach (all('SELECT fax_id FROM faxes ORDER BY fax_time DESC LIMIT 60') as $f) { copy('tmp/referral.pdf', storagePath('tmp/x.pdf')); storeFaxFile((int) $f['fax_id'], storagePath('tmp/x.pdf')); } setSetting('poll_last_run', now()); setSetting('poll_last_ok', now()); setSetting('poll_last_error', null);")


def save(name, path):
    im = Image.open(path).convert('RGB').quantize(192, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE)
    im.save(f'{OUT}/{name}.png', optimize=True)
    print(name, im.size, os.path.getsize(f'{OUT}/{name}.png') // 1024, 'KB')


with sync_playwright() as p:
    b = chrome(p)

    def person(user, password, width=1240, height=860, **more):
        ctx = b.new_context(viewport={'width': width, 'height': height}, device_scale_factor=1.5, **more)
        page = ctx.new_page()
        page.goto(BASE + '/login.php')
        page.fill('#email', user)
        page.fill('#password', password)
        page.click('button[type=submit]')
        page.wait_for_load_state()
        return page

    def shot(page, name, path, before=None, height=None):
        if height:
            page.set_viewport_size({'width': page.viewport_size['width'], 'height': height})
        page.goto(BASE + path)
        if before:
            before()
        page.wait_for_timeout(500)
        page.screenshot(path='tmp/s.png')
        save(name, 'tmp/s.png')

    office = person(f'priya{maple}@office.test', 'ClientPass123!')
    shot(office, 'dashboard', '/')
    shot(office, 'failed', f'/fax.php?id={failed}', height=760)

    def compose():
        office.fill('#to', '412-555-0121')
        office.fill('#to_name', 'Valley Imaging')
        office.click('button:has-text("Add another recipient")')
        office.locator('input[placeholder="(412) 555-1234"]').last.fill('724-555-0123')
        office.locator('input[placeholder="Name (optional)"]').last.fill('Keystone Dental Lab')
        office.fill('#subject', 'Referral for M. Torres')
        office.set_input_files('#files', PDF)
    shot(office, 'send', '/send.php', compose, height=1000)
    admin = person(*ADMIN)
    shot(admin, 'admin', '/')
    # Another MSP's look
    from PIL import ImageDraw, ImageFont
    logo = Image.new('RGBA', (760, 160), (0, 0, 0, 0))
    draw = ImageDraw.Draw(logo)
    draw.arc((10, 30, 130, 150), 180, 360, fill='white', width=16)
    draw.arc((50, 60, 170, 180), 180, 360, fill='white', width=16)
    draw.text((205, 38), 'Riverbend IT', font=ImageFont.truetype('DejaVuSans-Bold.ttf', 76), fill='white')
    logo.save('tmp/logo.png')
    admin.goto(BASE + '/admin/settings.php?tab=look')
    admin.fill('#f_brand_color', '#0f766e')
    admin.set_input_files('#f_brand_logo', 'tmp/logo.png')
    admin.click('.card-footer button[type=submit]')
    admin.wait_for_load_state()
    shot(office, 'look', '/', height=500)
    admin.goto(BASE + '/admin/settings.php?tab=look')
    admin.fill('#f_brand_color', '#1e3a5f')
    admin.check('#f_brand_logo_remove')
    admin.click('.card-footer button[type=submit]')
    admin.wait_for_load_state()

    phone = person(f'priya{maple}@office.test', 'ClientPass123!', 390, 760, is_mobile=True, has_touch=True)
    parts = []
    for i, path in enumerate(('/', '/inbox.php', f'/fax.php?id={failed}')):
        phone.goto(BASE + path)
        phone.wait_for_timeout(500)
        phone.screenshot(path=f'tmp/p{i}.png')
        parts.append(Image.open(f'tmp/p{i}.png').convert('RGB'))
    w, h = parts[0].size
    sheet = Image.new('RGB', (w * 3 + 80, h), 'white')
    for i, im in enumerate(parts):
        sheet.paste(im, (i * (w + 40), 0))
    sheet.save('tmp/phones.png')
    save('phone', 'tmp/phones.png')
    b.close()
check('taken', len(os.listdir(OUT)) == 6)
done()
