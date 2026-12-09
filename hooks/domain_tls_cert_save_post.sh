#!/bin/sh
# DirectAdmin event domain_tls_cert_save_post (run as root): a certificate was saved for one slot (by the plugin,
# by DirectAdmin's own ACME or by hand). Starts a run for this user that compares that slot's certificate with the
# plugin's at once (otherwise that happens once a day), in the background, so DirectAdmin's own action is never
# held up or failed by the plugin.
U="$username"
case "$U" in ''|*[!a-z0-9]*) exit 0 ;; esac
[ -d /home/"$U"/.sslplugin ] || exit 0
SLOT=$(printf '%s' "$cert_id" | tr 'A-Z' 'a-z')
case "$SLOT" in ''|*[!a-z0-9.-]*) SLOT="" ;; esac
setsid /usr/local/bin/php -n /usr/local/directadmin/plugins/sslplugin/bin/scheduler.php --only="$U" ${SLOT:+--look="$SLOT"} --delay=60 </dev/null >/dev/null 2>&1 &
exit 0
