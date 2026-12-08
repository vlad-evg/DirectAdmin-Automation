#!/bin/bash
# dasession.sh USER [PATH] [POSTDATA]  (runs ON the DA dev server) - logs a test user in with the password from
# /root/test-accounts.txt and requests a plugin page, the way a browser does. Prints the page body.
U="$1"; P="${2:-/CMD_PLUGINS/sslplugin/index.html}"; D="${3:-}"
J=/tmp/dasess-$U.jar
PW=$(sudo awk -v u="$U" '$1==u{print $2}' /root/test-accounts.txt)
[ -s "$J" ] && curl -sk -b "$J" -o /dev/null -w '%{http_code}' https://127.0.0.1:2222/CMD_API_SHOW_USER_CONFIG | grep -q 200 || \
  curl -sk -c "$J" -o /dev/null --data-urlencode "username=$U" --data-urlencode "password=$PW" -d referer=/ https://127.0.0.1:2222/CMD_LOGIN
if [ -n "$D" ]; then curl -sk -b "$J" -c "$J" --data "$D" "https://127.0.0.1:2222$P"; else curl -sk -b "$J" -c "$J" "https://127.0.0.1:2222$P"; fi
