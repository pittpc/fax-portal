# Fax Portal

A fax portal that MSPs host for their clients, under their own name. Each client's staff sign in to send and receive faxes in the browser, and you manage every client from one place.

It works with [Skyetel](https://skyetel.com) fax numbers today. Other carriers can be added as [one PHP file](docs/technical-notes.md#adding-another-fax-provider).

![A client's dashboard](docs/screenshots/dashboard.png)

## What your clients get

- **Received and sent faxes in one place**, with search, contacts, notes for the office, and who's handling what. New ones arrive by email, or as a notification on a phone or computer.
- **Sending from the browser:** PDFs, pictures, and Word or Excel files, with a cover page and a preview. To one person or up to 25, now or later.
- **Secure links** to share a fax with someone who doesn't use the portal: with a password they call for, an expiry date and a number of views.
- **Plain help when something goes wrong.** Every failed fax says what happened and what to do about it.
- **A confirmation page** for each sent fax, with a picture of its first page.
- **Their fax machine still works.** Faxes it sends and receives show up in the portal too.

| | |
|---|---|
| ![A fax that failed, with what to do about it](docs/screenshots/failed.png) | ![Sending a fax to two people](docs/screenshots/send.png) |

## What you get

- **Your name, logo and color** on every page, in emails and on phones' home screens.
- **Every client on one dashboard**, with what needs attention: a fax machine that stopped printing, faxes that are stuck, a carrier that can't be reached.
- **Limits per client:** how many users, how many pages or faxes a month, and how long documents are kept. Client admins look after their own users.
- **Monthly usage by client**, with a CSV for billing.
- **Security for offices that need it:** two-step sign-in, passkeys, encrypted documents, and an audit log of who opened what. One button sets it all up for a medical office.
- **Your clients don't see your carrier.** Pages, emails and errors never name it.
- **Something to monitor:** a status address for Zabbix, Uptime Kuma or whatever you use.
- **Copies in a client's Nextcloud**, if they have one.

![The MSP's dashboard](docs/screenshots/admin.png)

![The same portal with another MSP's logo and color](docs/screenshots/look.png)

![On a phone](docs/screenshots/phone.png)

## What it needs

- A Linux server with PHP 8.1 or newer, MariaDB 10.5+ or MySQL 8+, and a domain name with SSL. HestiaCP, plain nginx and plain Apache all work.
- `qpdf`, to put cover pages and documents together. LibreOffice is optional, for Word and Excel files.
- A Skyetel account with an API key, and a fax number.
- For the people who use it, an up-to-date browser. The portal is tested in Chrome, back to version 109 from early 2023, and an iPhone needs iOS 16.4 or newer. Secure links open in somewhat older ones too.

It's a small PHP app: no framework, no Composer, no build step.

## Install

**[Installing Fax Portal](docs/install.md)** has the steps for HestiaCP, nginx and Apache. It takes about 20 minutes.

## Update

```
cd /path/to/fax-portal
git pull && php bin/update_db.php
```

Back up the database first. [CHANGELOG.md](CHANGELOG.md) says what's new. To hear about releases, security fixes included, use **Watch > Custom > Releases** at the top of this page on GitHub.

## Read more

- [Running the portal](docs/guide.md): setting up clients, limits, encryption, monitoring, backups
- [Medical offices and HIPAA](docs/hipaa.md): what the portal covers, and what's left to you
- [Technical notes](docs/technical-notes.md): how it works inside, adding a carrier
- [Contributing](CONTRIBUTING.md) and [the tests](tests/README.md)
- [Reporting a security problem](SECURITY.md)

**Medical offices.** One button sets a client up for private information: two-step sign-in, encrypted documents, emails that name nobody, a short idle time and links that always need a password. That doesn't make anyone HIPAA compliant by itself. [The HIPAA guide](docs/hipaa.md) has the rest, starting with the agreements you need.

## License

[GNU Affero General Public License v3](LICENSE). You can use it for your business, charge for it and change it. If you change it and other people use your version, your clients included, you have to offer them your version's source code: put a link to it under **Admin > Settings > General**. An unchanged copy doesn't need that.

Copyright (C) 2026 PittPC and contributors. It comes with no warranty. The libraries in it have [licenses of their own](lib/README.md).
