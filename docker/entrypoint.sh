#!/bin/bash
# SynapseMail container start: prepares /data, the reverse proxy settings and the database schema, then runs Apache.
# Copyright (c) 2026 SynapseCyber.io. SPDX-License-Identifier: GPL-3.0-or-later
set -euo pipefail

APP=/var/www/synapsemail
DIST=/usr/local/share/synapsemail
D=/data
V=$(cat "$DIST/VERSION")

# This script runs as root on data the web server (www-data) can write: it never follows a link there.
# /data itself belongs to root, so www-data cannot put links next to config/, db/, logs/, temp/ or setup.key.
chown -h root:root "$D"
chmod 755 "$D"
for d in config db logs temp; do
  if [[ -L $D/$d || ( -e $D/$d && ! -d $D/$d ) ]]; then
    echo "synapsemail: $D/$d is not a folder (a link or a file): refusing to start. Check the volume." >&2
    exit 1
  fi
  mkdir -p "$D/$d"
done
[[ -L $D/setup.key ]] && rm -f "$D/setup.key"
# shipped config files come from the image on every start (an image update updates them); a link in their place is
# replaced, not followed. Per-install files (synapse.inc.php, config.local.inc.php, installed.lock, ADMIN-URL.txt)
# are never touched.
cp -a --remove-destination "$DIST/config/." "$D/config/"
chown -h www-data:www-data "$D/config" "$D/db" "$D/logs" "$D/temp"
chmod 750 "$D/config" "$D/db" "$D/logs" "$D/temp"
chown -R -h www-data:www-data "$D/db" "$D/logs" "$D/temp"
find "$D/config" -mindepth 1 -maxdepth 1 ! -type l ! -name '.htaccess' ! -name 'config.inc.php' ! -name 'defaults.inc.php' \
  ! -name 'mimetypes.php' ! -name 'config.inc.php.sample' -exec chown -h www-data:www-data {} +

# extra plugins (CORE-019): each folder in /data/plugins is linked into the app, never over a shipped plugin. The folder
# belongs to root, so the web server cannot add plugin code; turn a plugin on with synapse_plugins_extra in
# config/synapse.inc.php.
if [[ -L $D/plugins || ( -e $D/plugins && ! -d $D/plugins ) ]]; then
  echo "synapsemail: $D/plugins is not a folder (a link or a file): refusing to start. Check the volume." >&2
  exit 1
fi
mkdir -p "$D/plugins"
chown root:root "$D/plugins"
chmod 755 "$D/plugins"
# everything inside too: plugin code the web server could change would be code it could run
find "$D/plugins" -mindepth 1 ! -type l -exec chown root:root {} + -exec chmod go-w {} +
for p in "$D"/plugins/*/; do
  [[ -d $p && ! -L ${p%/} ]] || continue
  name=$(basename "$p")
  [[ $name =~ ^[a-z0-9_]{1,64}$ ]] || { echo "synapsemail: ignoring plugin folder with an unusual name: $name" >&2; continue; }
  if [[ -e $APP/plugins/$name && ! -L $APP/plugins/$name ]]; then
    echo "synapsemail: $name is a shipped plugin: the copy in $D/plugins is ignored" >&2
    continue
  fi
  ln -sfn "$D/plugins/$name" "$APP/plugins/$name" || echo "synapsemail: could not add plugin $name (read-only app folder?)" >&2
done

installed=0
[[ -e $D/config/installed.lock || -e $D/config/synapse.inc.php ]] && installed=1

# Reverse proxy: trust X-Forwarded-For / X-Forwarded-Proto only from these addresses, then drop the headers,
# so PHP sees the real client address and HTTPS, and clients cannot set them.
# "gateway" (the default) is the container's default gateway: a proxy on the Docker host reaches a published port
# from there. Other private addresses are not trusted unless listed.
proxies=${SYNAPSEMAIL_TRUSTED_PROXIES:-}
if [[ " $proxies " == *" gateway "* ]]; then
  g=$(awk '$2 == "00000000" { print $3; exit }' /proc/net/route)
  gw=""
  [[ $g =~ ^[0-9A-Fa-f]{8}$ ]] && gw=$(printf '%d.%d.%d.%d' "0x${g:6:2}" "0x${g:4:2}" "0x${g:2:2}" "0x${g:0:2}")
  proxies=$(echo " $proxies " | sed "s/ gateway / $gw /g" | xargs)
  echo "synapsemail: trusted reverse proxy: ${proxies:-none}"
fi
conf=/etc/apache2/conf-enabled/synapsemail-proxy.conf
{
  echo "# written by synapsemail-entrypoint from SYNAPSEMAIL_TRUSTED_PROXIES"
  if [[ -n $proxies && $proxies != none ]]; then
    expr=""
    for p in $proxies; do
      [[ $p =~ ^[0-9A-Fa-f:.]+(/[0-9]{1,3})?$ ]] || { echo "synapsemail: SYNAPSEMAIL_TRUSTED_PROXIES: not an address or range: $p" >&2; exit 1; }
      expr+="${expr:+ || }%{CONN_REMOTE_ADDR} -ipmatch '$p'"
    done
    echo "RemoteIPHeader X-Forwarded-For"
    echo "RemoteIPInternalProxy $proxies"
    echo "SetEnvIfExpr \"%{req_novary:X-Forwarded-Proto} == 'https' && ($expr)\" HTTPS=on"
  fi
  for h in X-Forwarded-For X-Forwarded-Proto X-Forwarded-Port X-Forwarded-Host X-Real-IP; do
    echo "RequestHeader unset $h"
  done
} >"$conf"

if [[ $installed == 1 ]]; then
  # the installer code is not needed any more
  rm -f "$D/setup.key"
  # database schema of the bundled Roundcube (no-op when nothing changed)
  if [[ -f $D/db/synapsemail.db ]]; then
    runuser -u www-data -- php "$APP/bin/updatedb.sh" --package=roundcube --dir="$APP/SQL" \
      || echo "synapsemail: database schema update failed (see above)" >&2
    # SynapseMail's own tables (CORE-001); webmail would also run this on its first request
    runuser -u www-data -- php "$APP/plugins/synapse_core/bin/schema.php" \
      || echo "synapsemail: SynapseMail schema migration failed (see above and Admin > Overview)" >&2
  fi
  echo "synapsemail: SynapseMail $V is installed. Data folder: /data"
else
  echo "synapsemail: SynapseMail $V is not installed yet."
  echo "synapsemail: open the site in a browser; the installer shows a code SM-XXXX-XXXX-XXXX. Save it with:"
  echo "synapsemail:   docker exec <container> setup-key SM-XXXX-XXXX-XXXX"
  # the installer cannot delete setup.key here (it is a link in the read-only app folder): remove it once installed
  ( until [[ -e $D/config/installed.lock ]]; do sleep 3; done; rm -f "$D/setup.key" ) &
fi

exec "$@"
