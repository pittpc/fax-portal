# Technical notes

For people who change the code. It's a small standalone PHP and MariaDB app: no framework, no Composer, no build step.

## Layout

```
config.sample.php     copy to config.php (database and server paths; the rest is in Admin > Settings)
sql/schema.sql        tables for a new install (already includes every update)
sql/updates/          numbered database changes, applied by bin/update_db.php
public/               web root: pages, admin/, assets/ (Bootstrap and the icons are in assets/vendor/)
src/                  bootstrap, db, auth, PDF building, mail, poller, layout. version.php holds the release
src/providers/        one file per fax provider: SkyetelProvider.php, and Skyetel's API in skyetel_api.php
cron/poll.php         the every-minute job
bin/create_admin.php  first admin / admin password reset
bin/update_db.php     applies pending sql/updates/ files (settings.schema_version tracks the last one)
bin/check_faxes.php   checks that every stored fax still opens (docs/guide.md, Backup and restore)
lib/                  libraries, listed in lib/README.md
storage/              fax PDFs and work folders (not web-reachable)
tests/                what GitHub runs on every push: bash tests/run.sh, see tests/README.md
tests/mock_skyetel.php  stand-in Skyetel API for trying it without real faxes
```

## Signing in (`src/auth.php`, `src/two_step.php`, `src/passkeys.php`)

- Each try is counted before the password or code is checked (`countSignInTry()`), so many tries at once can't get past the limit of 5 failures per account or 20 per address in 15 minutes. Passwords and codes share it.
- Codes are standard TOTP (SHA-1, 6 digits, 30 seconds), accepted one step either side, and each works once. The secret is encrypted with `storage/secret.key`; recovery codes and trusted-computer cookies are stored as SHA-256 hashes. The QR code is drawn in the browser, so the secret goes nowhere else.
- `requireLogin()` sends anyone who has to set it up to `two_step_setup.php`, so every page and file is covered.
- Idle sign-out: `startSession()` ends a session after `idleSeconds()`, the setting for everyone or the client's own when that's shorter. The page asks `public/idle.php` how long is left, which doesn't count as activity, warns in the last minute and then goes to the sign-in page. Typing and clicking on a page is posted there with how long ago it was.
- Passkeys: `assets/passkeys.js` talks to `public/passkey.php`. Challenges are kept in the session, work once and last 10 minutes. User verification (fingerprint, face or PIN) is always required, the origin must be exactly the portal's address, and a signature counter that goes backwards is refused. `$_SESSION['second_step']` says whether this session gave more than a password. Only public keys are stored.

## Secure links (`src/links.php`, `public/shared.php`)

- The link's code is 160 random bits, stored as a SHA-256 hash. It's after the `#` of the address, which browsers don't send, so it's in no server log or referrer. `assets/shared.js` posts it, and `shared.php` answers with the part of the page that changes. Without JavaScript the code can be pasted, and the same forms load whole pages.
- A plain GET never shows anything or counts as a view. Pressing **Open the document** does: one `UPDATE` takes the view only if the link still works (`linkActiveSql()`), so many at once can't get more than allowed. The browser gets a random key in a cookie for `/shared.php` only (HttpOnly, SameSite=Strict), stored hashed in `fax_link_views`, good for 30 minutes.
- Passwords are hashed for checking. A copy encrypted with `secret.key` is kept so the office can read it out, and goes when the link is over. Tries are counted before the password is checked.
- `linkState()` says why a link stopped, and `linkActiveSql()` is the same test in SQL. Change them together.
- `shared.php` doesn't use the portal's session, and its CSP allows scripts from the portal only.
- What happens through a link is logged with nobody as the user and "Link for ..." as the name.

## Notifications (`src/push.php`)

- Standard Web Push: the message is encrypted for one browser (RFC 8291) and signed with the portal's own key pair (VAPID, RFC 8292). The pair is made the first time someone turns notifications on and kept in `settings` as `push_keys`, the private half encrypted with `secret.key`. If `secret.key` is lost for good, people turn notifications on again.
- `assets/push.js` (the card on My account) talks to `public/push.php`. `public/sw.js` runs in the browser's background to show them. It doesn't handle page requests or store anything, so no fax or page is kept on a device.
- The address to send to comes from the browser, so only the four push services are allowed (`PUSH_SERVICES`, plus `push_services` in `config.php`). Otherwise someone could make the server post to an address of their choosing.
- A device goes when its push service says it's gone (404 or 410), or after 20 failures in a row. A service that doesn't answer is skipped for the rest of that run, so it can't hold up the every-minute check for more than a few seconds.

## Pages (`src/layout/header.php`, `public/assets/`)

