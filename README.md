# Unified DirectAdmin plugin (working name: sslplugin)

One DirectAdmin plugin for TheSSLStore and GoGetSSL certificate tokens, talking only to the GGS Gateway.
Plan and tracker: see the "Unified DirectAdmin plugin" plan document and tracker sheet.
Guides: [administrator](docs/admin-guide.md), [user](docs/user-guide.md); changes: [release_notes.txt](release_notes.txt).

## Layout

- `plugin.conf`, `user/`, `admin/`, `hooks/`, `scripts/` - the DirectAdmin plugin itself.
  `user/index.html` runs as the logged-in user, `admin/index.html` as root (`admin_run_as=root`).
  `reseller/index.html` runs as the reseller and shows `data/resellers/<reseller>.json`, which the scheduler writes for
  each reseller (its own account + the accounts it created, owned by that reseller, 0600). Read only.
  `user/index.raw` sends certificate files (the Download card posts there): DirectAdmin puts no frame around a
  `.raw` file and takes the HTTP headers from its output. Both user files share `lib/DirectAdmin/UserPage.php`.
  Evolution shows plugin pages in a same-origin iframe of `/CMD_PLUGINS/sslplugin/...`, so relative links work.
  Pages read their request from the environment (`QUERY_STRING`, `POST`) and **never read standard input**
  (DirectAdmin keeps it open: a read waits forever).
- `lib/DirectAdmin/` - the DirectAdmin adapter (domains, installed certificates, keys, DNS proof, admin pages).
- `bin/scheduler.php` (root, `/etc/cron.d/sslplugin`, every ten minutes) runs `bin/job.php` as each user that
  has `~/.sslplugin`, with a login key from `directadmin api-url`; it keeps `data/index.json` for the admin page.
  It also hands the job the e-mail address of the user's creator (reseller or admin, `creator=` in user.conf):
  alert mails are sent from that address (user@hostname is often no mailbox; the hostname may be short).
- `core/` - the **shared core**, the same code the cPanel and Plesk plugins run. It is NOT in this repository:
  `tools/build.sh` copies it from the cPanel plugin's repository at the commit named in `core.lock` and puts
  `lib/DirectAdmin` into `core/src/DirectAdmin`.

## Websites

Every website is one certificate slot in DirectAdmin's TLS settings (`cert id` = the website's name), held by the
domain it belongs to (`lib/DirectAdmin/Domains.php`):

- domains (main and addon): folder `domains/<d>/public_html`, www included;
- subdomains: their own folder as DirectAdmin lists it (`CMD_SUBDOMAIN`), no www vhost (a www name a CA adds on its
  own counts as the subdomain's);
- domain pointers, alias: the domain's folder, www included;
- domain pointers, redirect: no folder (every address redirects), so they are proven with a DNS record.

Subdomains of pointers (shop.pointer.tld) are not offered.

Mail: `mail.<domain>` of main and addon domains is offered as an extra name on multi-name orders (`Domains::extraNames`),
always proven by DNS (no website answers there). Nothing extra is installed for it: DirectAdmin's mail server picks
its certificate by name (`mail_sni=1`, `/etc/virtual/snidomains` lists every name of the domain's certificate).
ftp/pop/smtp names are not offered.

Server certificate (the host name: panel on :2222, mail and FTP servers; `lib/DirectAdmin/Hostname.php`): the
administrator page's "Order it from my account" writes `data/hostname.json` (`{"user","name"}`, 0644) and gives
`/var/www/html/.well-known/pki-validation` (the default website answers the host name) to that administrator
account. That account then sees the host name among its websites at user level (type `server_hostname`) and the
usual flow runs as that account. Install: `PUT /api/server-tls/files` (`{certificate: leaf+chain, key}`, dry run
first); DirectAdmin's ACME for the host name is switched off (`/api/server-tls/acme-config`). Hand-back switches
ACME on and calls `/api/server-tls/obtain` only when an ACME provider was chosen before; otherwise the certificate
stays. The scheduler keeps the setting in step (host name changed, account removed) and the folder's owner.

## How certificates reach the website

The certificate goes in through DirectAdmin's own TLS API (`PUT /api/domain-tls/domains/{domain}/certs/{slot}/files`,
checked with `?dry-run` first) with `?update-acme-skiplist=true`, so DirectAdmin's built-in Let's Encrypt
leaves the slot alone. DirectAdmin keeps no private keys of its own: the plugin keeps them in `~/.sslplugin/keys`.

The plugin remembers which slots it put on the skip list (`~/.sslplugin/da-skipped.json`, with the fingerprint it
installed). After every run, a slot no live certificate of the plugin needs any more (order ended, renewal went to
other websites) goes back to DirectAdmin's own certificates (skip entry removed, `provision-certs`), as long as the
plugin's certificate is still the one there (`Handover.php`). When anything saves a certificate on a slot,
`hooks/domain_tls_cert_save_post.sh` makes the next run compare it with the plugin's at once (otherwise daily), so a
certificate DirectAdmin replaced while the order is live is put back within minutes.

## Security model (reviewed 2026-12-09, DA-17)

- Certificate work runs as the user only: the user pages (refuse root), and `bin/job.php` started by root with
  `runuser`. Keys and the store live in `~/.sslplugin` (0700 / 0600). Root does no certificate work and opens nothing
  in a home folder; it reads only DirectAdmin's own files (`user.conf`) and `data/`.
- The job's DirectAdmin login key comes from `directadmin api-url --user=X` (DirectAdmin reuses these keys, 3 days
  valid) and is passed in the job's environment only, never written. API calls go to 127.0.0.1 only.
- Every form (user and admin) carries a FormGuard token tied to the DirectAdmin session; a file with a private key is
  only the answer to such a form (`index.raw`). Output is escaped in all templates; `index.raw` pages send a CSP.
- Hooks take only `username` and `cert_id` from DirectAdmin, checked against `[a-z0-9]` / `[a-z0-9.-]`, and start
  the scheduler detached.
- Server certificate: root only writes `data/hostname.json` and gives one folder
  (`/var/www/html/.well-known/pki-validation`, no links followed) to the administrator account the administrator
  chose; the certificate work runs as that account, and the server TLS API answers only administrator accounts.
- `data/` is root's (config.json, hostname.json and the logo 0644 for the user pages, everything else 0600). The plugin's code belongs to
  diradmin like every DirectAdmin plugin, although root runs parts of it (cron, hooks, admin page): diradmin is
  DirectAdmin's own service account.

## Working on it

    bash tools/qa.sh          # core tests, build, lint with the server's PHP, install (or update in place)
    bash tools/qa.sh core     # only the shared core's tests, on DirectAdmin's PHP with -n
    bash tools/qa.sh lint

`tools/qa.env` (not in git) names the dev server: `QA_HOST`, `QA_KEY`.
`tests/manual/walk-enroll.sh USER DOMAIN < token` places a sandbox order through the real user page.
`tests/manual/domains.php USER [name ...]` (as root) prints the websites the adapter sees.
`tests/manual/handover.php USER SLOT` (as root) pretends the certificate on SLOT ended and runs the hand-over.

## Release

    python tools/package.py   # -> dist/<version>/sslplugin.tar.gz

DirectAdmin names the plugin's folder after the uploaded file, so the package is always `sslplugin.tar.gz`
(the version is in the folder of the download address). `scripts/install.sh` refuses any other name.
