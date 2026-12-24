"""bin/check_faxes.php: is everything there in a restored copy?"""
from lib import *
import shutil

KEY = 'app/storage/secret.key'
path = lambda i: APP + '/storage/' + sql(f"select fax_file from faxes where fax_id={i}")


def look(app=APP):
    r = subprocess.run(['php', app + '/bin/check_faxes.php'], capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr


code, out = look()
total = sql('select count(*) from faxes where fax_file is not null')
check('everything there: says so', code == 0 and f'{total} checked' in out and 'All of them open' in out and 'Everything is here' in out, out)


def spoiled(i, change):
    """Looks with one file changed, then puts it back"""
    keep = open(path(i), 'rb').read()
    change(path(i), keep)
    try:
        return look()
    finally:
        open(path(i), 'wb').write(keep)


# Stored as it came
inbound('4125554601')
poll(); poll()
a = sql("select fax_id from faxes where fax_from='4125554601'")
code, out = spoiled(a, lambda p, was: os.remove(p))
check('a missing file is named', code == 1 and f'Fax {a}, received' in out and 'the file is missing' in out and "1 can't be opened" in out, out)
code, out = spoiled(a, lambda p, was: open(p, 'wb').write(was[:-200]))
check('one cut short', code == 1 and f'Fax {a}, ' in out and 'bytes instead of the' in out, out)
code, out = spoiled(a, lambda p, was: open(p, 'wb').write(b'x' * len(was)))
check('one that isn\'t a PDF any more', code == 1 and "isn't a PDF" in out, out)

# Encrypted
php("$id = val('SELECT client_id FROM clients ORDER BY client_id LIMIT 1'); prepareFaxEncryption(); q('UPDATE clients SET client_encrypt_faxes = 1 WHERE client_id = ?', [$id]);")
poll(); poll()
php("setSetting('cfg.mail.smtp_pass', json_encode(encryptSecret('hunter2')));")
code, out = look()
check('encrypted ones open too', code == 0 and 'of them encrypted' in out and open(path(a), 'rb').read(4) != b'%PDF', out)
check('names what secret.key opened', 'opens everything saved with it' in out and 'SMTP password' in out, out)
code, out = spoiled(a, lambda p, was: open(p, 'wb').write(was[:300] + bytes([was[300] ^ 1]) + was[301:]))
check('one changed byte in an encrypted one', code == 1 and f'Fax {a}, ' in out and 'damaged' in out, out)
before = sql('checksum table faxes, settings, audit_log, users')
look()
check('changes nothing', sql('checksum table faxes, settings, audit_log, users') == before)

# A restore somewhere else, against the same database
total = sql('select count(*) from faxes where fax_file is not null')
shutil.copytree('app', 'restored')
code, out = look('restored')
check('a whole copy passes', code == 0, out)
shutil.rmtree('restored/storage/faxes')
os.makedirs('restored/storage/faxes')
code, out = look('restored')
check('one without the documents doesn\'t', code == 1 and f"{total} can't be opened" in out and 'Something is missing' in out, out)
shutil.rmtree('restored')

# The key
key = open(KEY, 'rb').read()
os.remove(KEY)
code, out = look()
check('no secret.key: says what it can\'t open', code == 1 and 'secret.key is missing' in out and 'SMTP password' in out, out)
check('and doesn\'t make a new one', not os.path.exists(KEY))
open(KEY, 'w').write('ab' * 32)
code, out = look()
check('another install\'s secret.key', code == 1 and "isn't the right one" in out and 'SMTP password' in out and f'Fax {a}, ' in out, out)
open(KEY, 'wb').write(key)
check('all fine again', look()[0] == 0)

# Older database than the code
v = sql("select setting_value from settings where setting_key='schema_version'")
sql(f"UPDATE settings SET setting_value={int(v) - 1} WHERE setting_key='schema_version'")
code, out = look()
check('a backup from before an update: update it first', code == 1 and 'php bin/update_db.php first' in out, out)
sql(f"UPDATE settings SET setting_value={v} WHERE setting_key='schema_version'")
check('leaves nothing behind in the work folder', not [d for d in os.listdir(APP + '/storage/tmp') if not d.startswith('.')], os.listdir(APP + '/storage/tmp'))
done()