- The pages use Bootstrap 6.0.0-alpha.2. It's a preview release, so the next one may rename things: read its migration guide before updating, and don't take a newer version just because there is one.
- To update it: put `bootstrap.min.css`, `bootstrap.bundle.min.js` and `LICENSE` in `public/assets/vendor/bootstrap-<version>/`, without the `sourceMappingURL` lines, and remove the old folder. Then change the version in `header.php`, `src/db.php`, `app.js` and `lib/README.md`. The version is in the folder's name because `app.js` loads it as a module, without the `?v=` that `asset()` adds.
- Bootstrap's script is a module and only `app.js` loads it. There's no `window.bootstrap`: anything that opens windows or menus from a script goes in `app.js`.
- Windows are `<dialog class="dialog">`. The browser puts an open one above everything else and locks the rest of the page, so something that has to show over it goes inside it, like the sign-out warning.
- `app.css` is in Bootstrap's `custom` layer, so it wins over Bootstrap's components and loses to helper classes such as `mb-3`. Colors are outside the layer, where Bootstrap has them.
- Bootstrap officially supports Chrome and Edge 138, Firefox 147 and Safari 26 or newer. It colors nearly everything with `light-dark()` and `color-mix()`, which browsers from before 2024 can't read. `older-browsers.css` gives those the same colors as plain values. When Bootstrap's colors change, change them there as well.
- The `bootstrap` test finds classes that Bootstrap doesn't have, a version that isn't the same everywhere, and colors without a plain value.

## Logo and color (`src/brand.php`)

- `app.css` has the standard color as CSS variables. `brandStyle()` replaces them in the page head when another one is saved, along with the shades made from it: hover, text on it, and a darker one for text on white. Text always has a contrast of at least 4 to 1 with the color.
- Uploaded pictures are redrawn with GD, so only pixels are kept. `makeBrandIcons()` makes the five icons when the settings are saved. `public/brand.php` serves them to anyone, since the sign-in page needs them, and falls back to the standard ones.

## How the poller works (`src/poller.php`, `src/providers/SkyetelProvider.php`)

Each provider that's set up is checked in turn. These are Skyetel's steps 1, 2 and 4; the rest is the same for all.

0. Faxes that were waiting (`src/outbox.php`): planned ones whose time has come, and the ones sent to several people. Each is claimed in the database before it's sent, so it can't go out twice, for up to 40 seconds a run.
1. `GET /vfaxes?sort=-id` page by page until it reaches a fax id it has already seen (up to 10 pages). If Skyetel refuses the sort, or lists oldest first, it reads every page (up to 50) and System status says so. Faxes still in progress that fell off those pages are looked up one at a time with `filter[id]`.
2. Each record is matched to a fax sent from the portal by `callid` (from the send response), or by from/to within two hours when there was no callid. Otherwise it's new. It's inbound when the "to" number is one of ours, outbound when the "from" number is.
3. PDFs of received faxes, and of faxes sent outside the portal that were delivered or failed (so failed ones can be sent again from here), are downloaded from `GET /vfaxes/{id}/download`, 40 per run, retrying after 2, 4, 8 ... minutes up to 10 tries.
4. Fax machine hand-offs (`hideAtaHandoffs()`): a "Submitted by ..." record is hidden once a delivery record with the same numbers and pages, a higher id, and a start time within 30 minutes after it is here, and that delivery is marked `fax_via_machine`. Hidden faxes aren't looked up again. A hand-off still waiting after 15 minutes (`MACHINE_HANDOFF_TIMEOUT_MINUTES`) is marked failed, shown as Not sent (`markUnsentHandoffs()`), and its PDF is fetched for Send again; later reads of Skyetel's SCHEDULED record don't undo that.
5. Alerts: a received fax waits up to 15 minutes for its PDF so the email can include it. Notifications go out along with the emails. Sent faxes email the sender when they're delivered or fail. Problems nobody would hear about are in `src/alerts.php`: a fax machine that stops printing (once, then daily while more faxes miss it; `number_machine_alerted_at` holds the last email), incoming faxes that failed (15 minutes later, one email per sender per day, none if the sender got through since), and failed faxes sent outside the portal. While a database update is waiting, faxes still come in and emails wait for it.
6. Once a day it clears old sign-in attempts, expired links and work folders, and removes PDFs past the retention setting.

A Skyetel outage in step 1 doesn't stop steps 3 to 6. Errors show on System status. Runs are locked with `flock`, so a slow run never overlaps the next one.

## Adding another fax provider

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

## Security

