<div align="center">

<a href="https://synapsecyber.io"><img src="docs/brand/synapsecyber-banner.webp" width="640" alt="SynapseCyber: the team behind SynapseMail"></a>

# SynapseMail

<a id="-self-hosted-webmail-with-two-factor-sign-in-multi-mailbox-access-and-built-in-administration-built-on-roundcube"></a>
<a id="-self-hosted-webmail-with-two-factor-sign-in-multi-mailbox-access-and-search-encrypted-mailbox-backups-and-built-in-administration-built-on-roundcube"></a>

**Open-source, self-hosted webmail for the mail server you already have.**

Built on Roundcube, SynapseMail brings multiple IMAP mailboxes into one inbox, with one search across all of them, and lets you send through each address’s own SMTP server. It adds two-factor sign-in, a mobile-friendly interface that installs as an app, and an admin panel with encrypted app backups, daily encrypted mailbox backups to Backblaze B2, and signed updates for PHP installs. Run it on cPanel, Plesk, DirectAdmin, or Docker.

[![Latest GitHub release](https://img.shields.io/github/v/release/xcodz/SynapseMail?label=release&color=7fb8cc)](https://github.com/xcodz/SynapseMail/releases/latest)
[![PHP 8.1 or newer](https://img.shields.io/badge/PHP-8.1%2B-777bb4)](#requirements)
[![Docker on amd64 and arm64](https://img.shields.io/badge/Docker-amd64%20%7C%20arm64-2496ed)](#docker)
[![GPL-3.0-or-later license](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)
[![Security policy](https://img.shields.io/badge/security-policy-2ea44f)](SECURITY.md)

**[Try the live demo](https://sm-demo.synapsecyber.io) · [Install SynapseMail](#install) · [Download the latest release](https://github.com/xcodz/SynapseMail/releases/latest)**

[Screenshots](#screenshots) · [Security](#security-model) · [What’s new](#new) · [FAQ](#faq)

<img src="docs/screenshots/inbox.webp" alt="SynapseMail webmail inbox in the Cyber design, with a passcode reminder" width="100%">

</div>

<a id="-try-the-live-demo-"></a>
<a id="️-try-the-live-demo-"></a>

<div align="center">

| Demo | Sign in |
|---|---|
| [Webmail](https://sm-demo.synapsecyber.io) | User `demo`, password `demo`, 2FA `123456`, passcode `1234` |
| [Admin panel (read-only)](https://sm-demo.synapsecyber.io/admin/synapsemail-demo) | User `admin`, password `demo`, 2FA `123456` |

The demo uses sample data. It is disconnected from mail servers and sends no mail.

</div>

## 👋 What is SynapseMail?

SynapseMail is a webmail client for hosting providers, businesses, and self-hosters. Roundcube handles IMAP, SMTP, and email processing. SynapseMail adds a unified inbox with search across every inbox and folder, verified Send As, passcode and TOTP sign-in options, encrypted mailbox backups to Backblaze B2, a web installer, and admin controls, and it installs as an app on phones and computers. The default setup uses SQLite, so there is no separate database server to maintain.

> **What 2FA covers.** SynapseMail’s passcode and two-factor authentication apply to SynapseMail web sign-ins when enabled. Mail apps, other webmail, and the hosting panel follow their own sign-in rules. See the [security model](#security-model).

---

<a id="screenshots"></a>

## 📸 Screenshots

| Lumen | Unified inbox |
|:---:|:---:|
| <img src="docs/screenshots/lumen-inbox.webp" alt="SynapseMail Lumen design: light glass inbox in the Blush style" width="100%"> | <img src="docs/screenshots/all-inboxes.webp" alt="SynapseMail unified inbox with messages labeled by receiving address" width="100%"> |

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

**Lumen**

| 🌙 Lumen Dusk: split view | ✍️ Writing in Lumen Lagoon |
|:---:|:---:|
| <img src="docs/screenshots/lumen-reader-dusk.webp" alt="SynapseMail Lumen Dusk: message list and reading pane side by side in dark glass" width="100%"> | <img src="docs/screenshots/lumen-compose-lagoon.webp" alt="SynapseMail Lumen Lagoon: writing a reply in the large compose window" width="100%"> |
| 🧭 **Choose your look** | 🎨 **Settings › Appearance** |
| <img src="docs/screenshots/lumen-chooser.webp" alt="SynapseMail look chooser: pick Lumen or Cyber and see it right away" width="100%"> | <img src="docs/screenshots/lumen-appearance.webp" alt="SynapseMail Appearance settings: design first, then the styles of that design" width="100%"> |

<img src="docs/screenshots/lumen-signin.webp" alt="SynapseMail sign-in page in Lumen Blush, with the colour dots and the Appearance button" width="100%">

<div align="center">

| 📱 Inbox | 📱 Reading | 📱 Two-factor code |
|:---:|:---:|:---:|
| <img src="docs/screenshots/lumen-mobile-inbox.webp" alt="SynapseMail Lumen on a phone: inbox with two-line rows" width="240"> | <img src="docs/screenshots/lumen-mobile-reader.webp" alt="SynapseMail Lumen on a phone: reading a message" width="240"> | <img src="docs/screenshots/lumen-mobile-2fa.webp" alt="SynapseMail Lumen on a phone: the authenticator code step above the keyboard" width="240"> |

</div>

---

<a id="install"></a>
<a id="-install-in-5-minutes"></a>

## 🚀 Install SynapseMail

| Your setup | Start here |
|---|---|
| cPanel, Plesk, DirectAdmin, or another PHP host | [Upload the release ZIP](#shared-hosting) |
| Linux server with Docker on amd64 or arm64 | [Start with Docker Compose](#docker) |
| cPanel & WHM server with SynapseMail already running | [Optional WHM webmail redirect](#whm) |
| Evaluating SynapseMail | [Try the live demo](https://sm-demo.synapsecyber.io) |

<a id="requirements"></a>

### ✅ Requirements

| Needed | Details |
|---|---|
| Mail server | An existing IMAP and SMTP service reachable from the PHP host or Docker container. Keep the mail server hostname and ports handy. |
| Shared hosting | PHP 8.1+ with `pdo_sqlite`, `intl`, `mbstring`, `openssl`, `dom`, `xml`, `json`, `session`, `ctype`, and `filter`. Admin updates also need `sodium` and `zip`, and mailbox backups need `sodium`. `fileinfo` and `gd` are recommended. |
| Docker | Docker and the Compose plugin for the example below. The image includes PHP. |
| Storage | SQLite is the default. Docker keeps configuration and app data in the `/data` volume. |
| HTTPS | Use HTTPS for production. The Docker quick start binds only to the server’s loopback interface. |

Use the signed ZIP under **Assets** on the [latest published release](https://github.com/xcodz/SynapseMail/releases/latest), or use the published Docker image. For an existing installation, start with [Updating](#updating).

<a id="shared-hosting"></a>
<a id="-upload-the-zip-any-php-hosting"></a>

### 📦 Shared PHP hosting

1. From the [latest published release](https://github.com/xcodz/SynapseMail/releases/latest), download the `SynapseMail_v<version>.zip` asset.
2. Create a new folder such as `public_html/mail`, upload the ZIP, and extract it there. On Apache or LiteSpeed, keep the bundled `.htaccess` files, including those in the private folders. Enable **Show Hidden Files** in your hosting file manager to check them.
3. On Apache or LiteSpeed, open your new HTTPS address, for example `https://example.com/mail/`. For nginx-only hosting, first follow the [nginx setup](docs/TROUBLESHOOTING.md#nginx) to set the document root or protect the private folders, then open the configured URL.
4. Copy the ownership code from the installer into `setup.key` in the extracted SynapseMail folder, next to `config/`, `db/`, and `public_html/`. Replace the example code, save the file, and continue in the browser.
5. Complete the environment checks and confirm the IMAP and SMTP settings. If a check fails, use the installer’s help for your panel before proceeding.
6. Create the separate SynapseMail admin account, set up its authenticator, and save the recovery codes and private admin URL. The installer locks itself after setup. Sign in to webmail using your existing mailbox credentials.

[Full ZIP installation instructions](app/INSTALL-SYNAPSEMAIL.txt) · [Installer troubleshooting](docs/TROUBLESHOOTING.md)

<a id="docker"></a>
<a id="-docker-any-linux-server-amd64-and-arm64"></a>

### 🐳 Docker on Linux (amd64 and arm64)

For a new deployment, run these commands from a new folder on the Docker host. The supplied Compose file binds to `127.0.0.1:8080` and stores settings and app data in the named volume.
If a SynapseMail container already exists, follow [Updating](#updating) from its existing deployment directory.

```bash
curl -fsSLO https://raw.githubusercontent.com/xcodz/SynapseMail/main/docker/compose.yaml
docker compose up -d
```

1. Open `http://localhost:8080/` from the Docker host for local setup. For a public deployment, put an [HTTPS reverse proxy](docker/README.md#https) in front of the loopback listener and open the HTTPS address.
2. When the browser shows the ownership code, replace the example below with that code and run the command on the Docker host.

   ```bash
   docker exec synapsemail setup-key SM-XXXX-XXXX-XXXX
   ```

3. Continue through the web installer. Confirm IMAP and SMTP, create the separate admin account with 2FA, and save the admin URL and recovery codes. If the mail server runs on the Docker host, use a hostname the container can reach that matches the server’s TLS certificate. Inside the container, `localhost` refers to the container itself.

The image is built from the signed release ZIP. For updates, retain the same volume and [pull the new image](docker/README.md#updates). See the [Docker guide](docker/README.md) for `docker run`, HTTPS, additional configuration, and backups.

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

<a id="updating"></a>

## 🔄 Updating

Before upgrading an existing installation, save a backup of the app’s configuration and data and review the [release notes](https://github.com/xcodz/SynapseMail/releases) for the target version. App backups cover SynapseMail settings and data. Back up email separately according to your mail server or [mailbox backup setup](docs/MAILBOX-BACKUP.md).

- **Shared hosting, 3.5 and newer:** use **Admin › Updates** to check and install the update or upload the release ZIP. This path verifies the signature and file list before installing. It keeps your settings and data and saves the replaced files for rollback.
- **Manual updates:** follow the [ZIP upgrade instructions](app/INSTALL-SYNAPSEMAIL.txt) for your current version before extracting a release over an existing installation. Your settings and data are kept.
- **Coming from 3.4 or older:** these versions lack **Admin › Updates**. The documented upgrade path is to install 3.5 manually first. If you can’t find that release package, [ask for upgrade guidance](https://github.com/xcodz/SynapseMail/issues) before replacing files on a live install.
- **Docker:** update from the directory with your existing Compose file using `docker compose pull && docker compose up -d`. Keep the same volume and deployment configuration. For `docker run`, follow the [Docker update guide](docker/README.md#updates).

On GitHub, **Watch › Custom › Releases** subscribes you to future release notifications.

---

<a id="whm"></a>

## 🖥️ For WHM servers: send cPanel Webmail to SynapseMail (optional, recommended)

The optional WHM plugin sends cPanel’s Webmail login pages (`2095`/`2096`, `webmail.<domain>`, and `/webmail`) to an existing SynapseMail HTTPS address. It requires root access on a cPanel & WHM 110+ server and is separate from the shared-hosting or Docker installation.

Follow the [WHM plugin installation instructions](whm-plugin/README.md#install-as-root-on-the-whm-server) once SynapseMail sign-in works. Review the [rollback controls](whm-plugin/README.md#commands) before enabling the server-wide redirect.

<img src="docs/screenshots/whm-install.gif" alt="SynapseMail WHM plugin installer in the terminal: address question, progress with checks, summary" width="100%">

**Scope:** cPanel and WHM retain their own logins. Current Webmail sessions and cPanel’s *Check Email* button can still reach cPanel Webmail. IMAP, POP3, and SMTP follow the mail server’s rules. See the [security model](#security-model).

| WHM › Plugins › SynapseMail Webmail | Uninstall confirmation |
|:---:|:---:|
| <img src="docs/screenshots/whm-page.webp" alt="SynapseMail WHM plugin page with redirect status, health checks, and quick actions" width="100%"> | <img src="docs/screenshots/whm-uninstall.webp" alt="SynapseMail WHM plugin confirmation listing what uninstall removes" width="100%"> |

[WHM plugin guide and terminal walkthrough](whm-plugin/README.md)

---

## 🆚 Roundcube vs SynapseMail

This compares the default upstream setup with the features bundled by SynapseMail. Roundcube can be extended through plugins.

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
| 🌐 Fonts and icons bundled | ✅ | ✅ |

---

<a id="security"></a>

## 🛡️ Sign-in security

SynapseMail supports TOTP and an optional passcode for webmail sign-ins. Administrators can require TOTP for all mailbox users.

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
- **Rate limits** for each account and each IP address help limit password guessing.
- **Password change** (cPanel) needs the current password, and every attempt is logged.

<a id="security-model"></a>

### 🔍 Honest security model

| Sign-in method | Who controls authentication | SynapseMail passcode / 2FA applies |
|---|:---:|:---:|
| 🌐 **SynapseMail webmail** | Mail server and SynapseMail | ✅ **when enabled** |
| 📨 Mail apps over **IMAP / POP3** (Outlook, Thunderbird, phone mail apps) | Mail server | Outside SynapseMail’s controls |
| 📤 Sending over **SMTP** | Mail server | Outside SynapseMail’s controls |
| 🧩 **Other webmail** on the same server (for example cPanel’s default Roundcube) | Mail server and that webmail | Outside SynapseMail’s controls |
| 🖥️ The **hosting panel** (cPanel, Plesk, and others) | Hosting panel | Outside SynapseMail’s controls |

**What you can do today:**
- 🔑 Use a **strong, unique password** for every mailbox.
- 🧱 Turn on the protections of your server or panel (for example cPHulk on cPanel, Fail2Ban, or app passwords
  where your mail server supports them).
- 🚫 If you do not use mail apps, ask your host to limit IMAP/POP3/SMTP access, or disable other webmail apps.
- 🖥️ On a WHM server, the [optional WHM plugin](#whm) can redirect cPanel’s Webmail login page to SynapseMail.

**What comes next:** the **server edition** is planned to let administrators make SynapseMail the only webmail on a server
and work toward protecting the other doors too. See the [roadmap](#roadmap).

---

<a id="send-as"></a>

## 📤 Send As: one webmail for all your addresses

Most people have more than one email address: a work address, a shop or project address, a personal address.
With **Send As** you write from **all of them in SynapseMail**. No more switching between apps and accounts.

- 🧙 **Smart setup wizard**: type the address, and SynapseMail **finds the server settings by itself**. It knows the
  popular mail providers and reads the settings that a domain publishes. You can still change every setting.
- 🔢 **Proven with a code**: your mail server sends a 6-digit code to the new address. The code verifies that you can receive mail at the address before adding it.
- 📮 **The right server for every address**: each address sends through **its own SMTP server**. Deliverability still depends on the provider and its SPF, DKIM, and DMARC configuration.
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

| 📥 All your addresses in one inbox | 🔀 Or open one inbox at a time |
|:---:|:---:|
| <img src="docs/screenshots/all-inboxes.webp" alt="SynapseMail All inboxes: mail of every address in one list, labeled with the address it came to, read on its own server" width="100%"> | <img src="docs/screenshots/inbox-menu.webp" alt="SynapseMail mailbox menu: All inboxes, your own mailbox, or one of your Send As addresses" width="100%"> |

Use a compatible SMTP server that allows the supported sign-in method. Some providers require an app password. 📖 [Send As setup and provider requirements](docs/SEND_AS.md)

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
- ⬆️ **Updates on PHP installs**: install a new version from the admin panel, or upload the release ZIP. Only releases signed by
  SynapseCyber are accepted, every file is checked, your settings and data are kept, and the replaced files
  are saved first
- 📊 **Deliverability score**: MX, PTR, SPF, DKIM, DMARC, TLS and blacklist checks for your domains
- 💾 **Encrypted app backup and restore** for settings and application data
- ☁️ **Mailbox backups to Backblaze B2 (3.7)**: scheduled encrypted backups with a separate recovery key. See the [mailbox backup guide](docs/MAILBOX-BACKUP.md) for coverage, limits, and restore options.
- 📜 **Logs** for sign-ins and admin actions

---

<a id="new"></a>

## ✨ New in 3.7: one inbox, real search, and mailbox backups

- **Unified inbox and search:** improved message previews and navigation across inboxes, cross-inbox search, filters, and saved views.
- **Encrypted mailbox backups to Backblaze B2:** scheduled backups and restores with a recovery kit. See the [mailbox backup guide](docs/MAILBOX-BACKUP.md) for requirements and limits.
- **Installable web app:** add it to your home screen or desktop, with an offline page and new-mail notifications while the app is open.
- **Accessibility:** improved text contrast, keyboard navigation, and mobile zoom.

[Full 3.7.0 changelog and known limits](CHANGELOG.md#370) · [Earlier release highlights](#release-history)

---

<a id="faq"></a>

## ❓ FAQ

**Is SynapseMail a Roundcube skin or theme?**

No. It is a webmail distribution built on Roundcube 1.7.7: Roundcube's core, unchanged, plus SynapseMail's own
interface, security features (passcode, 2FA, lockouts, device trust), web installer, admin panel, signed updates and
editor, released and supported as one product.

**Does it work with cPanel webmail?**

Yes. Use the [shared-hosting installation](#shared-hosting) to connect to your cPanel mail server. To redirect cPanel’s own Webmail login, see the optional [WHM plugin](#whm).

**Does 2FA also protect IMAP and SMTP?**

They apply to SynapseMail webmail sign-ins. Mail apps and other webmail use their own authentication. See the [security model](#security-model).

**Does it work on phones?**

Yes. It has its own phone and tablet layouts, including the passcode and 2FA screens.

**Does it support right-to-left languages?**

Partly. Persian and Arabic translations are included (still drafts), and the editor lets one email mix LTR and RTL
paragraphs. A fully mirrored right-to-left layout is planned.

**Is it free?**

Yes. SynapseMail is free and open-source software under GPL-3.0-or-later: you may use it for any purpose, including
commercially, change it and share your changes. See [License](#license).

**Can I send from my other email addresses?**

Yes. Settings › Send As can add addresses with a compatible SMTP server. The wizard finds the settings, a code proves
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

<a id="-already-here"></a>

For features available today, see [What is SynapseMail?](#-what-is-synapsemail) and the [latest published release](https://github.com/xcodz/SynapseMail/releases/latest).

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

Have an idea or a need? [Open an issue](https://github.com/xcodz/SynapseMail/issues) and tell us.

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

- 🐞 Found a bug or have an idea? [Open an issue](https://github.com/xcodz/SynapseMail/issues).
- 🔒 Security problem? Do not open a public issue. Follow [SECURITY.md](SECURITY.md).
- 🛠️ Pull requests are welcome. Read [CONTRIBUTING.md](CONTRIBUTING.md) (sign-off under the Developer Certificate
  of Origin) and [GOVERNANCE.md](GOVERNANCE.md).
- ⭐ **Star the repository** to follow new releases and help others find SynapseMail.

---

## Release history

The [changelog](CHANGELOG.md) covers each version, and [GitHub Releases](https://github.com/xcodz/SynapseMail/releases) lists the published packages.

<details>
<summary>Earlier release highlights</summary>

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
- ♻️ **Reinstall without losing secrets.** Follow the [locked installer recovery guidance](docs/TROUBLESHOOTING.md#the-installer) to preserve existing encryption keys.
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

[See the Lumen and Cyber screenshots](#screenshots)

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

</details>

---

<div align="center">

<a href="https://synapsecyber.io"><img src="docs/brand/synapsecyber-banner.webp" width="320" alt="SynapseCyber logo"></a>

Made with 💙 by **[SynapseCyber.io](https://synapsecyber.io)** · Developed by **Milad Ahmadipour** · Powered by **Roundcube**

Copyright © 2026 SynapseCyber.io

</div>
