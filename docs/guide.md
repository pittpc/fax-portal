# Running the portal

For the MSP's own staff. What clients need to know is in the portal itself, under **Help with faxes** in the user menu.

**Every day**: [Your logo and color](#your-logo-and-color) · [Setting up a client](#setting-up-a-client) · [Who can do what](#who-can-do-what) · [Limits per client](#limits-per-client) · [Sending to several people, and sending later](#sending-to-several-people-and-sending-later) · [Secure links](#secure-links) · [Junk faxes](#junk-faxes) · [Confirmation pages](#confirmation-pages) · [How long documents are kept](#how-long-documents-are-kept) · [Contacts, handling and usage](#contacts-handling-and-usage) · [Copies in Nextcloud](#copies-in-nextcloud) · [On a phone, with notifications](#on-a-phone-with-notifications) · [Using the portal as someone else](#using-the-portal-as-someone-else) · [Audit log](#audit-log)

**Keeping it safe**: [Medical offices](#medical-offices) · [Two-step sign-in](#two-step-sign-in) · [Passkeys](#passkeys) · [Encrypted faxes](#encrypted-faxes)

**Keeping it running**: [Monitoring](#monitoring) · [Backup and restore](#backup-and-restore)

**The carrier**: [What clients see of the carrier](#what-clients-see-of-the-carrier) · [Before relying on it: check against real faxes](#before-relying-on-it-check-against-real-faxes) · [Things the Skyetel API doesn't do](#things-the-skyetel-api-doesnt-do)

## Your logo and color

**Admin > Settings > Logo and color** makes the portal look like yours. Its name is under **General**.

- **Color** is for the top bar, buttons, emails and the icon. When it's light, the text on it turns dark by itself.
- **Logo** takes the place of the name in the top bar and on the sign-in page. A white logo works on a colored bar. For one made for white paper, set **Top bar** to White.
- **Square icon** is for browser tabs and phones' home screens. Without one, it's a printer on your color. Phones that already have the portal on their home screen may keep the old icon until it's added again.

The pictures are kept in `storage/branding/`. If they're ever lost, the portal shows its name and standard icon until you add them again.

## Setting up a client

1. **Admin > Clients > New client.** The name goes at the top of their cover pages. You can also give them their own cover page notice (HIPAA wording for medical offices, for example).
2. **Admin > Fax numbers > Add a number.** Pick the number from the list loaded from Skyetel. If it isn't routed to Skyetel fax yet, tick **Turn on Skyetel fax**. That sends every call on the number to the fax server, so only use it on a dedicated fax line. Faxes that came in on the number before you added it move to the client.
   Turn on **A fax machine is connected to this number** when the office has a fax ATA on it. You and the office are then emailed when it stops printing, and they see fax machine help. Leave it off for clients who only use the portal. It turns itself on when a fax ATA sends a fax from the number.
3. **Admin > Users > Invite user** (it's also in the menu under your name). Choose the client, and how they get in: an invite by email, an invite link to pass on yourself, or a password you set. An invite works once, for 3 days. By default a user sees all of the client's numbers. Turn on **Only some of the client's numbers** to limit them.

A user's email alerts (new faxes, with or without the PDF attached, delivered/failed results for faxes they send, and problems) can be set in the same window. They can also change these themselves under My account.

For someone who hasn't used their invite yet, **Get an invite link** in their row's menu makes a new one. It replaces any earlier invite.

To set or replace an existing user's password, use **Set password** in their row's menu. It also cancels any invite or reset link they haven't used, and signs them out on every device.

If a number has Skyetel's own fax-to-email notices set up in the Skyetel portal, turn those off so people don't get two emails per fax.

## Who can do what

| | Sees | Manages |
|---|---|---|
| **Global admin** | Every client's faxes | Clients, fax numbers, users, limits, settings, everything |
| **Client admin** | All of their own office's faxes | Their own office's users, on a **Users** page of their own |
| **User** | Their office's faxes, or only the numbers they're given | Their own account |

Choose the type when you add or edit someone under **Admin > Users**. A client admin invites people, sets passwords, resets two-step sign-in, turns accounts off and sees everyone's activity, without calling you. They can make other client admins, but never a global admin, and never see other clients.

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

## Secure links

**Secure link** on a fax's page shares it with someone who doesn't use the portal: another office, an insurer, a patient. They open the document in their browser without an account. Client users can do this for any fax they can see.

| | |
|---|---|
| **Works for** | An hour up to 30 days, or until a date and time they pick. 7 days to start with |
| **Can be opened** | 1 to 100 times. Each time gives 30 minutes to read, print or download it, in that browser |
| **They call you for a password** | The document stays locked until then. The office checks who's calling and reads the password out. It's never in the email |
| **No password** | They're asked to call afterwards to confirm they received it |
| **Email it to** | The portal sends the link. Left empty, whoever makes it gets the link to send themselves |

The email and the page only say which office it's from, how long it works and the number to call. They never mention what the fax is, who sent it or who it's meant for, since an address can be wrong.

**When they call**, open the fax and press **They called** next to the link. The portal lists what to ask first, then shows the password. Who took the call and when goes in the log.

**When it reaches the wrong person**, they can call, or press **This isn't for me**. That turns the link off, and whoever made it gets an email that also says whether the document had been opened. After 5 wrong passwords a link locks, with an email too.

- **Secure links** in the menu under a user's name (under **Admin** for you) lists them all: who made each one, how often it was opened and whether they've called. **Turn off** stops one right away, even while it's open.
- Links stop by themselves when the fax is deleted, its document is removed or the client is archived.
- The link is shown once, when it's made. If it gets lost, make a new one and turn the old one off.
- **Admin > Clients > Edit > Secure links to faxes** allows them, only allows them with a password, or doesn't. For clients with encrypted faxes they always need a password. The office's phone number is there too, and fills itself in with the first one someone uses.
- Mail filters that open links to check them don't use up views. If one rewrites the address so the button stops working, the email also has a code to paste at the portal's `/shared.php`.

## Junk faxes

**Block sender**, in the ⋯ menu of a received fax, sends that number's faxes to the client's **Junk** folder: they don't count as new and nobody's emailed. It works for the whole office and moves earlier faxes too. Nothing is refused or deleted, so **Not junk** on a fax, or **Unblock** in the list under Junk, brings everything back.

- Global admins also get **Block for every client**, for senders that spam everyone. A client that does want them can still choose **Not junk** for their own office.
- A fax machine on the number prints junk like any other fax, since faxes reach it before the portal hears about them.
- Junk faxes don't count toward quotas unless you turn that on under **Settings > Faxes**. **Admin > Usage** always counts them, because the provider charges for them.
- A sender that hides its number can't be blocked.

## Confirmation pages

Once a sent fax is delivered or has failed, **Confirmation** on its page opens a one-page PDF for the file: who it went to and from, when, how many pages, the result, and a picture of the first page. The email about a delivered fax links to it too. On the Sent list, tick several faxes and choose **Confirmations** to get them in one PDF.

The time under Delivered is when the portal heard about it, usually within a minute. Faxes from before this was added don't have it. When a document has been removed, the page is made without the picture.

## How long documents are kept

**Settings > Faxes > Keep fax documents for** applies to everyone. A client can have its own period under **Admin > Clients > Edit**: empty follows the setting for everyone, and 0 keeps documents forever. Documents past the period are removed for good shortly after midnight; the fax itself stays listed. If you shorten a period, the portal tells you how many documents will go, so there's time to change it back.

## Contacts, handling and usage

- **Contacts** belong to the client, and everyone there can add and change them. The Send page picks from them, and lists, the fax page and alert emails show the name instead of just a number. **Import** reads a CSV with a name and fax number per line, or an Outlook export. There's one contact per fax number.
- **I'll handle this** on a received fax puts someone's name on it for the whole office. The first person to press it gets it. **Nobody's handling** in the status filter lists the rest. Global admins see who's handling a fax and its note, but can't change them.
- **Admin > Usage** counts each client's faxes and pages by month, including ones deleted from the portal. A fax from a fax machine counts once, though Skyetel lists it twice. Cost is the total of what Skyetel reports for each fax; number rental isn't in it.

## Copies in Nextcloud

A client's received faxes can also land in a folder of their Nextcloud: **Admin > Clients**, then **Nextcloud copy** in the row's menu.

1. In Nextcloud, pick or make a user for it, and create an **app password** under Settings > Security. Share the folder with whoever should see the faxes: everyone who can open it sees every fax to the client, whatever numbers they're limited to in the portal.
2. Enter the address, username, app password and folder. **Test and save** signs in, makes the folder and tries a small file before anything is saved.

Files are named by date, sender and fax number, like `2026-12-23 1542 Valley Lab 4125551234 fax 185.pdf`. They're uploaded by the every-minute job, usually within a minute or two.

- The copies are Nextcloud's from then on. Deleting a fax in the portal, or its keep-for period running out, doesn't remove them, so clean up there too if a client's documents may only be kept so long.
- It's off for clients with **Encrypt stored faxes**, since the copies wouldn't be encrypted.
- When Nextcloud can't be reached or is full, nothing is lost: the portal tries again every 5 minutes. After 15 minutes the dashboard and the monitoring page say so.

## On a phone, with notifications

The portal can sit on a phone's home screen and open like an app: **Add to Home Screen** from Safari's Share button, or **Add to Home screen** / **Install app** in Chrome's menu. It carries the portal's name (**Settings > General**) and shows the number of new faxes on its icon where the phone allows that.

Under **My account > Notifications on your phone or computer**, anyone can press **Turn on for this device**. It works in browsers on computers too. On an iPhone or iPad it has to be done from the home screen, since Safari itself can't show them.

- **Client users** hear about new faxes on the numbers they can see (not junk), and about faxes they sent that didn't go through. **Global admins** hear when a client's fax machine stops printing or prints again, and when a quota is running out. It doesn't matter which emails they have on.
- A notification can show on a locked phone. It says who the fax is from and how many pages, never its subject or what's in it.
- They stop on a device when someone signs out there, and on all of a person's other devices when their password changes. Being signed out for not using the portal doesn't stop them; opening one asks to sign in.
- Nothing to set up. It needs an `https://` portal address, and the server has to reach Google, Apple, Mozilla and Microsoft over HTTPS. No account with any of them is needed, and they can't read what's in a notification.

## Using the portal as someone else

To see what a client's user sees, or do something for them, open **Admin > Users** and choose **Use the portal as ...** in their row's menu. A yellow bar shows who you are until you press **Stop**. The audit log records everything under both names ("Dana, really Johnny"). Opening faxes this way doesn't mark them read, and their password, passkeys and two-step sign-in can't be changed. It isn't available for other global admins, and it ends if your own account is turned off or your password changes.

## Audit log

Everything people do with faxes is logged: opening, downloading, printing, sending, sharing, deleting. So is every time a secure link is opened, with the IP address. So are sign-ins that worked, sign-ins that didn't, and every change to users and settings. Nothing removes entries from the log, and a name stays on them after the account is deleted.

| | Where | What they see |
|---|---|---|
| **User** | **My activity**, in the menu under their name | What they did, and sign-ins to their account |
| **Client admin** | **Activity**, in the same menu | Everyone in their office, and what you did with the office's faxes |
| **Global admin** | **Admin > Audit log** | Everything |

- It can be narrowed down by person, action, date and search, and **CSV** downloads what's showing, with the fax numbers added. Downloads are logged too.
- **Who opened it**, in the ⋯ menu on a fax's page, shows one fax's history. **Activity** in a user's row shows one person's.
- What you do while using the portal as someone shows up under both names, for them as well.
- Clients don't see your setup work (numbers, limits, the debug view), and a carrier's name is taken out.

## Medical offices

**Admin > Clients > Edit > Set up for a medical office** turns on everything below that's meant for private information. Nothing is saved until you press **Save**, and each part can be set by itself for any client:

- **Require two-step sign-in**, **Encrypt stored faxes** and **Secure links to faxes: always with a password** are explained in their own sections.
- **Keep names and numbers out of emails and notifications.** They say a fax came in, was delivered or didn't go through, with a link to it. Who it's from or to, its subject and the reason it failed are in the portal. Faxes are never attached then.
- **Sign people out after ... idle minutes.** The time for everyone is under **Settings > Security**, and a client's own can only be shorter. A minute before, the page asks **Still there?** Then it goes to the sign-in page, so no fax stays on a screen that was left on. Signing in goes back to where they were.

What HIPAA asks besides this, agreements first, is in [Medical offices and HIPAA](hipaa.md).

## Two-step sign-in

After their password, people type a 6-digit code from an authenticator app (Google Authenticator, Microsoft Authenticator, a password manager). It's sent by itself after the last digit. Anyone can turn it on under **My account**. To require it:

- **For a client:** Admin > Clients > Edit > **Require two-step sign-in**. Everyone there is walked through setting it up on the next page they open (a passkey or an app), so tell them first.
- **For global admins:** Settings > Security.

**Don't ask on this computer** skips the code for 30 days (Settings > Security changes that; 0 always asks). Changing a password makes every computer ask again.

When someone loses their phone, they use one of the 8 recovery codes they saved. Without those, use **Reset two-step sign-in** in their row under Admin > Users, once you're sure it's really them. If you lock yourself out, `php bin/create_admin.php you@example.com "Your Name"` on the server sets a new password, turns it off and removes the passkeys on your account.

**Faxes in emails.** Under Admin > Clients > Edit you can stop faxes being attached to a client's alert emails, whatever its users choose. They get a link instead.

## Passkeys

People can sign in with a fingerprint, face or PIN instead of their password. They add a passkey under **My account > Passkeys** (it takes their password), then use **Sign in with a passkey**, or pick it from the suggestions in the email box. It's kept by their device, phone, security key or password manager. Passwords keep working.

- A passkey counts as two-step sign-in, by itself. Where two-step is required and someone only has a passkey, their password alone doesn't let them in: they're asked for the passkey after it.
- Everyone gets an email when a passkey is added to their account.
- **Admin > Users** shows how many each person has. **Remove passkeys** in their row's menu is for a lost device, or when someone else may have got in. Setting a new password doesn't remove them.
- Passkeys belong to the portal's address (**Settings > General > Portal address**), which has to be `https://`. If its host name changes, everyone adds theirs again.

## Encrypted faxes

**Admin > Clients > Edit > Encrypt stored faxes** keeps that client's fax documents encrypted on the server. Nothing changes for the people using the portal. Faxes already stored are converted in the background, a few minutes for most clients, and **Admin > Clients** shows how far it is. Turning it off decrypts them again.

What it does and doesn't cover:

- It protects the documents if the storage folder, a backup or a disk is copied, as long as the key isn't in the copy.
- It doesn't protect against someone who's in control of the running server, since the portal has to open the faxes itself.
- Only the documents are encrypted. Fax numbers, names, subjects, notes and dates are in the database as before.
- Skyetel keeps its own copy of every fax.
- Backups made before you turned it on still hold the unencrypted files.
- Encrypted faxes are never attached to emails. Users get a link.

**The key** is `storage/secret.key`, the same file that protects saved passwords. Without it nobody can open these faxes, you included.

1. Copy it somewhere safe that isn't this server or its backups, such as your password manager, before turning encryption on.
2. Better, move it out of the storage folder so the two aren't copied together:

   ```
   mv storage/secret.key ~/web/fax.example.com/private/secret.key
   ```

   and set `'secret_key_path' => '/home/USER/web/fax.example.com/private/secret.key'` in `config.php`. Hestia's own backups include both folders, so leave `private` out of them or keep those backups safe.

If the key goes missing or is replaced by another, those clients can't send or open faxes, their new ones wait at Skyetel, and System status, the dashboard and the monitoring page all say so. Put the right file back and it carries on by itself. The portal never makes a new key while encrypted faxes depend on the old one.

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

## What clients see of the carrier

Not its name. Pages, emails, help and error messages for clients say "the fax service", and the carrier's name is taken out of anything it sends back before a client sees it. Global admins do see it, with the carrier's own words, where that helps: on fax pages, in the debug view, on System status and in their alerts.

The portal's source code does say which carriers it works with. Clients only get a link to it if you've changed the code and filled in **Settings > General > Link to your version's source code**.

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
