# Security policy

## Reporting a vulnerability

Please report vulnerabilities privately through GitHub: **Security › Report a vulnerability** on this repository.
Do not open a public issue. Include the version (shown in the footer and the admin panel), steps to reproduce,
and the impact. We aim to confirm within 7 days.

Vulnerabilities in Roundcube itself belong upstream: https://roundcube.net/support/. Please also tell us, so we
can ship the fixed core.

## Supported versions

Only the latest 3.x release receives fixes. New versions are published on GitHub Releases
(https://github.com/xcodz/SynapseMail/releases).

## Security design

- **Sign-in:**
  - The mailbox password is checked by the mail server (IMAP). SynapseMail never stores it, except encrypted in
    the session, as Roundcube does.
  - Optional second steps: a numeric passcode and TOTP 2FA. TOTP secrets and stored mailbox passwords are
    encrypted with AES-256-GCM under the install's key ring (`config/synapse.inc.php`, rotatable in
    Admin > Security), each bound to its owner. Recovery codes are stored as bcrypt hashes. A TOTP code is
    accepted only once.
  - PIN and 2FA protect webmail access only. IMAP/SMTP clients are not affected.
- **Signed releases:** updates, the release list and the Docker build accept only files signed with the
  SynapseCyber release key. The release list names its type and an expiry, and an install refuses a list older than
  one it has already seen. When the signing key changes, both keys are accepted for at least one release, so installs
  that update in between keep working.
- **Rate limits:** sign-in, passcode, 2FA, password change and admin sign-in, per account and per IP. Counters
  are stored as hashes, never as plain addresses or IPs.
- **Password change:** cPanel UAPI over HTTPS on port 2096 with certificate verification, signed in as the
  mailbox itself. No API tokens are stored. The current password is required, the session ID is renewed after
  a change, and each attempt is logged.
- **Admin panel:**
  - reachable only at a private address (`/admin/<key>`, about 79 random bits); other paths answer 404,
    and the key can be replaced at any time
  - a separate account with mandatory 2FA
  - its own session (SameSite=Strict, 15-minute idle timeout)
  - CSRF tokens on every change
  - every action logged to `logs/synapse_security.log`
  - restoring a backup also needs a fresh authenticator code
- **Headers:**
  - Content-Security-Policy limited to this origin (the core still needs `unsafe-inline`/`unsafe-eval` for
    scripts), `frame-ancestors 'self'`
  - `nosniff`, `Referrer-Policy`, `Permissions-Policy`, `Cross-Origin-Opener-Policy`
  - no third-party requests
  - HSTS is left to the hosting (cPanel/AutoSSL), because it applies to the whole domain
- **Installer:** requires proof of hosting-account ownership (`setup.key`) and locks itself permanently.
  `config/`, `db/`, `logs/` and `temp/` are blocked from the web, and the installer checks this.
- **Backups:** AES-256-GCM with a random key per backup that is shown once and never stored on the server.
- **Updates:** the release manifest and every release zip are signed with Ed25519 (the zip carries a signed list
  with the SHA-256 of every file). The public key is built into the app; the private key never leaves the release
  machine. The admin panel installs a zip only when the signature is valid, the version is newer, every file
  matches and nothing else is in the zip; it never writes config secrets, the database, logs or temp files, and
  it saves the files it replaces first. Installing asks for the admin's authenticator code.
- **Other inboxes:** IMAP over TLS on port 993 only, certificate checked, private networks blocked, the
  connection pinned to the checked IP. Passwords are stored encrypted (AES-256-GCM) like Send As.
- **Logs:** no passwords, codes or message content are logged. Releases contain no debug logging.
- **Releases:** every build is checked for per-install files (config, database, logs) and secret-looking content
  before it is packaged.
