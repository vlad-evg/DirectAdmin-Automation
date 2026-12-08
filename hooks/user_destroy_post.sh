#!/bin/sh
# DirectAdmin event user_destroy_post (run as root): starts a run for this user in the background and returns at once,
# so DirectAdmin's own action is never held up or failed by the plugin.
U="$username"
case "$U" in ''|*[!a-z0-9]*) exit 0 ;; esac
setsid /usr/local/bin/php -n /usr/local/directadmin/plugins/sslplugin/bin/scheduler.php --gone="$U" </dev/null >/dev/null 2>&1 &
exit 0
