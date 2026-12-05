<div align="center">

<a href="https://synapsecyber.io"><img src="docs/brand/synapsecyber-banner.webp" width="100%" alt="SynapseCyber: the team behind SynapseMail"></a>

# SynapseMail

### 🔐 Self-hosted webmail with two-factor sign-in, multi-mailbox access and search, encrypted mailbox backups, and built-in administration. Built on Roundcube.

**SynapseMail is a self-hosted webmail platform for hosting providers, businesses, and self-hosters.** It brings
multiple mailboxes into one interface, with one inbox list and one search across all of them, and adds a modern
message editor, two-factor authentication for webmail sign-ins, and an admin panel for managing security, encrypted
backups (including daily mailbox backups to Backblaze B2), and signed updates. Roundcube powers the webmail engine.
Runs on shared PHP hosting (cPanel, Plesk, DirectAdmin) or Docker, with the IMAP/SMTP mail server you already have,
and installs as an app on phones and computers.

![Version](https://img.shields.io/badge/version-3.7.0-7fb8cc)
![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4)
![Roundcube](https://img.shields.io/badge/Roundcube-1.7.7-37beff)
![2FA](https://img.shields.io/badge/2FA-TOTP-2ea44f)
![Send As](https://img.shields.io/badge/Send%20As-VERIFIED%20SMTP-e0a030)
![Inboxes](https://img.shields.io/badge/other%20inboxes-IMAP%20over%20TLS-1f68bc)
![Updates](https://img.shields.io/badge/updates-signed%20Ed25519-2ea44f)
![Mobile](https://img.shields.io/badge/mobile-ready-ff8c42)
![Languages](https://img.shields.io/badge/languages-English%20%7C%20Persian%20%7C%20Arabic-9b59b6)
![WHM plugin](https://img.shields.io/badge/WHM-plugin-ff6c2c)
![Docker](https://img.shields.io/badge/Docker-amd64%20%7C%20arm64-2496ed)
![License](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)

[✨ New in 3.7](#new) · [🚀 Install](#install) · [🐳 Docker](#docker) · [🖥️ WHM](#whm) · [📸 Screenshots](#screenshots) · [🛡️ Security](#security) · [📤 Send As](#send-as) · [📱 Mobile](#mobile) · [🧭 Roadmap](#roadmap) · [❓ FAQ](#faq)

<img src="docs/screenshots/inbox.webp" alt="SynapseMail secure webmail inbox: modern Roundcube interface with passcode reminder" width="100%">

### 🖥️ [Try the live demo →](https://sm-demo.synapsecyber.io)

| | Address | Sign in |
|---|---|---|
| 📬 Webmail | [sm-demo.synapsecyber.io](https://sm-demo.synapsecyber.io) | `demo` / `demo`, 2FA `123456`, passcode `1234` |
| 🧑‍💼 Admin panel | [sm-demo.synapsecyber.io/admin/synapsemail-demo](https://sm-demo.synapsecyber.io/admin/synapsemail-demo) | `admin` / `demo`, 2FA `123456` (read-only) |

Sample data only. No mail server is connected and nothing is sent.

**⭐ If SynapseMail is useful to you, please give it a star. It helps other people find it.**

</div>

---

<a id="new"></a>

## ✨ New in 3.7: one inbox, real search, and mailbox backups

- **All inboxes in one list.** The mail of every inbox you added, in date order, with previews. Next and previous move
  across inboxes, and a slow inbox never holds the list up.
- **Search that finds it.** One search across every inbox and folder, a search panel in both designs, search words
  such as `from:`, `after:`, `has:attachment` or `larger:5M`, chips you can remove, suggestions and recent searches.
- **Views and saved searches** under the folders: All unread, All flagged, With attachments, VIP senders, and your own
  saved searches. Mark VIP senders with the crown in an open message.
- **Mailbox backup to Backblaze B2.** A daily, encrypted copy of every mailbox and of the app data, a recovery kit, and
  restores into a new folder or the original ones. See [docs/MAILBOX-BACKUP.md](docs/MAILBOX-BACKUP.md).
- **Install it as an app** on phones and computers, with an offline page, new-mail notifications while it is open, and
  the unread count on the app icon.
- **Easier to use:** AA text contrast in every style, keyboard and zoom fixes, lighter pages, a switch for automatic
  contacts, and a small refresh spinner instead of a message on every refresh.

3.7.0 also brings the fixes prepared for 3.6.2. The [changelog](CHANGELOG.md) has the full list and the known limits.

## 🔓 New in 3.6.1: SynapseMail is open source

From 3.6.1, SynapseMail is free and open-source software under the **GNU General Public License v3.0 or later**.
Use it for any purpose, including commercially, study it, change it and share your changes. Hosting providers and
businesses can offer and support it, and contributions are welcome ([CONTRIBUTING.md](CONTRIBUTING.md)).

This change was planned for 4.0 and has been brought forward. 3.6.1 changes only the licence and the documentation;
the features are those of 3.6.0. Earlier releases stay under the licence they were published with. See
[License](#license).

## 🔐 New in 3.6: stronger keys, your devices and sessions, safer updates

- 🔑 **Stronger key handling.** Stored two-factor secrets and mailbox passwords have their own encryption keys,
  separate from the session key and bound to their owner. Rotate them in **Admin › Security**; backups carry them.
- 💻 **Trusted devices and sessions.** **Settings › Security** lists the browsers that skip the passcode and every
  browser signed in to your account. Remove one, or sign out everywhere else. A new passcode or password removes them
  all.
- 🔄 **Safer updates.** Updates from the admin panel finish only when the database is up to date, undo themselves
  when something fails or stops half way, and remove files a release no longer has.
- ♻️ **Reinstall without losing secrets.** Delete `config/installed.lock` and rename `config/synapse.inc.php` to
  `synapse.inc.php.keep` before running the installer again.
- 🧰 **For admins.** Server capabilities on the Overview page, optional scheduled tasks (cron), extra Roundcube
  plugins that updates keep, and MySQL or PostgreSQL support for the SynapseMail tables.
- 🖼️ **Lumen** switches styles faster and takes your own background pictures.

> After updating to 3.6, everyone signs in again once, and each remembered device asks for the passcode once.

<a id="new-357"></a>

## ✨ New in 3.5.7: Lumen, a new light design

<img src="docs/screenshots/lumen-inbox.webp" alt="SynapseMail Lumen design: light glass inbox in the Blush style" width="100%">

- 🎨 **Lumen, a new design next to Cyber.** Light, formal glass panels over soft colour backgrounds, in three styles:
  **Blush**, **Lagoon** and **Dusk** (dark), or **Match system**. Cyber, the original security console look, keeps
  all its themes.
- 🧭 **Choose your look.** A short chooser on first sign-in and after each update shows both designs live. Skip it,
  or change your choice any time in Settings › Appearance. The sign-in page has its own Appearance button.
- ✨ **A smooth transition** when you switch looks: shorter with reduced motion, none with animations off.
- 📱 **Phones:** the sign-in, two-factor and passcode steps now fit above the keyboard, without scrolling.
- 🐞 **Fixes:** plain-text mail no longer shows double line breaks, the mailbox menu is no longer cut off and long
  lists scroll, and light themes draw empty panes, contact pictures and the import dialog correctly.

| 🌙 Lumen Dusk: split view | ✍️ Writing in Lumen Lagoon |
|:---:|:---:|
| <img src="docs/screenshots/lumen-reader-dusk.webp" alt="SynapseMail Lumen Dusk: message list and reading pane side by side in dark glass" width="100%"> | <img src="docs/screenshots/lumen-compose-lagoon.webp" alt="SynapseMail Lumen Lagoon: writing a reply in the large compose window" width="100%"> |
| 🧭 **Choose your look** | 🎨 **Settings › Appearance** |
| <img src="docs/screenshots/lumen-chooser.webp" alt="SynapseMail look chooser: pick Lumen or Cyber and see it right away" width="100%"> | <img src="docs/screenshots/lumen-appearance.webp" alt="SynapseMail Appearance settings: design first, then the styles of that design" width="100%"> |

<img src="docs/screenshots/lumen-signin.webp" alt="SynapseMail sign-in page in Lumen Blush, with the colour dots and the Appearance button" width="100%">

| 📱 Inbox | 📱 Reading | 📱 Two-factor code |
|:---:|:---:|:---:|
| <img src="docs/screenshots/lumen-mobile-inbox.webp" alt="SynapseMail Lumen on a phone: inbox with two-line rows" width="240"> | <img src="docs/screenshots/lumen-mobile-reader.webp" alt="SynapseMail Lumen on a phone: reading a message" width="240"> | <img src="docs/screenshots/lumen-mobile-2fa.webp" alt="SynapseMail Lumen on a phone: the authenticator code step above the keyboard" width="240"> |
<br>
<h2 align="center">💻<a href="#screenshots">Cyber Screenshots →</a></h2>
<br>
<br>
<a id="new-356"></a>
## 🛡️ 3.5.6 and 3.5.5: security updates

- 🛡️ **Security fixes** for the compose window, sign-in and two-factor settings, rate limits, Send As and other-inbox
  server tests, and the admin panel. Please update every copy of SynapseMail.
- 🔑 **Confirm it's you:** setting a first passcode or turning on two-factor authentication asks for your mailbox
  password or a current authenticator code.
- 🗄️ **Admin backups** now need your authenticator code, like restore and updates.
- 📦 **Release packages** are built from a clean copy of one version and checked file by file before signing.

<a id="new-355"></a>

- 🛡️ **Security fixes** for sign-in, Send As, backups, updates and the Docker image. Please update every copy of
  SynapseMail.
- 🧩 **Roundcube core 1.7.7**, with all security fixes of Roundcube 1.7.6 and 1.7.7.
- 📮 **Send As:** the 6-digit code now always comes from your own mail server, and sending only works from your own
  addresses.

<a id="new-354"></a>
<a id="new-353"></a>

## ✨ New in 3.5.x: send **and read** from every address

| 📥 All your addresses in one inbox | 🔀 Or open one inbox at a time |
|:---:|:---:|
| <img src="docs/screenshots/all-inboxes.webp" alt="SynapseMail All inboxes: mail of every address in one list, labeled with the address it came to, read on its own server" width="100%"> | <img src="docs/screenshots/inbox-menu.webp" alt="SynapseMail mailbox menu: All inboxes, your own mailbox, or one of your Send As addresses" width="100%"> |

- 🐳 **Official Docker image** for **amd64 and arm64**: `ghcr.io/xcodz/synapsemail`. One command starts it
  ([🐳 Docker](#docker)), and all settings and data stay in one volume.
- 🔐 **Built from the signed release.** GitHub Actions builds every image from the release zip and stops if the
  SynapseCyber signature or any file does not match.
- 🔄 **Simple Docker updates.** Pull the new image and start it again: your settings, users and admin account are kept,
  and the database is updated on start.
- 📥 **All inboxes in one list.** Your inbox can show the mail of your Send As addresses together, each message
  labeled with the address it came to. The mail stays **on that address's own server**: nothing is copied into your
  main mailbox. Replies come from the right address, and the menu above the folders still opens one inbox at a time.
- ⬆️ **Updates from the admin panel.** Check and install a new version with one click, or upload the release zip.
  Every release is **signed by SynapseCyber**: changed, unsigned or older zips are refused, your settings and data
  are never touched, and the replaced files are kept as a rollback copy.
- 🎨 **Settings › Appearance.** Five themes plus Match system, animations on, reduced or off, background effects, text size, a compact
  list, higher contrast and underlined links. Saved to the account, ready before the page draws.
- 🌤️ **Soft Light theme.** A calm grey-blue light theme, easy on the eyes, for the webmail, the sign-in page and
  the admin panel. **Match system** switches between Soft Light and your dark theme.

📋 [Full changelog](CHANGELOG.md)

---

## 👋 What is SynapseMail?

SynapseMail is a **webmail**: the website where people read and send their email. It connects to the **mail
server you already have**, for example your cPanel or Plesk hosting. You do not need a new mail server and you do
not need a database server: the installer and the Docker image use SQLite.

SynapseMail is a webmail distribution built on [Roundcube](https://roundcube.net), the trusted open-source webmail.
Roundcube does the mail work (IMAP, SMTP, message parsing, address books). SynapseMail adds what
many teams need today: **stronger sign-in security, a modern interface that works well on phones, a smart web
installer and a private admin panel.**

> 💡 **It is not just a theme.** A theme only changes colours. SynapseMail adds a passcode lock, two-factor
> authentication, brute-force protection, device trust, **Send As and the inboxes of all your addresses**, a server
> check before install, an admin panel with backups and **signed updates**, and a new editor for left-to-right and
> right-to-left email.

> ⚠️ **Please read: what 2FA covers today.** The passcode and 2FA protect **the SynapseMail webmail**. They do not
> change your mail server. **IMAP, POP3 and SMTP** (Outlook, Thunderbird, the phone mail app) and **other webmail
> on the same server** (for example the default Roundcube in cPanel) still sign in with **the password only**.
> Closing these doors is the next big step of the project. [Read more](#security-model) · [See the roadmap](#roadmap)

---

## 🆚 Roundcube vs SynapseMail

| | Roundcube (default) | **SynapseMail** |
|---|:---:|:---:|
| Read and send email (IMAP/SMTP) | ✅ | ✅ |
| Modern interface with two designs: Lumen (light glass) and Cyber (5 themes) | ➖ | ✅ |
| 🎨 Appearance settings: reduced motion, text size, contrast | ➖ | ✅ |
| Phone and tablet layouts | ✅ | ✅ **redesigned for touch** |
| 🔢 Passcode lock after the password | ❌ | ✅ |
| 📱 Two-factor authentication (TOTP) + recovery codes | plugin needed | ✅ **built in** |
| 🧱 Brute-force lockout for passcode and 2FA | ❌ | ✅ |
| 📤 **Send As**: every address with **its own SMTP server**, proven with a code | ➖ one server only | ✅ **built in** |
| 📥 **All inboxes in one list**: read your other addresses without importing them | ❌ | ✅ |
| 🧷 "Remember this device" with automatic idle sign-out | ➖ | ✅ |
| ✍️ Editor with LTR + RTL in the same email | ➖ | ✅ |
| 🧙 Web installer that checks your hosting panel | basic | ✅ **with fix steps per panel** |
| 🧑‍💼 Admin panel (users, policy, backups) | ❌ | ✅ |
| ⬆️ Signed updates installed from the admin panel | ❌ | ✅ |
| 📊 Email deliverability score (SPF, DKIM, DMARC...) | ❌ | ✅ |
| 🌐 No third-party requests (fonts and icons included) | ✅ | ✅ |

---

<a id="screenshots"></a>

## 📸 Screenshots

**🎬 A quick tour:** sign in → 2FA code → passcode → inbox → RTL email → security settings

<img src="docs/screenshots/demo-tour.gif" alt="SynapseMail demo: secure webmail sign-in with two-factor authentication, passcode lock, inbox and RTL email" width="100%">

| 🔐 Sign in | 📱 On a phone |
|:---:|:---:|
| <img src="docs/screenshots/login-desktop.webp" alt="SynapseMail secure sign-in page for webmail" width="100%"> | <img src="docs/screenshots/login-mobile.webp" alt="SynapseMail mobile webmail sign-in on a phone" width="260"> |

| 🧙 Web installer | 🛠️ Installer help for your hosting |
|:---:|:---:|
| <img src="docs/screenshots/installer-own.webp" alt="SynapseMail web installer: prove hosting ownership" width="100%"> | <img src="docs/screenshots/installer-env.webp" alt="SynapseMail installer: server check with nginx rules and fix steps" width="100%"> |

| 🎨 Appearance in Soft Light | 🧑‍💼 Admin panel |
|:---:|:---:|
| <img src="docs/screenshots/appearance.webp" alt="SynapseMail Appearance settings: theme cards, animations and background effects in the Soft Light theme" width="100%"> | <img src="docs/screenshots/admin-overview.webp" alt="SynapseMail admin panel overview: mailboxes, 2FA use, blocked sign-ins, deliverability and system health" width="100%"> |

---

<a id="security"></a>

## 🛡️ Sign-in security

Passwords leak. They are reused, guessed or stolen by phishing. SynapseMail adds layers **after** the password,
so a stolen password alone does not open the webmail.

### 🔢 Passcode lock
- A **4 or 6-digit passcode** is asked after the password, like the PIN on your phone.
- Each user chooses **how often**: on every sign-in, or every **3, 7 or 30 days on each device**.
- A **private hint** helps users remember it (the passcode itself is never shown).
- **5 wrong codes** end the session. **10 wrong codes** in a row lock the account for **1 hour**.
- Forgot the passcode? Erasing it **locks the account for 24 hours**, so an attacker cannot simply reset it.

### 📱 Two-factor authentication (2FA)
- **TOTP codes** from Google Authenticator, Microsoft Authenticator, Authy, 1Password and other apps.
- **One-time recovery codes** if the phone is lost.
- An **admin policy**: 2FA off, optional, or **required for everyone**.

### ⏱️ Sessions and devices
- **Idle sign-out:** a normal session ends after **30 minutes without activity**, or when the browser closes.
- **"Remember this device":** a trusted device stays signed in for 15 days and renews while it is used.
- **Rate limits** for each account and each IP address stop password-guessing attacks.
- **Password change** (cPanel) needs the current password, and every attempt is logged.

<a id="security-model"></a>

### 🔍 Honest security model

We think security software must be clear about its limits. Here is exactly what SynapseMail protects today:

| Way to open the mailbox | Password needed | Passcode / 2FA needed |
|---|:---:|:---:|
| 🌐 **SynapseMail webmail** | ✅ | ✅ **yes** |
| 📨 Mail apps over **IMAP / POP3** (Outlook, Thunderbird, phone mail apps) | ✅ | ❌ no |
| 📤 Sending over **SMTP** | ✅ | ❌ no |
| 🧩 **Other webmail** on the same server (for example cPanel's default Roundcube) | ✅ | ❌ no |
| 🖥️ The **hosting panel** itself (cPanel, Plesk, ...) | its own login | its own 2FA settings |

**Why?** SynapseMail is a webmail. It sits in front of your mail server but does not replace it. The mail server
still accepts the password from any app that asks.

**What you can do today:**
- 🔑 Use a **strong, unique password** for every mailbox.
- 🧱 Turn on the protections of your server or panel (for example cPHulk on cPanel, Fail2Ban, or app passwords
  where your mail server supports them).
- 🚫 If you do not use mail apps, ask your host to limit IMAP/POP3/SMTP access, or disable other webmail apps.
- 🖥️ On a WHM server, install the [WHM plugin](#whm) so cPanel's Webmail login opens SynapseMail, where the
  passcode and 2FA apply.

**What comes next:** the **server edition** will let administrators make SynapseMail the only webmail on a server
and work toward protecting the other doors too. See the [roadmap](#roadmap).

---

<a id="send-as"></a>

## 📤 Send As: one webmail for all your addresses

Most people have more than one email address: a work address, a shop or project address, a personal address.
With **Send As** you write from **all of them in SynapseMail**. No more switching between apps and accounts.

- 🧙 **Smart setup wizard**: type the address, and SynapseMail **finds the server settings by itself**. It knows the
  popular mail providers and reads the settings that a domain publishes. You can still change every setting.
- 🔢 **Proven with a code**: your mail server sends a 6-digit code to the new address. Only the real owner can read
  it and add the address, so nobody can send email in somebody else's name.
- 📮 **The right server for every address**: each address sends through **its own SMTP server**, so SPF, DKIM and
  DMARC can pass, which helps your email reach the **inbox instead of spam**.
- ✍️ **A name and a signature for each address**, and one **default address**.
- ↩️ **Smart replies**: a reply comes from the address the message was sent to (or always from your default).
- 📥 **Read their inboxes too**: your inbox can show the mail of the addresses you turn on, together, or open one of them from
  the menu above the folders. SynapseMail reads each message **on that address's own server** (IMAP over TLS):
  nothing is copied into your main mailbox, and replies come from the right address automatically.
- 🔐 **Built like a security product**: passwords are encrypted with your install key, they are **only sent over
  TLS**, certificates are checked, private networks are blocked, and every change is logged.
- 🧱 **Clear help when something is wrong**: wrong password, App Password needed, a certificate for another name,
  or a hosting firewall that blocks outgoing mail. SynapseMail tells you what happened and **how to fix it**.
- 🏠 **On your own server**: your addresses, passwords and settings stay with you, not with an outside service.

Works with **any SMTP server**: your hosting mail (cPanel, Plesk, DirectAdmin...), your company mail server and
popular mail providers (App Passwords supported). 📖 [Send As guide](docs/SEND_AS.md)

---

<a id="mobile"></a>

## 📱 Made for phones too

SynapseMail has **one responsive layout built for desktop, tablet and phone**, not a desktop page made smaller.

- 👆 Big touch targets and simple navigation on small screens
- 📨 Read, write, search and manage folders on the phone
- 🔐 The passcode and 2FA screens are designed for one-hand use
- 🌗 Two designs, **Lumen** and **Cyber**, with light and dark styles, or follow the system, on every device
- 🪟 On desktop: **floating reading windows** and a **command palette** (⌘K / Ctrl+K)

---

## 🎨 Make it yours: Appearance

Settings › Appearance puts the look in the user's hands, and it is saved to the account:

- 🎨 **Design**: **Lumen**, light glass panels over soft colour backgrounds, or **Cyber**, the security console look
- 🌗 **Style**: in Lumen, Blush, Lagoon, Dusk or **Match system**; in Cyber, Synapse Dark, Amber Shield, Terminal
  Green, Secure Blue, **Soft Light** or **Match system**
- 🎞️ **Animations**: follow the system, reduced (no background effects, short fades only) or off
- 🔠 **Text size** for the message list, the reader and the editor, and a compact message list
- ♿ **Higher contrast** and **underlined links**, so nothing depends on colour alone

---

## ✍️ Writing email in any language

- A rich text editor (built with Lexical) with fonts, text styles and lists
- **Left-to-right and right-to-left in the same email**, set for each paragraph
- Interface in **English, Persian (فارسی) and Arabic (العربية)**; Persian and Arabic use Tahoma by default
- HTML emails are made **easy to read in dark mode automatically**, or shown in their original colours

---

## 🧑‍💼 Admin panel

The admin panel lives at a **private address** (`/admin/<secret-key>`). People without the address see
"404 Not Found". It has its own admin account, and **2FA is required**.

- 🩺 **Health checks**: PHP, folders, HTTPS, mail server connections, hosting panel
- 👥 **Users**: reset a passcode or 2FA, end sessions
- 🔐 **Security policy**: for example, make 2FA required
- 📤 **Send As settings**: turn it on or off, allow reading other inboxes, set the number of addresses, and
  check that your host allows outgoing mail connections
- ⬆️ **Updates**: install a new version with one click, or upload the release zip. Only releases signed by
  SynapseCyber are accepted, every file is checked, your settings and data are kept, and the replaced files
  are saved first
- 📊 **Deliverability score**: MX, PTR, SPF, DKIM, DMARC, TLS and blacklist checks for your domains
- 💾 **Encrypted backup and restore**
- ☁️ **Encrypted mailbox backups to Backblaze B2**: every mailbox and the app data, every day, encrypted on your
  server for a recovery key only you keep. Restore on the same or a new server. 📖 [Mailbox backup guide](docs/MAILBOX-BACKUP.md)
- 📜 **Logs** for sign-ins and admin actions

---

<a id="install"></a>

## 🚀 Install in 5 minutes

> 🖥️ Want to look first? Try the [live webmail demo](https://sm-demo.synapsecyber.io) (`demo` / `demo`, 2FA
> `123456`, passcode `1234`) and the read-only [admin panel demo](https://sm-demo.synapsecyber.io/admin/synapsemail-demo)
> (`admin` / `demo`, 2FA `123456`). No mail server is connected.

### 📦 Upload the zip (any PHP hosting)

1. Download `SynapseMail_v<version>.zip` from [Releases](../../releases).
2. Extract it into a folder on your website, for example `public_html/mail`.
3. Open `https://your-domain/mail/` in your browser.
4. Follow the installer. ✅

The installer:
1. asks you to **prove that you own the hosting account** (you put a short code in a file called `setup.key`),
2. **checks your server** and detects your hosting panel,
3. **finds your mail server** (IMAP and SMTP),
4. creates the **admin account with 2FA**,
5. then **locks itself**. 🔒

Full steps: [app/INSTALL-SYNAPSEMAIL.txt](app/INSTALL-SYNAPSEMAIL.txt)

<a id="docker"></a>

### 🐳 Docker (any Linux server, amd64 and arm64)

```bash
docker run -d --name synapsemail --restart unless-stopped -p 127.0.0.1:8080:80 -v synapsemail-data:/data ghcr.io/xcodz/synapsemail:latest
```

Open it (put your HTTPS reverse proxy in front of port 8080), and when the installer shows its code, save it with
`docker exec synapsemail setup-key SM-XXXX-XXXX-XXXX`. Everything else is the same installer. Settings, users and
the admin account live in the `/data` volume; updates are `docker pull` and a new container.

The image is built from the signed release zip: the build checks the signature and every file first. Compose file,
HTTPS, backups and updates: [Docker guide](docker/README.md).

### ✅ Requirements

| Needed | Details |
|---|---|
| 🐘 PHP | 8.1 or newer, with `pdo_sqlite`, `intl`, `mbstring`, `openssl`, `dom`, `xml`, `json`, `session`, `ctype` and `filter` (standard on cPanel); `sodium` and `zip` for updates from the admin panel (`sodium` also for mailbox backups), `fileinfo` and `gd` recommended |
| 📮 Mail server | any IMAP + SMTP server |
| 🗄️ Database | not needed: SynapseMail uses SQLite (one file) |
| 🔒 HTTPS | strongly recommended (free with Let's Encrypt or AutoSSL) |

### 🧰 Supported hosting panels

The installer **detects your panel** and shows the right steps when something needs fixing, for example a
missing PHP extension or a folder without write permission.

| | | | |
|---|---|---|---|
| ✅ cPanel | ✅ Plesk | ✅ DirectAdmin | ✅ HestiaCP / VestaCP |
| ✅ CloudPanel | ✅ aaPanel | ✅ ISPConfig | ✅ Linux server (no panel) |

🛑 **nginx:** `.htaccess` files do not work on nginx. The installer tests this. If your private folders can be
downloaded, it shows ready nginx rules for your folder and waits until they are in place.

📖 [Troubleshooting](docs/TROUBLESHOOTING.md) · [Steps for each hosting panel](docs/HOSTING-PANELS.md)

---

<a id="whm"></a>

## 🖥️ For WHM servers: send cPanel Webmail to SynapseMail (optional, recommended)

On a cPanel & WHM server, every mailbox also has cPanel's own Webmail (Roundcube on port 2096). That login asks
only for the password, so it skips SynapseMail's passcode and 2FA. The **SynapseMail WHM plugin** sends those
Webmail logins to your SynapseMail address instead, so your users land on the protected webmail and everyone uses
one address. It is optional: SynapseMail works without it, and we recommend it for WHM admins.

```bash
bash <(curl -fsSL https://repo.synapsecyber.io/synapsemail/whm-plugin-only/install.sh)
```

Run it as root on the WHM server. It asks for your SynapseMail address (for example `https://example.com/mail`).

<img src="docs/screenshots/whm-install.gif" alt="SynapseMail WHM plugin installer in the terminal: address question, progress with checks, summary" width="100%">

- ➡️ **Every Webmail door:** ports 2095/2096, `webmail.<domain>` and `/webmail` on every site open SynapseMail.
- ✅ **cPanel and WHM logins stay as they are**, and cPanel's own files are never edited.
- 🩺 **Checked before it counts:** after switching, it loads the Webmail, cPanel and WHM logins on the server. If
  anything looks wrong, the original login page comes back by itself.
- 🔄 **Survives cPanel updates:** a cPanel update hook rebuilds it after every update.
- 🧑‍💼 **WHM page:** *Plugins › SynapseMail Webmail* shows the status and has buttons for check, rebuild, restart
  the login service, turn off or on, change the address and update. Uninstall is a separate step you confirm.
- 🔐 **Signed:** the installer checks the SynapseCyber signature of the package before it changes anything.

| Command | What it does |
|---|---|
| `smwhmplugin` | status |
| `smwhmplugin -rollback` | turn it off and restore the original login page (the plugin stays installed) |
| `smwhmplugin -enable` | turn it on again |
| `smwhmplugin -url https://example.com/mail` | change the address |
| `smwhmplugin -update` | install the latest version |
| `smwhmplugin -uninstall` | roll back and remove the plugin |

Needs cPanel & WHM 110 or newer (tested on 138 with AlmaLinux 9) and SynapseMail installed on one of the server's
sites. ⚠️ It is a redirect, not a wall: the *Check Email* button inside cPanel and Webmail sessions that are already
signed in still open cPanel's Webmail, and IMAP, POP3 and SMTP are not changed (see the
[security model](#security-model)).
📖 [WHM plugin guide](whm-plugin/README.md)

| 🧑‍💼 WHM › Plugins › SynapseMail Webmail | 🗑️ Uninstall is a separate step you confirm |
|:---:|:---:|
| <img src="docs/screenshots/whm-page.webp" alt="SynapseMail WHM plugin page: redirect status, the Webmail entry points flowing to the SynapseMail address, login health, quick actions and updates" width="100%"> | <img src="docs/screenshots/whm-uninstall.webp" alt="SynapseMail WHM plugin uninstall step: what will be removed, turn the redirect off instead, type uninstall to confirm" width="100%"> |

---

<a id="faq"></a>

## ❓ FAQ

**Is SynapseMail a Roundcube skin or theme?**
No. It is a webmail distribution built on Roundcube 1.7.7: Roundcube's core, unchanged, plus SynapseMail's own
interface, security features (passcode, 2FA, lockouts, device trust), web installer, admin panel, signed updates and
editor, released and supported as one product.

**Does it work with cPanel webmail?**
Yes. Install it in a folder of your cPanel account. It connects to the cPanel mail server and can change mailbox
passwords through cPanel.

**Does 2FA also protect IMAP and SMTP?**
Not yet. The passcode and 2FA protect the SynapseMail webmail. Mail apps (IMAP, POP3, SMTP) and other webmail on the
same server still need only the password. See the [Honest security model](#security-model) and the [roadmap](#roadmap).

**Does it work on phones?**
Yes. It has its own phone and tablet layouts, including the passcode and 2FA screens.

**Does it support right-to-left languages?**
Partly. Persian and Arabic translations are included (still drafts), and the editor lets one email mix LTR and RTL
paragraphs. A fully mirrored right-to-left layout is planned.

**Is it free?**
Yes. SynapseMail is free and open-source software under GPL-3.0-or-later: you may use it for any purpose, including
commercially, change it and share your changes. See [License](#license).

**Can I send from my other email addresses?**
Yes. Settings › Send As adds any address with its own SMTP server. The wizard finds the settings, a code proves
the address, and each address has its own name and signature. See the [Send As guide](docs/SEND_AS.md).

**Do I need MySQL?**
No. The installer and the Docker image use SQLite, so there is nothing extra to set up.

**Is there a Docker image?**
Yes: `ghcr.io/xcodz/synapsemail` for amd64 and arm64, built from the signed release zip. See [Docker](#docker).

**Can cPanel's Webmail open SynapseMail instead of Roundcube?**
Yes, on a WHM server. The optional [WHM plugin](#whm) sends the Webmail login (ports 2095/2096,
`webmail.<domain>` and `/webmail`) to your SynapseMail address, and you can roll it back with one command.

---

<a id="roadmap"></a>

## 🧭 The journey: this is only the beginning

SynapseMail 3.x is the **first public release**, not the finished product. It is the base we will build on, step by
step, together with the people who use it. 💪

### ✅ Already here
- Passcode lock, 2FA with recovery codes, lockouts, idle sign-out, and trusted devices and sessions you can see and
  remove
- 🔑 Separate, rotatable encryption keys for stored secrets, and updates that finish safely or undo themselves
- 📤 Send As: other addresses with their own SMTP server, a setup wizard and a code check
- 📥 All inboxes in one list: read those addresses in SynapseMail, without importing them
- 🔍 One search across every inbox and folder, with views (All unread, All flagged, With attachments, VIP senders)
  and saved searches
- ☁️ Daily encrypted mailbox backups to Backblaze B2, with a recovery kit and restore on the same or a new server
- 📲 Install it as an app on phones and computers, with new-mail notifications while it is open
- ⬆️ Signed updates installed from the admin panel
- 🎨 Two designs, Lumen and Cyber, with Appearance settings and a look chooser
- Modern interface for desktop, tablet and phone, in English, Persian and Arabic
- Web installer with hosting panel detection, and a private admin panel with health checks and backups
- 🖥️ WHM plugin: cPanel's Webmail logins open SynapseMail, with a WHM page, rollback and uninstall
- 🐳 Docker image for amd64 and arm64, built from the signed release

### 🛠️ Next steps (planned)
- ⚡ **One-command installer** for Linux servers and SSH accounts, with signature checks and a terminal interface
- 🖥️ **Server edition for WHM**: install SynapseMail once for the whole server and manage it from WHM, building on
  the WHM plugin, with the option to make SynapseMail the only webmail on the server
- 📦 **Three ways to install**: server edition (WHM), overlay (SynapseMail on top of your own Roundcube) and the
  full package (like today)

### 💭 Ideas we are exploring
- 🔐 Ways to protect **IMAP and SMTP** as well, together with the mail server
- 🗝️ Passkeys and more sign-in options
- 🔑 OAuth sign-in for Send As (no App Password needed)
- 🌍 More languages

Have an idea or a need? [Open an issue](../../issues) and tell us. ⭐ **Star the repository** to follow the journey.

---

## 🔄 Updating

**From the admin panel (3.5 and newer):** open **Admin › Updates**. Click **Check now** and **Install**, or upload
the `SynapseMail_v<version>.zip` from [Releases](../../releases). SynapseMail checks the signature and every file
before it writes anything, keeps your settings and data, and saves the files it replaces in `db/`.

**By hand:** download the zip from [Releases](../../releases) and extract it over your install folder. Your
settings and data are kept.

**Docker:** `docker compose pull && docker compose up -d` (or pull `ghcr.io/xcodz/synapsemail:latest` and start a
new container with the same volume). See the [Docker guide](docker/README.md#updates).

**Coming from 3.4 or older?** Those versions have no Updates page yet, so install 3.5 by hand once. From then on,
updates come from the admin panel.

👀 Tip: on GitHub, choose **Watch › Custom › Releases** to get a message when a new version is out. See the
[changelog](CHANGELOG.md).

---

## 🗂️ Repository layout

| Folder | What is inside |
|---|---|
| `app/` | 📦 the complete package: Roundcube 1.7.7 + SynapseMail ([file list](app/SYNAPSEMAIL-FILES.txt)) |
| `editor/` | ✍️ source code of the email editor (Lexical) |
| `whm-plugin/` | 🖥️ the WHM plugin (`smwhmplugin`): [guide](whm-plugin/README.md) |
| `docker/` | 🐳 the Docker image (`Dockerfile`, `compose.yaml`): [guide](docker/README.md) |
| `tools/` | 🛠️ release build and helper scripts |
| `docs/` | 📖 help, troubleshooting and screenshots |

**🧪 Try it on your computer:** `php -S localhost:8091 -t app/public_html`, then open http://localhost:8091.
Self-test: `php app/plugins/synapse_core/tests/selftest.php`

---

<a id="license"></a>

## 📜 License

SynapseMail is **free and open-source software**.

- 🟦 **SynapseMail's own code** (`skins/synapse`, `plugins/synapse_*`, the installer and admin pages,
  `config/config.inc.php`, `editor/`, `docker/`, `whm-plugin/`, `tools/`, the documentation):
  [GNU General Public License v3.0 or later](LICENSE) (`GPL-3.0-or-later`), with an
  [additional permission for plugins and skins](LICENSE-ADDITIONAL-PERMISSION.md).
  ✅ Use it for any purpose, including commercially. ✅ Change it and share your changes under the same licence.
- 🟩 **Roundcube files** keep their licence: GPL-3.0-or-later, with exceptions for skins and plugins. See
  [app/README-ROUNDCUBE.md](app/README-ROUNDCUBE.md).
- 🟨 **Third-party parts** keep their own licences: see [THIRD-PARTY-LICENSES.md](THIRD-PARTY-LICENSES.md), the
  licence texts in [app/licenses/](app/licenses/README.md) and, for minified files, their
  [source](app/licenses/SOURCE.md).
- 📄 Copyright and credits: [COPYRIGHT.md](COPYRIGHT.md), [NOTICE.md](NOTICE.md), [CREDITS.md](CREDITS.md).
- ™️ The names and logos are covered by the [trademark policy](TRADEMARK.md): forks are welcome under their own
  name.
- 🕰️ Releases up to 3.6.0 were published under CC BY-NC-ND 4.0, and copies of them keep that licence. The GPL
  applies from 3.6.1.

---

## 🤝 Contributing and support

- 🐞 Found a bug or have an idea? [Open an issue](../../issues).
- 🔒 Security problem? Do not open a public issue. Follow [SECURITY.md](SECURITY.md).
- 🛠️ Pull requests are welcome. Read [CONTRIBUTING.md](CONTRIBUTING.md) (sign-off under the Developer Certificate
  of Origin) and [GOVERNANCE.md](GOVERNANCE.md).
- ⭐ **Star the repository** to follow new releases and help others find SynapseMail.

---

<div align="center">

<a href="https://synapsecyber.io"><img src="docs/brand/synapsecyber-banner.webp" width="320" alt="SynapseCyber logo"></a>

Made with 💙 by **[SynapseCyber.io](https://synapsecyber.io)** · Developed by **Milad Ahmadipour** · Powered by **Roundcube**

Copyright © 2026 SynapseCyber.io

<sub>Keywords: secure webmail, self-hosted webmail, Roundcube alternative, Roundcube 2FA, webmail two-factor authentication,
TOTP, passcode, cPanel webmail, Plesk webmail, DirectAdmin webmail, mobile webmail, responsive webmail, RTL email,
Persian email client, Arabic email client, PHP webmail, IMAP client, send as, multiple email addresses, SMTP per
identity, email aliases, multiple inboxes, read other mailboxes, light theme webmail, glass design webmail, accessible webmail, reduced
motion, signed updates, one-click webmail update</sub>

</div>
