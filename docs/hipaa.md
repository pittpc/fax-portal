# Medical offices and HIPAA

For MSPs whose clients are doctors, dentists, pharmacies and others under HIPAA. It says which parts of the rules the portal helps with, and what's left to you and the office.

No software makes anyone compliant, and this isn't legal advice. The rules were looked up in December 2026.

## Before a medical office's first fax

1. **Sign agreements.** You store the office's faxes, so you're its business associate, and it needs a business associate agreement with you. You need one with everyone who handles those faxes for you: your fax carrier, whoever hosts the server, your backup storage and your email provider. HHS says this goes for a provider that [only holds encrypted data without the key](https://www.hhs.gov/hipaa/for-professionals/special-topics/cloud-computing), too. If one of them won't sign, don't use them for medical offices.
2. **Press the button.** **Admin > Clients > Edit > Set up for a medical office** fills in the careful choice for each setting. Look it over, then save:

   | | |
   |---|---|
   | Two-step sign-in | Required for everyone there |
   | Stored faxes | Encrypted |
   | Emails and notifications | Don't say who a fax is from or to, or its subject, and never have it attached |
   | Idle time | Signed out after 30 minutes, with a warning a minute before |
   | Secure links | Always with a password |

3. **Back up the key** (`storage/secret.key`) somewhere other than the server and its backups. Without it nobody can open the encrypted faxes. See [Encrypted faxes](guide.md#encrypted-faxes).
4. **Require two-step sign-in for global admins** under **Settings > Security**. Your own accounts open every client's faxes.
5. **Set how long documents are kept** for the client. How long medical records have to be kept is mostly up to state law, so ask the office, and whether the portal is where they keep them.
6. **Do a risk analysis** of your own and write it down. You need one as a business associate, whatever software you use.

## What the rules ask, and where it is in the portal

These are parts of [45 CFR Part 164](https://www.ecfr.gov/current/title-45/subtitle-A/subchapter-C/part-164). "Addressable" doesn't mean optional: you do it, or write down why something else is good enough.

| The rule | In the portal | Left to you and the office |
|---|---|---|
| **A user name for each person**<br>164.312(a)(2)(i), required | Everyone has an account of their own. An invite is for one person | No shared accounts, however handy at the front desk |
| **Getting to faxes in an emergency**<br>164.312(a)(2)(ii), required | Global admins can open every client's faxes | Write down who does it, and how the office works while the portal is down |
| **Automatic logoff**<br>164.312(a)(2)(iii), addressable | Idle sign-out, with a shorter time for a client. It takes the fax off the screen | Screen locks on the computers |
| **Encryption**<br>164.312(a)(2)(iv), addressable | Encrypted documents, for each client | Fax numbers, names, subjects and notes are in the database, which the portal doesn't encrypt. Encrypt the server's disk and its backups |
| **Audit controls**<br>164.312(b), required | The [audit log](guide.md#audit-log): who opened, downloaded, sent or shared what, and from where. **Who opened it** shows one fax's history | Look at it regularly. 164.308(a)(1)(ii)(D) requires that. Client admins can look at their own office's |
| **Integrity**<br>164.312(c), addressable in part | An encrypted fax that was changed or damaged won't open. `bin/check_faxes.php` checks them all | Run it now and then |
| **Knowing who someone is**<br>164.312(d) | Passwords, a lock after 5 wrong ones, two-step sign-in, passkeys | Reset someone's sign-in only when you're sure it's them |
| **Safe on the way**<br>164.312(e), addressable in part | Pages over https only, once a browser has been there. Emails have a link instead of the fax | Turn on TLS for outgoing email (**Settings > Email**). The fax call itself goes over the phone network |
| **People who leave**<br>164.308(a)(3)(ii)(C), addressable | Turning someone off signs them out everywhere at once. Client admins can do it themselves | Do it the same day |
| **Watching sign-ins**<br>164.308(a)(5)(ii)(C), addressable | Failed ones are in the log, with the address they came from | Look for ones nobody can explain |
| **Backups**<br>164.308(a)(7), required in part | What to back up, and a way to check a restore: [Backup and restore](guide.md#backup-and-restore) | Make them, encrypt them and try one |
| **Only what's needed**<br>164.502(b) | Users can be limited to some of the office's numbers. Emails name nobody | Give people the numbers they work with |
| **Checking who's asking**<br>164.514(h) | [Secure links](guide.md#secure-links) with a password they call for. The portal says what to ask, and logs who took the call | Ask it |
| **Keeping records for 6 years**<br>164.316(b)(2) | Nothing removes entries from the audit log | Keep your policies, agreements and risk analyses that long |

## Sharing a fax by link

The email and the page never say what the document is or who it's for. It's still the office's job to be sure of the person:

- **Another office or an insurer:** use a password. They call for it, and whoever answers checks who it is and presses **They called**.
- **A patient asking for their own records:** check who they are once. If they're on the phone when they ask, read them the password in the same call. A [2026 change to the Privacy Rule](https://www.dlapiper.com/en/insights/publications/2026/11/hhs-finalizes-hipaa-privacy-rule-changes-to-right-of-access-key-points) says offices can't make patients prove who they are in needlessly hard ways, and gives them 15 days to answer a request. Offices have to follow it by July 19, 2027.

## When a fax reaches the wrong person

1. **Stop it.** Turn off the link on the fax's page, or the account under **Users**.
2. **See what happened.** **Who opened it** on the fax's page says whether, when and from which address it was opened. **CSV** saves that.
3. **Tell the office, soon.** It decides whether this is a breach and who else has to know. As its business associate you have to tell it without unreasonable delay, and [within 60 days at most](https://www.law.cornell.edu/cfr/text/45/164.410). Your agreement may well say sooner.
4. **Write down** what happened and what you did.

## What the portal doesn't cover

- **The carrier's copies.** Skyetel keeps every fax, and the portal can't delete it there.
- **Copies elsewhere:** downloads, printouts, a fax machine's paper tray, a client's Nextcloud.
- **The server:** updates, its firewall, who can sign in to it. Whoever controls the server can open the faxes.
- **People:** training, and the policies both you and the office need in writing.

## What may change

HHS proposed in January 2025 to require multi-factor sign-in and encryption outright. That [wasn't final in December 2026](https://hallrender.com/2026/12/22/looking-ahead-to-2027-what-health-care-leaders-need-to-know-about-privacy-cybersecurity-and-ai/), and HHS is aiming for July 2027. **Set up for a medical office** already turns on two-step sign-in and encrypts the documents.
