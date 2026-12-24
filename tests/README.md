# Tests

They use the portal the way people do, in a real browser: signing in, sending, receiving, reading the emails that come out. Skyetel is played by `mock_skyetel.php`, so no fax is ever sent.

```
bash tests/run.sh                 all of them (about 10 minutes)
bash tests/run.sh junk outbox     only these, after the two they all build on
bash tests/run.sh --list          what each one covers
```

**On GitHub** they run by themselves on every push (`.github/workflows/tests.yml`). See the **Actions** tab. When something fails, the run has the full output and screenshots attached.

**Nothing real is touched.** The runner copies the portal to a work folder (`/tmp/fax-portal-tests`) with its own `config.php`, and makes a database called `fax_portal_tests`, which it drops at the end. Even so, run them on a computer of your own or on GitHub, not on the server your clients use.

## Running them yourself

On Debian or Ubuntu, with PHP and MariaDB already there:

```
apt install qpdf poppler-utils libreoffice-writer-nogui chromium
pip install -r tests/requirements.txt
```

The runner says what's missing. It looks for Chrome or Chromium; without either, `playwright install chromium` gets one.

| Setting | Default | |
|---|---|---|
| `FAX_TEST_MYSQL` | `mysql -uroot` | How to get into MariaDB as someone who may make databases and users |
| `FAX_TEST_DB_HOST` | `localhost` | Where the portal finds it |
| `FAX_TEST_DB` | `fax_portal_tests` | Dropped and made again, so it has to end in `_tests` |
| `FAX_TEST_WORK` | `/tmp/fax-portal-tests` | Emptied at the start of each run; output and screenshots stay in `logs/` and `shots/` |
| `FAX_TEST_CHROME` | the installed one | |
| `FAX_TEST_NEXTCLOUD` | none | A Nextcloud made ready by `tests/nextcloud.sh`. Without it that suite is skipped, on GitHub too |

## Adding to them

A suite is a Python file in `suites/`, named in the list at the top of `run.sh`. Its first line says what it covers. `lib.py` has the usual steps: `inbound()` faxes the client, `poll()` runs the every-minute job, `advance()` delivers a sent fax or makes it fail, `mails()` reads what was emailed, `sql()` and `php()` look inside, and `check()` says what should be true.

`basics` sets up a client with users and numbers. Every suite after it starts from that same point, whatever the others did.

`bash tests/run.sh screenshots` takes the README's pictures again, with made-up data. They end up in the work folder's `shots/docs/`; copy the ones that changed to `docs/screenshots/`.

`tables.sh` checks that `sql/updates/` and `sql/schema.sql` end up with the same tables.

What they can't tell you: whether the real Skyetel still answers the way `mock_skyetel.php` does, whether notifications reach real phones, and how things look in Safari and Firefox, since they only use Chrome.
