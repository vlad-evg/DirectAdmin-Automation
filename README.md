# Unified DirectAdmin plugin (working name: sslplugin)

One DirectAdmin plugin for TheSSLStore and GoGetSSL certificate tokens, talking only to the GGS Gateway.
Plan and tracker: see the "Unified DirectAdmin plugin" plan document and tracker sheet.

## Layout

- `plugin.conf`, `user/`, `admin/`, `hooks/`, `scripts/` - the DirectAdmin plugin itself.
  `user/index.html` runs as the logged-in user, `admin/index.html` as root (`admin_run_as=root`).
  Pages read their request from the environment (`QUERY_STRING`, `POST`) and **never read standard input**
  (DirectAdmin keeps it open: a read waits forever).
- `lib/DirectAdmin/` - the DirectAdmin adapter (domains, installed certificates, keys, DNS proof, admin pages).
- `bin/scheduler.php` (root, `/etc/cron.d/sslplugin`, every ten minutes) runs `bin/job.php` as each user that
  has `~/.sslplugin`, with a login key from `directadmin api-url`; it keeps `data/index.json` for the admin page.
- `core/` - the **shared core**, the same code the cPanel and Plesk plugins run. It is NOT in this repository:
  `tools/build.sh` copies it from the cPanel plugin's repository at the commit named in `core.lock` and puts
  `lib/DirectAdmin` into `core/src/DirectAdmin`.

## How certificates reach the website

The certificate goes in through DirectAdmin's own TLS API (`PUT /api/domain-tls/domains/{d}/certs/{d}/files`,
checked with `?dry-run` first) with `?update-acme-skiplist=true`, so DirectAdmin's built-in Let's Encrypt
leaves it alone. When a replaced certificate no longer names a website, that website goes back to DirectAdmin's ACME (skip entry removed,
`provision-certs`). DirectAdmin keeps no private keys of its own: the plugin keeps them in `~/.sslplugin/keys`.

## Working on it

    bash tools/qa.sh          # build, lint with the server's PHP, install through the plugin manager
    bash tools/qa.sh lint

`tools/qa.env` (not in git) names the dev server: `QA_HOST`, `QA_KEY`.
`tests/manual/walk-enroll.sh USER DOMAIN < token` places a sandbox order through the real user page.

## Release

    python tools/package.py   # -> dist/<version>/sslplugin.tar.gz

DirectAdmin names the plugin's folder after the uploaded file, so the package is always `sslplugin.tar.gz`
(the version is in the folder of the download address). `scripts/install.sh` refuses any other name.
