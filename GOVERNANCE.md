# SynapseMail governance

Status: proposed. This describes how the project is run today and how that can grow.

## Roles

- **Project lead.** Milad Ahmadipour, the creator of SynapseMail, published by SynapseCyber. The project lead sets
  the direction, decides when consensus is not reached, approves releases and holds the release signing key.
- **Maintainers.** People with merge rights. Today the project lead is the only maintainer. Contributors who make
  regular, high-quality contributions may be invited to become maintainers.
- **Contributors.** Anyone who opens an issue, reviews a change, improves documentation or translations, or
  submits code under `CONTRIBUTING.md`.

Project leadership and maintainership are roles in the project. They are separate from copyright ownership: each
contributor keeps the copyright in their own contributions (see `COPYRIGHT.md`).

## How decisions are made

- Day-to-day changes are decided in pull requests by maintainer review.
- Larger changes (new features, new dependencies, changes to security design, installation or update mechanisms)
  start as an issue, so users and contributors can comment before work begins.
- Maintainers aim for consensus. When there is none, the project lead decides and explains the decision in the
  issue.
- Changes to the licence, this governance document or the trademark policy are decided by the project lead and
  announced in the release notes.

## Releases

- Releases are built from a clean snapshot of a tagged commit, checked, and signed with the SynapseMail release key.
  Installs only accept updates signed with that key.
- Only maintainers publish releases. Release notes list user-visible changes. Security fixes name the affected area
  without exploit details.

## Security

Vulnerabilities are handled privately as described in `SECURITY.md` and published with the fixed release.

## Community and Enterprise

SynapseMail Community is the open-source product in this repository. It is complete on its own and is licensed
under GPL-3.0-or-later.

SynapseCyber may also offer commercial products and services around SynapseMail, such as support, hosted services
and separately developed add-ons. The project follows these rules:

- Features that are in the Community edition are not removed from it to sell them elsewhere.
- Functionality that Roundcube provides under its licence stays available in Community.
- Commercial add-ons are developed separately. They do not copy GPL-licensed code into non-GPL code.
- Code contributed to this repository stays available under GPL-3.0-or-later.

## Changes to this document

Proposals to change this document are welcome as issues or pull requests.
