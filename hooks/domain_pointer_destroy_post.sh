#!/bin/sh
# DirectAdmin event domain_pointer_destroy_post (run as root): a domain pointer was removed: its certificate record is looked at again.
# Starts a run for this user in the background and returns at once, so DirectAdmin's own action is never held up
# or failed by the plugin.
U="$username"
case "$U" in ''|*[!a-z0-9]*) exit 0 ;; esac
[ -d /home/"$U"/.sslplugin ] || exit 0
setsid /usr/local/bin/php -n /usr/local/directadmin/plugins/sslplugin/bin/scheduler.php --only="$U" --sites --delay=10 </dev/null >/dev/null 2>&1 &
exit 0
