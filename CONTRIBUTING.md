# Contributing to SynapseMail

Thank you for helping. SynapseMail is a self-hosted webmail platform built on Roundcube Webmail. This file explains
how to propose changes and under which licence they are accepted.

## Licence of contributions

SynapseMail is licensed under GPL-3.0-or-later, with the additional permission for plugins and skins in
`LICENSE-ADDITIONAL-PERMISSION.md`. By submitting a contribution, you license it under the GNU General Public
License version 3 or (at your option) any later version, together with that additional permission, to everyone who
receives SynapseMail ("inbound equals outbound"). You keep the copyright in your contribution. There is no copyright
assignment and no contributor licence agreement.

Because contributions are licensed this way and nobody receives broader rights, code contributed to SynapseMail
can only be distributed under GPL-3.0-or-later (with the additional permission), also by the project itself.

### Developer Certificate of Origin

Every commit must carry a `Signed-off-by` line with your real name and an address you can be reached at (a GitHub
no-reply address is fine):

    Signed-off-by: Your Name <you@example.com>

`git commit -s` adds it. The sign-off certifies the Developer Certificate of Origin 1.1
(https://developercertificate.org/): that you wrote the change, or otherwise have the right to submit it under the
project's licence, and that you understand the contribution is public.

Do not submit code you copied from somewhere else unless its licence is compatible with GPL-3.0-or-later and you
say where it came from in the pull request. Do not submit code your employer owns unless it allows you to.

## Where changes go

- Changes to Roundcube's own files (`app/program`, `app/skins/elastic`, Roundcube's bundled plugins, `app/vendor`)
  belong upstream at https://github.com/roundcube/roundcubemail. SynapseMail keeps Roundcube unmodified apart
  from the few files listed in `THIRD-PARTY-LICENSES.md`, so that core updates stay simple.
- SynapseMail's own code lives in `app/plugins/synapse_*`, `app/skins/synapse`, `app/public_html/install.php`,
  `app/public_html/admin.php`, `app/config/config.inc.php`, `editor/`, `docker/`, `whm-plugin/`, `tools/` and
  `docs/`.

## Workflow

1. For anything larger than a small fix, open an issue first and describe the problem and the proposed change.
2. Fork the repository and create a branch from `main`.
3. Keep each pull request to one topic. Do not mix refactoring with behaviour changes.
4. Add or update tests in `app/plugins/synapse_core/tests/selftest.php` when you change behaviour.
5. Run the checks below and paste their result in the pull request.
6. Update `CHANGELOG.md` and the documentation when users or admins will notice the change.

## Checks

    bash tools/ci-check.sh             # PHP lint, JavaScript syntax, self test
    bash tools/test-release-build.sh   # packaging tests (needs zip and PHP)

The self test needs PHP 8.1 or newer with the extensions listed in `README.md`. CI runs the same checks on every
pull request.

## Code style

- Follow the style of the surrounding code. PHP files follow Roundcube's conventions.
- New SynapseMail source files start with the standard header:

      SynapseMail
      Copyright (c) <year> <copyright holder>
      SPDX-License-Identifier: GPL-3.0-or-later

  in the comment syntax of the file type. Contributors may add their own copyright line.
- No new runtime dependency without discussion in an issue first. A new dependency needs a licence compatible with
  GPL-3.0-or-later and an entry in `THIRD-PARTY-LICENSES.md`.
- User-visible text goes into the localization files (`localization/en_US.inc`), not into templates or code.

## Review

- A maintainer reviews every pull request. Expect questions; they are part of the process.
- Security-relevant changes (sign-in, sessions, keys, updates, the installer, the admin panel) need a second look
  and tests.
- A pull request is merged when the checks pass, the review is resolved and the change fits the project's scope
  (see `GOVERNANCE.md`).

## Security issues

Do not report vulnerabilities in public issues or pull requests. Follow `SECURITY.md`.

## Credit

Contributors are credited in the git history and, for notable contributions, in `CREDITS.md` and the release
notes.

## Code of conduct

Be respectful and constructive. Harassment and personal attacks are not accepted in issues, pull requests or any
other project space.
