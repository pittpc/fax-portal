# PittPC Fax Portal

A web portal where PittPC's clients send and receive faxes on their Skyetel fax numbers.

- **Clients' staff** sign in to a dashboard (new faxes, received and sent in the last 30 days, failed sends, a chart of faxes per day, their fax numbers and the latest faxes) and see their faxes (Received, Sent, or All together, with **Mark all as read**, with the reason a fax failed shown on hover, and a date filter), print, download, mark read or delete several faxes at once, mark a received fax as theirs to handle and leave a note on it for the rest of the office, keep contacts the whole office shares, send faxes (PDFs, pictures, and Word/Excel/TIFF when LibreOffice is installed) with an optional cover page, preview before sending, forward or reply to a received fax, and send a fax again (from the fax page, or straight from the list when it failed, including faxes sent from a fax machine or by email). They get an email when a fax comes in, when one they sent is delivered or fails, and when something goes wrong that nobody would notice (a fax to the office didn't come through, a fax from the fax machine failed, or the fax machine stopped printing). Any fax that didn't go as planned explains, in plain words, what happened and what to do next (on the fax page, on hover in the lists, and in the failure email), and **Help with faxes** in the user menu covers fax machine troubleshooting for the offices that have one.
- **Global admins** (PittPC staff) manage clients, their fax numbers (picked straight from the Skyetel account, with fax switched on from here), and their users (email invites). Admins see every client's faxes, faxes on numbers nobody owns yet, system status, monthly usage by client (faxes, pages and Skyetel's cost, with a CSV for billing) and an audit log. **Debug view** on any fax (in its Skyetel box or the ⋯ menu, and from the audit log) shows Skyetel's live record next to what's stored, how the portal reads it, the fax machine hand-off it was paired with, and a timeline with the audit log, with buttons to check it with Skyetel now or download its PDF again. It opens hidden and deleted faxes too. Their dashboard covers every client, ranks the busiest ones, and lists anything that needs attention (Skyetel checks stopped or failing, faxes stuck sending, unassigned faxes, failed downloads, email errors, database updates).

Each user can set rows per page and compact tables under My account > Display.

It is a small standalone PHP/MariaDB app: no framework, no Composer, no build step. PHPMailer, FPDF, a passkey library, Bootstrap and a QR code script are in the repo.

## Requirements

- PHP 8.1 or newer with `pdo_mysql`, `curl`, `gd`, `fileinfo`, `mbstring`, `openssl`, `sodium`, `zip`, and `proc_open` allowed
- MariaDB 10.5+ or MySQL 8+
- `qpdf` (joins the cover page and documents into one PDF): `apt install qpdf`
- Optional: LibreOffice, to accept Word, Excel, text and TIFF files: `apt install libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-draw-nogui`
- A Skyetel API key (Skyetel Portal > Settings > API Keys)

## Install on HestiaCP

Replace `USER` with the Hestia user and `fax.pittpc.com` with the portal's address.

