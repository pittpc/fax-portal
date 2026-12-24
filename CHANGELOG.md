# Changelog

What's new in each release, for the people who run the portal. Versions are the year and month. Update with `git pull && php bin/update_db.php`.

## 26.12

The first release for other MSPs.

**For your clients**

- Send and receive faxes in the browser, from a computer or a phone, with email alerts and notifications.
- Send to up to 25 people at once, or at a time they pick.
- Share a fax by secure link with someone who doesn't use the portal: with a password they call for, an expiry date and a number of views.
- Contacts the whole office shares, notes on faxes, and who's handling what.
- Plain words for why a fax failed, with what to do next.
- A confirmation page for every sent fax.
- Blocked senders go to a Junk box.
- Everyone can see their own activity, sign-ins to their account included.

**For you**

- Your own name, logo, icon and color, on every page and in emails.
- Every client on one dashboard, with what needs attention.
- Client admins look after their own users, up to the limit you set, and see what everyone in their office did. Quotas by pages or faxes a month.
- Encrypted documents, how long they're kept, and whether secure links are allowed, for each client.
- Two-step sign-in and passkeys, required where you want them.
- One button that sets a client up for private information, such as a medical office's, and [a guide to HIPAA](docs/hipaa.md).
- Emails and notifications that don't name anyone, and a shorter idle time, for the clients that need it.
- Invite people by email, or with a link you pass on yourself.
- An audit log that also has failed sign-ins and keeps names after an account is deleted, monthly usage with a CSV, and using the portal as a client to help them.
- Alerts when a client's fax machine stops printing, and a status address for your monitoring.
- Copies of received faxes in a client's Nextcloud.
- The dashboard lists what a new install still has to have filled in, and System status shows the version.

**For developers**

- Fax carriers are single files in `src/providers/`. Skyetel is the first.
- The tests run in a real browser against a stand-in carrier, here and on GitHub.
- The pages use Bootstrap 6.0.0-alpha.2, with plain colors for older browsers in `older-browsers.css`. See "Pages" in [the technical notes](docs/technical-notes.md).
- Licensed under the AGPL v3.
