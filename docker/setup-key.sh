#!/bin/sh
# Writes the installer's ownership code into /data/setup.key:
#   docker exec synapsemail setup-key SM-XXXX-XXXX-XXXX
# Copyright (c) 2026 SynapseCyber.io. SPDX-License-Identifier: GPL-3.0-or-later
set -eu
code=$(printf '%s' "${1:-}" | tr '[:lower:]' '[:upper:]')
if ! printf '%s' "$code" | grep -Eqx 'SM-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}' || [ "$code" = SM-XXXX-XXXX-XXXX ]; then
  echo "usage: setup-key SM-XXXX-XXXX-XXXX (the code shown on the installer page)" >&2
  exit 2
fi
if [ -e /data/config/installed.lock ] || [ -e /data/config/synapse.inc.php ]; then
  echo "SynapseMail is already installed: no setup key needed." >&2
  exit 1
fi
# written next to it and renamed: a link in its place is replaced, never followed
tmp=$(mktemp /data/.setup.key.XXXXXX)
printf '%s\n' "$code" > "$tmp"
chmod 644 "$tmp"
mv -f "$tmp" /data/setup.key
echo "setup.key saved. Click CONTINUE on the installer page."