1. **Add the web domain** in Hestia and turn on SSL (Let's Encrypt).

2. **Put the app in the domain's `private` folder** and point `public_html` at its `public` folder. Hestia's PHP `open_basedir` allows `private/`, so the code, config and stored faxes stay out of the web root and PHP can still reach them.
   ```
   cd /home/USER/web/fax.pittpc.com
   tar xzf pittpc-fax.tar.gz -C private/        # or git clone into private/pittpc-fax
   rm -rf public_html
   ln -s private/pittpc-fax/public public_html
   ```

3. **Create a database** in Hestia (Hestia adds the `USER_` prefix), then load the tables:
   ```
   mysql -u USER_fax -p USER_fax < private/pittpc-fax/sql/schema.sql
   ```

4. **Point it at the database:**
   ```
   cd private/pittpc-fax
   cp config.sample.php config.php
   chmod 640 config.php
   ```
   Fill in the `db` section. Everything else is set from the portal in step 7.

5. **Install qpdf** (as root): `apt install qpdf`. Optionally install LibreOffice and set `soffice_path` to `/usr/bin/soffice` in `config.php`.

6. **Create your admin account:**
   ```
   php bin/create_admin.php you@pittpc.com "Your Name"
   ```

7. **Sign in** at `https://fax.pittpc.com` and open **Admin > Settings**:
   - **General:** the portal address (`https://fax.pittpc.com`), your company name and support contact, time zone.
   - **Skyetel:** the API SID and secret (Skyetel portal > Settings > API Keys). Use **Test Skyetel**.
   - **Email:** the send-from address. Leave the SMTP server empty to send through the server's own mail (Exim on Hestia), or use an SMTP account. Use **Send a test email**.

8. **Add the cron job** in Hestia (Cron Jobs, as USER, every minute):
   ```
   php /home/USER/web/fax.pittpc.com/private/pittpc-fax/cron/poll.php >/dev/null
   ```

9. **Open Admin > System status.** Every check should be green.

**Back up `storage/secret.key` with the database** (see Backup and restore). The Skyetel secret, SMTP password and two-step sign-in keys are stored encrypted, and this file is the key. It's created the first time one of them is saved. Without it, a restored database can't read them: Settings asks for them again, and people with two-step sign-in need a recovery code or a reset.

**Visitor IP addresses.** With nginx in front of Apache (Hestia's default), the portal recognises its own proxy and reads each visitor's real address from the headers nginx adds. Nothing to set up. A request from the server's own address can only come from software on that server. If you put another proxy in front on a different machine, add its address under **Settings > Security**; System status tells you when that's needed.

`public/.user.ini` raises PHP's upload limits for this site to fit 20 MB of attachments. If System status still shows the PHP defaults, set `upload_max_filesize = 25M` and `post_max_size = 30M` for the domain.

## Updating

After updating the code, apply any database changes:
```
php bin/update_db.php
```
It does nothing when there's nothing to apply, so it's safe to run every time. System status shows a warning when an update is waiting.

Some updates change tables the code can't do without. Until they're applied, everyone sees a "Back in a minute" page (global admins see the command to run), and new faxes wait at the provider. So run both together: `git apply the.patch && php bin/update_db.php`.

An existing `config.php` keeps working. Its values are what **Admin > Settings** shows until you save something there; a saved value then takes priority. Only the database, storage folder, qpdf and LibreOffice paths stay in `config.php` only, since changing them needs server access anyway.

## Backup and restore

Four things make up the portal. All are under its folder except the database:

| | What's lost without it |
|---|---|
| The database | Everything |
| `storage/faxes/` | The documents. Who sent what to whom stays in the database |
| `storage/secret.key` | Encrypted faxes, for good. Also the saved API secret, SMTP password, two-step sign-in and Nextcloud passwords, which would all have to be set up again |
| `config.php` | The database password and paths |

HestiaCP's own backups (`v-backup-user`) have all four when the portal is inside the domain's folder. Check that the folder isn't on the user's backup exclusions. Whoever holds such a backup can read encrypted faxes too, since the key is in it: keep it somewhere encrypted, or keep the key apart as described under Encrypted faxes.

**Try a restore once**, and again now and then, so you know it works before you need it.

1. Restore the backup somewhere else: another server, or another domain and database on this one. **Don't add the cron job there.** The copy has your real API keys, so its every-minute check would email your clients, and sending from it sends a real fax.
2. Point its `config.php` at the restored database.
3. Run `php bin/check_faxes.php` in it. It opens every stored fax, checks `secret.key` against everything saved with it, and names what's missing. It changes nothing.
4. Delete the copy when you're done.

`php bin/check_faxes.php` can be run on the live portal too.

## Monitoring

**Email.** When a client's fax machine stops printing, every admin gets an email (and another when it prints again), and so do the client's users who can see that number. Admins can turn theirs off under My account. **Settings > Email > Also send problem alerts to** adds one more address, such as your helpdesk's, so each outage opens a ticket.

**Status page.** If the every-minute check stops, no faxes come in and no emails go out, so something outside the portal has to notice. Turn on **Admin > System status > Status page for monitoring** and point your monitoring at the address it shows. It answers with JSON (counts only, no names or fax numbers) and HTTP 200 while faxes are moving, or 503 when they aren't:

```
{
    "status": "warning",
    "problems": ["1 fax machine not printing"],
    "check_age_seconds": 42,
    "check_failing": 0,
    "machines_not_printing": 1,
    ...
}
```

`status` is `critical` when the check stopped over 5 minutes ago, has been failing for 15 minutes, the key for encrypted faxes is missing, or the database is down; `warning` when something needs a look; otherwise `ok`. In Zabbix:

1. Add an **HTTP agent** item with the address as its URL, type Text, every 1m, and `200,503` as the required status codes.
2. Add dependent items with a JSONPath step: `$.status` (character), and any counts you want to graph, such as `$.check_age_seconds` or `$.machines_not_printing` (numeric).
3. Add a trigger for `$.status` being `critical`, one for no data for 5m, and a lower-severity one for `$.machines_not_printing` above 0.

## Setting up a client

1. **Admin > Clients > New client.** The name goes at the top of their cover pages. You can also give them their own cover page notice (HIPAA wording for medical offices, for example).
2. **Admin > Fax numbers > Add a number.** Pick the number from the list loaded from Skyetel. If it isn't routed to Skyetel fax yet, tick **Turn on Skyetel fax**. That sends every call on the number to the fax server, so only use it on a dedicated fax line. Faxes that came in on the number before you added it move to the client.
   Turn on **A fax machine is connected to this number** when the office has a fax ATA on it. PittPC and the office are then emailed when it stops printing, and they see fax machine help. Leave it off for clients who only use the portal. It turns itself on when a fax ATA sends a fax from the number.
3. **Admin > Users > New user.** Choose the client and leave **Email them an invite** ticked, or turn on **Set their password now** and give them the password yourself. By default a user sees all of the client's numbers. Turn on **Only some of the client's numbers** to limit them.

A user's email alerts (new faxes, with or without the PDF attached, delivered/failed results for faxes they send, and problems) can be set in the same window. They can also change these themselves under My account.

To set or replace an existing user's password, use **Set password** in their row's menu. It also cancels any invite or reset link they haven't used, and signs them out on every device.

If a number has Skyetel's own fax-to-email notices set up in the Skyetel portal, turn those off so people don't get two emails per fax.

## Who can do what

| | Sees | Manages |
|---|---|---|
| **Global admin** | Every client's faxes | Clients, fax numbers, users, limits, settings, everything |
| **Client admin** | All of their own office's faxes | Their own office's users, on a **Users** page of their own |
| **User** | Their office's faxes, or only the numbers they're given | Their own account |

Choose the type when you add or edit someone under **Admin > Users**. A client admin adds people, sets passwords, resets two-step sign-in and turns accounts off without calling you. They can make other client admins, but never a global admin, and never see other clients.

## Limits per client

Both are under **Admin > Clients > Edit**, and empty means no limit.

- **Users** is how many accounts a client can have on at once, invited ones included. A client admin can't go over it; turning someone off makes room. You can go over it, and you're told when you do.
- **Faxing a month** is a quota in pages or faxes, for what's sent or for sent and received. It counts by calendar month, in the portal's time zone. Failed faxes don't count, faxes from a fax machine count once, and deleted ones still count.
  - When it's used up, either sending from the portal stops until the 1st, or it only warns. Faxes coming in, and ones sent from a fax machine, can't be stopped, since they never go through the portal first.
  - You and the client's admins get an email at 80% and at 100%. The client's dashboard and Send page show what's left, and so do **Admin > Clients** and **Admin > Usage**.

## Sending to several people, and sending later

On **Send a fax**, **Add another recipient** (or **Add** next to a name under Contacts) sends the same fax to up to 25 people. Each gets a fax of their own with only their name on the cover page. They go out over the next few minutes, and the sender gets one email with all the results.

**Send later** plans a fax for a date and time, up to a year ahead, in the portal's time zone. Until then, its page has **Send now**, **Change time** and **Cancel fax**, and the dashboard says when the next one goes out.

- Both are sent by the every-minute job, so they need the cron job running.
- If the provider can't be reached at that moment, the portal tries again every 5 minutes for about an hour, then marks the fax failed and emails the sender. It only tries again when it's certain the provider never took the fax, so nobody gets it twice.
- Waiting faxes count toward the quota of the month they're planned for. A fax to several people is accepted whole or not at all.

## Junk faxes

**Block sender**, in the ⋯ menu of a received fax, sends that number's faxes to the client's **Junk** folder: they don't count as new and nobody's emailed. It works for the whole office and moves earlier faxes too. Nothing is refused or deleted, so **Not junk** on a fax, or **Unblock** in the list under Junk, brings everything back.

- Global admins also get **Block for every client**, for senders that spam everyone. A client that does want them can still choose **Not junk** for their own office.
- A fax machine on the number prints junk like any other fax, since faxes reach it before the portal hears about them.
- Junk faxes don't count toward quotas unless you turn that on under **Settings > Faxes**. **Admin > Usage** always counts them, because the provider charges for them.
- A sender that hides its number can't be blocked.

## Copies in Nextcloud

A client's received faxes can also land in a folder of their Nextcloud: **Admin > Clients**, then **Nextcloud copy** in the row's menu.

1. In Nextcloud, pick or make a user for it, and create an **app password** under Settings > Security. Share the folder with whoever should see the faxes: everyone who can open it sees every fax to the client, whatever numbers they're limited to in the portal.
2. Enter the address, username, app password and folder. **Test and save** signs in, makes the folder and tries a small file before anything is saved.

Files are named by date, sender and fax number, like `2026-12-23 1542 Valley Lab 4125551234 fax 185.pdf`. They're uploaded by the every-minute job, usually within a minute or two.

- The copies are Nextcloud's from then on. Deleting a fax in the portal, or its keep-for period running out, doesn't remove them, so clean up there too if a client's documents may only be kept so long.
- It's off for clients with **Encrypt stored faxes**, since the copies wouldn't be encrypted.
- When Nextcloud can't be reached or is full, nothing is lost: the portal tries again every 5 minutes. After 15 minutes the dashboard and the monitoring page say so.

## Confirmation pages

Once a sent fax is delivered or has failed, **Confirmation** on its page opens a one-page PDF for the file: who it went to and from, when, how many pages, the result, and a picture of the first page. The email about a delivered fax links to it too. On the Sent list, tick several faxes and choose **Confirmations** to get them in one PDF.

The time under Delivered is when the portal heard about it, usually within a minute. Faxes from before this was added don't have it. When a document has been removed, the page is made without the picture.

## How long documents are kept

**Settings > Faxes > Keep fax documents for** applies to everyone. A client can have its own period under **Admin > Clients > Edit**: empty follows the setting for everyone, and 0 keeps documents forever. Documents past the period are removed for good shortly after midnight; the fax itself stays listed. If you shorten a period, the portal tells you how many documents will go, so there's time to change it back.

## Audit log

**Admin > Audit log** can be narrowed down by client, action, date and search, and **CSV** downloads what's showing, with the fax numbers added. To see who opened one fax, use **Who opened it** in the ⋯ menu on its page.

## Contacts, handling and usage

- **Contacts** belong to the client, and everyone there can add and change them. The Send page picks from them, and lists, the fax page and alert emails show the name instead of just a number. **Import** reads a CSV with a name and fax number per line, or an Outlook export. There's one contact per fax number.
- **I'll handle this** on a received fax puts someone's name on it for the whole office. The first person to press it gets it. **Nobody's handling** in the status filter lists the rest. Global admins see who's handling a fax and its note, but can't change them.
- **Admin > Usage** counts each client's faxes and pages by month, including ones deleted from the portal. A fax from a fax machine counts once, though Skyetel lists it twice. Cost is the total of what Skyetel reports for each fax; number rental isn't in it.

## Passkeys

People can sign in with a fingerprint, face or PIN instead of their password. They add a passkey under **My account > Passkeys** (it takes their password), then use **Sign in with a passkey**, or pick it from the suggestions in the email box. It's kept by their device, phone, security key or password manager. Passwords keep working.

- A passkey counts as two-step sign-in, by itself. Where two-step is required and someone only has a passkey, their password alone doesn't let them in: they're asked for the passkey after it.
- Everyone gets an email when a passkey is added to their account.
- **Admin > Users** shows how many each person has. **Remove passkeys** in their row's menu is for a lost device, or when someone else may have got in. Setting a new password doesn't remove them.
- Passkeys belong to the portal's address (**Settings > General > Portal address**), which has to be `https://`. If its host name changes, everyone adds theirs again.

## Using the portal as someone else

To see what a client's user sees, or do something for them, open **Admin > Users** and choose **Use the portal as ...** in their row's menu. A yellow bar shows who you are until you press **Stop**. The audit log records everything under both names ("Dana, really Johnny"). Opening faxes this way doesn't mark them read, and their password, passkeys and two-step sign-in can't be changed. It isn't available for other global admins, and it ends if your own account is turned off or your password changes.

## On a phone, with notifications

The portal can sit on a phone's home screen and open like an app: **Add to Home Screen** from Safari's Share button, or **Add to Home screen** / **Install app** in Chrome's menu. It carries the portal's name (**Settings > General**) and shows the number of new faxes on its icon where the phone allows that.

Under **My account > Notifications on your phone or computer**, anyone can press **Turn on for this device**. It works in browsers on computers too. On an iPhone or iPad it has to be done from the home screen, since Safari itself can't show them.

- **Client users** hear about new faxes on the numbers they can see (not junk), and about faxes they sent that didn't go through. **Global admins** hear when a client's fax machine stops printing or prints again, and when a quota is running out. It doesn't matter which emails they have on.
- A notification can show on a locked phone. It says who the fax is from and how many pages, never its subject or what's in it.
- They stop on a device when someone signs out there, and on all of a person's other devices when their password changes. Being signed out for not using the portal doesn't stop them; opening one asks to sign in.
- Nothing to set up. It needs an `https://` portal address, and the server has to reach Google, Apple, Mozilla and Microsoft over HTTPS. No account with any of them is needed, and they can't read what's in a notification.

## Two-step sign-in

After their password, people type a 6-digit code from an authenticator app (Google Authenticator, Microsoft Authenticator, a password manager). It's sent by itself after the last digit. Anyone can turn it on under **My account**. To require it:

- **For a client:** Admin > Clients > Edit > **Require two-step sign-in**. Everyone there is walked through setting it up on the next page they open (a passkey or an app), so tell them first.
- **For global admins:** Settings > Security.

**Don't ask on this computer** skips the code for 30 days (Settings > Security changes that; 0 always asks). Changing a password makes every computer ask again.

When someone loses their phone, they use one of the 8 recovery codes they saved. Without those, use **Reset two-step sign-in** in their row under Admin > Users, once you're sure it's really them. If you lock yourself out, `php bin/create_admin.php you@pittpc.com "Your Name"` on the server sets a new password, turns it off and removes the passkeys on your account.

**Faxes in emails.** Under Admin > Clients > Edit you can stop faxes being attached to a client's alert emails, whatever its users choose. They get a link instead. Do this for medical offices.

## Encrypted faxes

**Admin > Clients > Edit > Encrypt stored faxes** keeps that client's fax documents encrypted on the server. Nothing changes for the people using the portal. Faxes already stored are converted in the background, a few minutes for most clients, and **Admin > Clients** shows how far it is. Turning it off decrypts them again.

What it does and doesn't cover:

- It protects the documents if the storage folder, a backup or a disk is copied, as long as the key isn't in the copy.
- It doesn't protect against someone who's in control of the running server, since the portal has to open the faxes itself.
- Only the documents are encrypted. Fax numbers, names, subjects, notes and dates are in the database as before.
- Skyetel keeps its own copy of every fax.
- Backups made before you turned it on still hold the unencrypted files.
- Encrypted faxes are never attached to emails. Users get a link.

**The key** is `storage/secret.key`, the same file that protects saved passwords. Without it nobody can open these faxes, PittPC included.

1. Copy it somewhere safe that isn't this server or its backups, such as your password manager, before turning encryption on.
2. Better, move it out of the storage folder so the two aren't copied together:

   ```
   mv storage/secret.key ~/web/fax.pittpc.com/private/secret.key
   ```

   and set `'secret_key_path' => '/home/USER/web/fax.pittpc.com/private/secret.key'` in `config.php`. Hestia's own backups include both folders, so leave `private` out of them or keep those backups safe.

If the key goes missing or is replaced by another, those clients can't send or open faxes, their new ones wait at Skyetel, and System status, the dashboard and the monitoring page all say so. Put the right file back and it carries on by itself. The portal never makes a new key while encrypted faxes depend on the old one.

## Before relying on it: check against real faxes

The Skyetel API docs leave some things out. The portal handles each of them, but check them with your first real faxes:

- **Number format.** Numbers go to Skyetel as `14125551234` (**Settings > Skyetel > Number format**). If sending fails with a message about the number, try the 10-digit or +1 format.
- **Statuses.** The docs show only `SUCCESS` and `SCHEDULED`. A sent fax counts as delivered when Skyetel says `SUCCESS` and the delivery state is no longer pending. It counts as failed on a failed status, or on an error with no retries left. Send one fax that works and one to a number that won't answer, and check that both end up right. The admin view of a fax shows Skyetel's raw status, delivery state, detail and error.
- **Times.** Skyetel's times are read as UTC (**Settings > Skyetel > Time zone of Skyetel's times**). If received times are off by your UTC offset, change it.
- **Direction.** Skyetel's `direction` field is a bare true/false and the docs don't say which value is which. The portal works out direction from which side is one of your numbers. It also learns the value for "sent" from the first fax it sends (shown on System status) and uses it for faxes between two of your own numbers.
- **Fax machines on Skyetel's fax ATA.** Skyetel lists each fax from the machine twice: the machine handing it over (detail "Submitted by Faxback ATA", which stays queued for good) and the delivery a few seconds later. The portal hides the hand-off once its delivery shows up, so each fax is one row with the real result, marked **Fax machine** under Sent by. A hand-off with no delivery after 15 minutes is marked **Not sent**: the fax page tells the office the machine's confirmation didn't mean delivery and offers **Send again** with the copy the machine handed over, their dashboard shows a warning, and yours lists it under Needs attention.
- **Fax machines and incoming faxes.** Every incoming fax arrives at Skyetel first and is then passed on to the client's fax machine. If the fax machine or its fax box is off, that step fails (Skyetel then marks the whole fax FAILED, error "Not Found") but the fax itself came in: the portal shows it as received (marked New, PDF downloaded, alert sent) with a note that it wasn't printed. While a client's fax machine isn't printing, their dashboard and your Needs attention list say so, and you and the office get an email after the first fax it misses. This only applies to numbers marked as having a fax machine.
- **First run.** The first check imports the newest 100 faxes already on the Skyetel account (**Settings > Skyetel > First import**) and sends no alerts for them.

## Things the Skyetel API doesn't do

- **No web hooks for faxes.** The cron job checks every minute, so a received fax shows up and alerts within about a minute.
- **PDF only.** Everything is turned into one PDF before it's sent.
- **No delete.** Deleting a fax in the portal removes it here only. Skyetel keeps its copy, and the API can't remove it. **Settings > Faxes > Keep fax documents for** removes PDFs from this server after a set time. When it's set, users are told: a line on every fax list and the Send page, a "Kept until" date on each fax (highlighted in the last week), a marker on list rows whose document is due or already removed, and the date in alert emails.
- **US and Canada only** for sending, by choice. The portal checks for a valid 10-digit number.

---

## Technical notes

### Layout

```
config.sample.php     copy to config.php (database and server paths; the rest is in Admin > Settings)
sql/schema.sql        tables for a new install (already includes every update)
sql/updates/          numbered database changes, applied by bin/update_db.php
public/               web root (pages, admin/, assets/; Bootstrap 5.3, Bootstrap Icons 1.13 and qrcode-generator 2.0 are in assets/vendor/)
src/                  bootstrap, db, auth, PDF building, mail, poller, layout
src/providers/        one file per fax provider: SkyetelProvider.php, and Skyetel's API in skyetel_api.php
cron/poll.php         the every-minute job
bin/create_admin.php  first admin / admin password reset
bin/update_db.php     applies pending sql/updates/ files (settings.schema_version tracks the last one)
bin/check_faxes.php   checks that every stored fax still opens (see Backup and restore)
lib/                  PHPMailer 7.5, FPDF 1.9, FPDI 2.6 (puts a fax's first page on its confirmation), report-uri/passkeys-php 2.0.1
storage/              fax PDFs and work folders (not web-reachable)
tests/                what GitHub runs on every push: bash tests/run.sh, see tests/README.md
tests/mock_skyetel.php  stand-in Skyetel API for trying it without real faxes
```

### Signing in (`src/auth.php`, `src/two_step.php`, `src/passkeys.php`)

- Each try is counted before the password or code is checked (`countSignInTry()`), so many tries at once can't get past the limit of 5 failures per account or 20 per address in 15 minutes. Passwords and codes share it.
- Codes are standard TOTP (SHA-1, 6 digits, 30 seconds), accepted one step either side, and each works once. The secret is encrypted with `storage/secret.key`; recovery codes and trusted-computer cookies are stored as SHA-256 hashes. The QR code is drawn in the browser, so the secret goes nowhere else.
- `requireLogin()` sends anyone who has to set it up to `two_step_setup.php`, so every page and file is covered.
- Passkeys: `assets/passkeys.js` talks to `public/passkey.php`. Challenges are kept in the session, work once and last 10 minutes. User verification (fingerprint, face or PIN) is always required, the origin must be exactly the portal's address, and a signature counter that goes backwards is refused. `$_SESSION['second_step']` says whether this session gave more than a password. Only public keys are stored.

### Notifications (`src/push.php`)

- Standard Web Push: the message is encrypted for one browser (RFC 8291) and signed with the portal's own key pair (VAPID, RFC 8292). The pair is made the first time someone turns notifications on and kept in `settings` as `push_keys`, the private half encrypted with `secret.key`. If `secret.key` is lost for good, people turn notifications on again.
- `assets/push.js` (the card on My account) talks to `public/push.php`. `public/sw.js` runs in the browser's background to show them. It doesn't handle page requests or store anything, so no fax or page is kept on a device.
- The address to send to comes from the browser, so only the four push services are allowed (`PUSH_SERVICES`, plus `push_services` in `config.php`). Otherwise someone could make the server post to an address of their choosing.
- A device goes when its push service says it's gone (404 or 410), or after 20 failures in a row. A service that doesn't answer is skipped for the rest of that run, so it can't hold up the every-minute check for more than a few seconds.

### How the poller works (`src/poller.php`, `src/providers/SkyetelProvider.php`)

Each provider that's set up is checked in turn. These are Skyetel's steps 1, 2 and 4; the rest is the same for all.

0. Faxes that were waiting (`src/outbox.php`): planned ones whose time has come, and the ones sent to several people. Each is claimed in the database before it's sent, so it can't go out twice, for up to 40 seconds a run.
1. `GET /vfaxes?sort=-id` page by page until it reaches a fax id it has already seen (up to 10 pages). If Skyetel refuses the sort, or lists oldest first, it reads every page (up to 50) and System status says so. Faxes still in progress that fell off those pages are looked up one at a time with `filter[id]`.
2. Each record is matched to a fax sent from the portal by `callid` (from the send response), or by from/to within two hours when there was no callid. Otherwise it's new. It's inbound when the "to" number is one of ours, outbound when the "from" number is.
3. PDFs of received faxes, and of faxes sent outside the portal that were delivered or failed (so failed ones can be sent again from here), are downloaded from `GET /vfaxes/{id}/download`, 40 per run, retrying after 2, 4, 8 ... minutes up to 10 tries.
4. Fax machine hand-offs (`hideAtaHandoffs()`): a "Submitted by ..." record is hidden once a delivery record with the same numbers and pages, a higher id, and a start time within 30 minutes after it is here, and that delivery is marked `fax_via_machine`. Hidden faxes aren't looked up again. A hand-off still waiting after 15 minutes (`MACHINE_HANDOFF_TIMEOUT_MINUTES`) is marked failed, shown as Not sent (`markUnsentHandoffs()`), and its PDF is fetched for Send again; later reads of Skyetel's SCHEDULED record don't undo that.
5. Alerts: a received fax waits up to 15 minutes for its PDF so the email can include it. Notifications go out along with the emails. Sent faxes email the sender when they're delivered or fail. Problems nobody would hear about are in `src/alerts.php`: a fax machine that stops printing (once, then daily while more faxes miss it; `number_machine_alerted_at` holds the last email), incoming faxes that failed (15 minutes later, one email per sender per day, none if the sender got through since), and failed faxes sent outside the portal. While a database update is waiting, faxes still come in and emails wait for it.
6. Once a day it clears old sign-in attempts, expired links and work folders, and removes PDFs past the retention setting.

A Skyetel outage in step 1 doesn't stop steps 3 to 6. Errors show on System status. Runs are locked with `flock`, so a slow run never overlaps the next one.

### Adding another fax provider

The portal is built for more than one, though Skyetel is the only one it comes with. To add one, write a class that extends `FaxProvider` and put it in `src/providers/`, named after itself: `AcmeProvider.php` with `class AcmeProvider extends FaxProvider`. Its key is then `acme`. Nothing else has to change: it gets a tab under Admin > Settings with a test button, and once that's filled in it's checked every minute.

`src/providers.php` explains each method. These are required:

| Method | What it does |
|---|---|
| `name()` | What admins see it called |
| `configured()` | Whether its settings are filled in |
| `settings()` | The fields on its Settings tab, such as `acme.token` with type `secret` |
| `test()` | Checks the settings and returns a sentence |
| `send($from, $to, $pdf)` | Sends a PDF and returns its id for the fax |
| `poll()` | Gets new and changed faxes and hands each one to `saveFaxRecord('acme', [...])` |
| `download($id, $dest)` | Saves a fax's PDF |

`numbers()`, `turnOnFax()`, `find()`, `read()`, `tidy()`, `facts()` and `notice()` are optional. Without `numbers()`, people type the number when adding it.

What happens once a second one is set up:

- **Admin > Fax numbers** asks which provider a number is with, and shows it in the list. Faxes from a number go out through its provider. When a number moves to another one, change it there; past faxes stay with the provider that carried them.
- Lists, contacts, quotas, usage, encryption and emails work the same for every provider. Fax machine help (faxes that didn't print, hand-offs) is based on what Skyetel's fax ATAs report, so it stays Skyetel's.
- Clients still never see a name: `carrierless()` takes out every provider's.
- Leave a provider's file in place after you stop using it, since its past faxes refer to it. Clearing its key turns it off.

### Security

- PDO prepared statements everywhere. Sort columns come from whitelists.
- CSRF token on every form. Session id replaced at sign-in. Strict session mode. HttpOnly, SameSite=Lax cookies, Secure over HTTPS. Idle sign-out (**Settings > Security**).
- Sign-in limited to 5 failures per email and 20 per IP in 15 minutes. The IP is the visitor's real address: X-Forwarded-For / X-Real-IP are only read when the request comes from this server itself (its own nginx) or a proxy listed under **Settings > Security**, walking X-Forwarded-For from the right so a visitor can't fake it. Password reset requests count against the same limit and always give the same answer.
- Invite and reset links are stored hashed, used once, and expire (72 hours / 1 hour).
- A password change (by the user, a reset link, or an admin) signs that user out everywhere else: each session holds a fingerprint of the password hash it signed in with (`passwordSignature()`), checked on every request.
- Every fax read goes through one scope check (`faxScope()` / `findFaxForUser()`), so a user only ever sees their client's faxes, and only their numbers when limited.
- PDFs live outside the web root and are streamed by `file.php` after the same check. Uploads are checked by content type, not by name.
- The audit log records sign-ins, fax views, downloads, sends, deletes and every admin change.
- CSS and JS links carry the file's last-changed time (`asset()`), because Hestia's nginx tells browsers to cache them for years. After an update, browsers fetch the new files instead of running the old ones.
- Every page and fax PDF is sent with `X-Robots-Tag: noindex, nofollow, noarchive` (plus the matching meta tag), so search engines don't list the site. There's deliberately no `robots.txt` block: it would stop search engines from fetching the sign-in page and seeing the noindex.
- Admin > Settings stores each saved value as a `cfg.*` row in the `settings` table, applied over `config.php` at startup (`applySavedSettings()`), so the web pages and the cron job use the same values. Only values that differ from `config.php` are saved. The Skyetel secret and SMTP password are encrypted with libsodium (`secretbox`) using `storage/secret.key` and are never sent back to the browser.
- Encrypted fax documents (`src/fax_crypt.php`) use libsodium's secretstream under a key made from `secret.key`, in 64 KB pieces tied to the fax's id, so a changed, cut short or swapped file is refused. `fax_encrypted` marks them and their names end in `.pdf.enc`. Code that needs the PDF calls `openFaxPdf()` (a readable copy, removed when the request ends) or `faxPieces()` (streamed), never the stored path. The poller's encryption step converts files after a setting changes: the new copy is written, read back and compared before the old one goes.
- `src/fax_help.php` turns a fax's status and Skyetel's error text into plain help (`faxHelp()`: what happened, numbered steps, a short version for hover text). Skyetel doesn't document its error texts, so the cause (busy, no answer, number not in service, refused, pages didn't get through, call dropped, network) comes from keywords; anything else quotes Skyetel's reason. Admins also see Skyetel's own words on the fax page. Send again records the new fax on the failed one (`fax_resent_fax_id`), which then shows as Sent again and drops out of the dashboard warnings.
- An incoming fax came in when Skyetel's `fax_status` is a success, or when it has pages and its error isn't about the call itself (`FAX_RECEPTION_ERRORS`: dropped, timed out, could not complete...): Skyetel marks the whole fax FAILED, error "Not Found", when it can't pass it on to an unregistered fax box (`statusFromSkyetel()`). On numbers with a fax machine (`fax_numbers.number_has_machine`), such faxes get the not-printed note (`faxNotPrinted()`, `faxMachinesNotPrinting()`). Each check also recovers ones stored as Not received within the keep-for period (`recoverIncomingFaxes()`), leaving their alerts as already handled.
- Clients never see a carrier's name. Anything they can read (pages, hover text, help, emails, error messages, the shared `app.js`) says "the fax service", and text that comes from Skyetel goes through `carrierless()`. Skyetel is named only on admin pages, and admin-only scripts live in those pages rather than in `app.js`.
- Received-fax emails carry a link, not the PDF, unless the user turns attachments on and **Settings > Faxes** allows it.

### Trying it without Skyetel

```
php -S 127.0.0.1:8090 tests/mock_skyetel.php          # fake Skyetel
php -S 127.0.0.1:8080 -t public                       # the portal
```
Set **Settings > Skyetel > API address** to `http://127.0.0.1:8090/v1` (any SID/secret). Make a fax arrive with
`curl -F to=4125550101 -F from=4125557777 -F file=@some.pdf http://127.0.0.1:8090/_test/inbound`,
and move a sent fax along with `curl -F id=1001 -F result=delivered http://127.0.0.1:8090/_test/advance` (or `failed`, `retry`). Then run `php cron/poll.php -v`.
