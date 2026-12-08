#!/bin/bash
# Manual check, run on the DirectAdmin dev server (sudo for the test passwords): adds a token and places the order
# through the real user page, as a browser would.
#   [PROOF=dns] [MORE="www.example.tld"] [STOP=1] [RECORD=id] walk-enroll.sh USER DOMAIN < token
# The token is never printed. Test passwords come from /root/test-accounts.txt ("user password ...").
set -uo pipefail
U="$1"; DOMAIN="$2"; TOK="$(cat)"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
B=https://127.0.0.1:2222; P="$B/CMD_PLUGINS/sslplugin/index.html"
txt() { sed -e 's/<style[^>]*>.*<\/style>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1 | sed "s/$TOK/<token>/g"; }
field() { grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }
PW=$(sudo awk -v u="$U" '$1==u{print $2}' /root/test-accounts.txt)
curl -sk -c "$J" -o /dev/null --data-urlencode "username=$U" --data-urlencode "password=$PW" -d referer=/ "$B/CMD_LOGIN"

ID="${RECORD:-}"
if [ -z "$ID" ]; then
  curl -sk -b "$J" -c "$J" -o "$O" "$P?page=add"
  curl -sk -b "$J" -c "$J" -o "$O" -w 'add %{http_code}\n' --data-urlencode "sp_form=$(field)" --data-urlencode "token=$TOK" "$P?page=add"
  ID=$(grep -o 'page=configure&amp;id=[0-9a-f]\{16\}' "$O" | head -1 | grep -o '[0-9a-f]\{16\}$')
  echo "record $ID (Continue leads to configure: $([ -n "$ID" ] && echo yes || echo NO))"
  [ -z "$ID" ] && { sed -e 's/<style[^>]*>.*<\/style>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Paste your token.\{0,300\}' | sed "s/$TOK/<token>/g"; exit 1; }
fi

echo "== configure (form)"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=configure&id=$ID"; txt 330; echo
echo "   domains offered: $(grep -o 'name="domain" value="[^"]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ')"
echo "   extra names offered: $(grep -o 'name="more\[\]" value="[^"]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ')"
MORE_ARGS=(); for m in ${MORE:-}; do MORE_ARGS+=(--data-urlencode "more[]=$m"); done
F=$(field)
echo "== configure (send)"; curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w '%{http_code} %{time_total}s ' --data-urlencode "sp_form=$F" --data-urlencode "domain=$DOMAIN" -d proof="${PROOF:-auto}" -d first_name=Test -d last_name=Sandbox --data-urlencode "email=test@ggssl.com" --data-urlencode "phone=+37100000000" -d key_type="${KEYTYPE:-rsa-2048}" "${MORE_ARGS[@]}" "$P?page=configure&id=$ID"; txt 700; echo; grep -o 'class="sp-error"[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'
[ -n "${STOP:-}" ] && { echo "RECORD=$ID"; exit 0; }
echo "== view"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=view&id=$ID"; txt 420; echo
echo "== proof"; grep -o 'class="sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; grep -o 'http://[^<]*pki-validation/[^<]*' "$O" | head -2
echo "== check"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$(grep -B3 'value="check"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)" -d do=check "$P?page=view&id=$ID"; grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo
echo "== list"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P"; sed -e 's/<style[^>]*>.*<\/style>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Domain Status.\{0,200\}'
echo "RECORD=$ID"