- PDO prepared statements everywhere. Sort columns come from whitelists.
- CSRF token on every form. Session id replaced at sign-in. Strict session mode. HttpOnly, SameSite=Lax cookies, Secure over HTTPS. Idle sign-out (**Settings > Security**).
- Sign-in limited to 5 failures per email and 20 per IP in 15 minutes. The IP is the visitor's real address: X-Forwarded-For / X-Real-IP are only read when the request comes from this server itself (its own nginx) or a proxy listed under **Settings > Security**, walking X-Forwarded-For from the right so a visitor can't fake it. Password reset requests count against the same limit and always give the same answer.
- Invite and reset links are stored hashed, used once, and expire (72 hours / 1 hour).
- A password change (by the user, a reset link, or an admin) signs that user out everywhere else: each session holds a fingerprint of the password hash it signed in with (`passwordSignature()`), checked on every request.
- Every fax read goes through one scope check (`faxScope()` / `findFaxForUser()`), so a user only ever sees their client's faxes, and only their numbers when limited.
- PDFs live outside the web root and are streamed by `file.php` after the same check. Uploads are checked by content type, not by name.
- The audit log records sign-ins (failed ones too, without what was typed), fax views, downloads, sends, deletes and every admin change. `activityScope()` in `src/activity.php` decides which rows someone may see. `ACTIVITY_MSP_ONLY` lists the actions clients aren't shown: add new setup actions there.
- CSS and JS links carry the file's last-changed time (`asset()`), because Hestia's nginx tells browsers to cache them for years. After an update, browsers fetch the new files instead of running the old ones.
- Every page and fax PDF is sent with `X-Robots-Tag: noindex, nofollow, noarchive` (plus the matching meta tag), so search engines don't list the site. There's deliberately no `robots.txt` block: it would stop search engines from fetching the sign-in page and seeing the noindex.
- Admin > Settings stores each saved value as a `cfg.*` row in the `settings` table, applied over `config.php` at startup (`applySavedSettings()`), so the web pages and the cron job use the same values. Only values that differ from `config.php` are saved. The Skyetel secret and SMTP password are encrypted with libsodium (`secretbox`) using `storage/secret.key` and are never sent back to the browser.
- Encrypted fax documents (`src/fax_crypt.php`) use libsodium's secretstream under a key made from `secret.key`, in 64 KB pieces tied to the fax's id, so a changed, cut short or swapped file is refused. `fax_encrypted` marks them and their names end in `.pdf.enc`. Code that needs the PDF calls `openFaxPdf()` (a readable copy, removed when the request ends) or `faxPieces()` (streamed), never the stored path. The poller's encryption step converts files after a setting changes: the new copy is written, read back and compared before the old one goes.
- `src/fax_help.php` turns a fax's status and Skyetel's error text into plain help (`faxHelp()`: what happened, numbered steps, a short version for hover text). Skyetel doesn't document its error texts, so the cause (busy, no answer, number not in service, refused, pages didn't get through, call dropped, network) comes from keywords; anything else quotes Skyetel's reason. Admins also see Skyetel's own words on the fax page. Send again records the new fax on the failed one (`fax_resent_fax_id`), which then shows as Sent again and drops out of the dashboard warnings.
- An incoming fax came in when Skyetel's `fax_status` is a success, or when it has pages and its error isn't about the call itself (`FAX_RECEPTION_ERRORS`: dropped, timed out, could not complete...): Skyetel marks the whole fax FAILED, error "Not Found", when it can't pass it on to an unregistered fax box (`statusFromSkyetel()`). On numbers with a fax machine (`fax_numbers.number_has_machine`), such faxes get the not-printed note (`faxNotPrinted()`, `faxMachinesNotPrinting()`). Each check also recovers ones stored as Not received within the keep-for period (`recoverIncomingFaxes()`), leaving their alerts as already handled.
- Clients never see a carrier's name. Anything they can read (pages, hover text, help, emails, error messages, the shared `app.js`) says "the fax service", and text that comes from Skyetel goes through `carrierless()`. Skyetel is named only on admin pages, and admin-only scripts live in those pages rather than in `app.js`.
- `privateAlerts()` says whether a client keeps names, numbers and subjects out of emails and notifications. Everything that's sent about a fax asks it, so anything new has to as well.
- Over https, `Strict-Transport-Security` tells browsers to only come back that way, for a year.
- Received-fax emails carry a link, not the PDF, unless the user turns attachments on and **Settings > Faxes** allows it.

## Trying it without Skyetel

```
php -S 127.0.0.1:8090 tests/mock_skyetel.php          # fake Skyetel
php -S 127.0.0.1:8080 -t public                       # the portal
```
Set **Settings > Skyetel > API address** to `http://127.0.0.1:8090/v1` (any SID/secret). Make a fax arrive with
`curl -F to=4125550101 -F from=4125557777 -F file=@some.pdf http://127.0.0.1:8090/_test/inbound`,
and move a sent fax along with `curl -F id=1001 -F result=delivered http://127.0.0.1:8090/_test/advance` (or `failed`, `retry`). Then run `php cron/poll.php -v`.
