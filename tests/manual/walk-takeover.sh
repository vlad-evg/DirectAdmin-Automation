#!/bin/bash
# Manual check, run on the DirectAdmin dev server: one certificate page of USER, optionally pressing one of its buttons.
#   walk-takeover.sh USER RECORD [install|elsewhere|here|claim]
# "claim" is the answer after a server move, given on the list. To get a certificate replaced somewhere else:
#   sudo runuser -u USER -- /usr/local/bin/php -n tests/manual/dev-outside-reissue.php PLUGIN_DIR RECORD [KEYFILE]
set -uo pipefail
U="$1"; ID="$2"; DO="${3:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
B=https://127.0.0.1:2222; P="$B/CMD_PLUGINS/sslplugin/index.html"
txt() { sed -e 's/<style[^>]*>.*<\/style>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1; }
notice() { grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }
field() { tr -d '\n' < "$O" | grep -o "name=\"sp_form\" value=\"[0-9a-f]\{64\}\">[^<]*<input type=\"hidden\" name=\"do\" value=\"$1\"" | grep -o '[0-9a-f]\{64\}' | head -1; }
PW=$(sudo awk -v u="$U" '$1==u{print $2}' /root/test-accounts.txt)
curl -sk -c "$J" -o /dev/null --data-urlencode "username=$U" --data-urlencode "password=$PW" -d referer=/ "$B/CMD_LOGIN"

if [ "$DO" = "claim" ]; then
    curl -sk -b "$J" -c "$J" -o "$O" -w 'list %{http_code} ' "$P"; notice
    echo "list says: $(sed -e 's/<style[^>]*>.*<\/style>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '[^.]*another server[^.]*\.' | head -2 | tr '\n' ' ')"
    F=$(field claim); echo "claim button: $([ -n "$F" ] && echo yes || echo NO)"
    curl -sk -b "$J" -c "$J" -o "$O" -w 'view while moved %{http_code} ' "$P?page=view&id=$ID"; notice
    curl -sk -b "$J" -c "$J" -o "$O" -w 'claim %{http_code} ' --data-urlencode "sp_form=$F" -d do=claim "$P"; notice
    exit 0
fi
curl -sk -b "$J" -c "$J" -o "$O" -w 'view %{http_code} ' "$P?page=view&id=$ID"; txt 320; echo
echo "status: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | head -1)"
echo "notices: $(notice)"
echo "buttons: $(grep -o 'name="do" value="[a-z]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ') links: $(grep -o 'page=reissue' "$O" | sort -u | tr '\n' ' ') cards: $(grep -o 'sp-subtitle">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
if [ -n "$DO" ]; then
    curl -sk -b "$J" -c "$J" -o "$O" -m 120 -w "$DO %{http_code} " --data-urlencode "sp_form=$(field "$DO")" -d "do=$DO" "$P?page=view&id=$ID"; notice; txt 260; echo
    echo "status: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | head -1)"
fi
