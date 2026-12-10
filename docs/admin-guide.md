# SSL Certificates for DirectAdmin: administrator guide

The plugin lets your customers install and keep SSL certificates from **TheSSLStore** and **GoGetSSL** on their
websites by themselves. A customer buys a certificate from you or from us, gets a **token**, and pastes it into
**SSL Certificates** in DirectAdmin. From then on, the plugin does the rest: it proves that the domain belongs to the
customer, installs the certificate, replaces it when it is reissued or renewed, and sends alerts.

> Development version (0.x): not for production servers yet.

## Requirements

- DirectAdmin 1.716 or later with the Evolution skin (tested on 1.716).
- Any web server CustomBuild sets up: Apache, nginx + Apache, nginx or OpenLiteSpeed (all four tested on 1.716;
  LiteSpeed Enterprise not tested yet).
- DirectAdmin's own PHP at `/usr/local/bin/php` (CustomBuild); the plugin uses no PHP extensions beyond the defaults.
- Outgoing HTTPS from the server, so the plugin can reach the certificate service.
- A working mail system on the server, if you want customers to get alerts.

## Install

1. Download the package: `https://ggssl.com/cdn/releases/directadmin-unified/<version>/sslplugin.tar.gz`.
2. In DirectAdmin at administrator level open **Plugin Manager → Add plugin** and upload the file.
   The file **must be named `sslplugin.tar.gz`**: DirectAdmin names the plugin's folder after the file, and the
   plugin refuses to install under any other name.
3. Make sure the plugin is **active**.

The install adds a background job (`/etc/cron.d/sslplugin`) that runs every ten minutes. It moves orders on,
installs issued certificates, renews and replaces them, and sends alerts. Customers don't need to keep the page
open.

### Update

The plugin updates itself from version 0.11.0 on. It looks for a new version once a day (a line in
`/etc/cron.d/sslplugin`, at a time of its own on each server). A new version is shown on the administrator page and
on its *Updates* page with what is new; *Install* there starts the update in the background (it takes a few
seconds, the customer pages keep working). With *Install new versions automatically* (Settings) the daily look
installs it by itself.

Before anything changes, the plugin checks:

- the publisher's signature on the release description (the plugin carries the public keys);
- that the release is for the DirectAdmin plugin and newer than the installed version (never the same or an older
  one);
- the size and checksum of the downloaded package, and every file in it against the signed list (a file too many,
  a missing or changed one, or a link stops the update).

The installed version is then kept as a copy (`/var/lib/sslplugin-update/`, root only), the new files are put in
place, the plugin's own update script runs and the new version must start and report its version. If it does not,
the kept copy is put back by itself and that version is not installed automatically again. *Go back to version X*
on the Updates page does the same by hand, one step back only. Settings, the overview and the customers'
certificates and keys are not touched by an update or by going back.

The check reaches `https://ggssl.com/cdn/releases/directadmin-unified/` and sends nothing about the server. It
works with DirectAdmin's own PHP (sodium checks the signature). The same can be done on the command line as root:
`/usr/local/bin/php -n /usr/local/directadmin/plugins/sslplugin/bin/update.php status | check | install | rollback`.

Uploading a new `sslplugin.tar.gz` in the Plugin Manager still works too (and is the way from a version before
0.11.0). Your settings, the overview and every customer's certificates and keys are kept. DirectAdmin's own
"update URL" stays empty on purpose: it would install a package without any check.

### Remove

Removing the plugin deletes the background job. Certificates stay installed on the websites, and each customer's
list and keys stay in their home folder (`~/.sslplugin`), so installing the plugin again picks everything up.

## Where to find it

| Level | Menu | What it shows |
|---|---|---|
| Administrator | Extra Features → SSL Certificates | every customer's certificates, the server certificate, settings, log |
| Reseller | Extra Features → SSL Certificates | the certificates of the reseller's customers and of the reseller's own account (read only) |
| User | Extra Features → SSL Certificates | the customer's own certificates: add a token, follow the order, download, reissue, renew |

## Administrator page

- **Overview:** every certificate on the server, with its customer, status, expiry date and last check. The
  numbers at the top count the certificates that are active, in progress, need attention, end within 30 days and
  have orders to renew.
- **Check all customers now:** starts a background run at once instead of waiting up to ten minutes.
- **Add or manage certificates:** opens the customer pages. To work on a customer's certificate, log in as that
  customer.
- **Log:** what the background runs did lately.

### Server certificate

The server's host name (the DirectAdmin panel on port 2222, and the mail and FTP servers) can have a certificate
from a token too:

1. On the administrator page, click **Order it from my account** in the **Server certificate** card.
2. Switch to your user level and open **SSL Certificates**. The host name now shows up among your websites.
3. Add the token and pick the host name. The plugin proves it with a file in the server's default website
   (`/var/www/html`), installs it and renews it like any website.

When the plugin installs the certificate, DirectAdmin's own automatic certificate for the host name is switched
off, so it doesn't replace the plugin's. When the order ends, DirectAdmin's automatic certificate is switched back
on, but only if it had been set up before. **Stop ordering it from an account** takes the host name away from that
account; the certificate in place stays.

## Settings

| Setting | What it does |
|---|---|
| Name shown above the pages | Your company name above the customer pages. Also used in the names of the certificate entries the plugin creates. |
| Logo | PNG, JPG or WebP (no SVG), shown instead of the name. It is made logo-sized for you. |
| Accent colour | The colour of buttons and links. |
| Support page | Where a customer goes when something needs your help. |
| Renewal page | Where a customer buys the next period of a certificate, for example your client area. |
| Alert e-mails | Mails to the customer when an order ends soon, validation waits for more than a day, an install or replacement keeps failing, or a certificate is about to expire. Each one is sent once. |
| Send a copy to | Your own address, so you see what your customers are told. |
| Install new versions automatically | Off by default: a new version is only shown, you install it on the Updates page. |
| Test mode | Tokens are checked against the test environment. Test certificates are not trusted by browsers: keep it off on a server with real customers. |

Alert mails are sent through the server's own mail system, from the address of the customer's reseller (or of
the administrator who created the account), with your name from the settings and no seller name.

## How it works with DirectAdmin

- **Installing:** certificates go in through DirectAdmin's own TLS settings, one entry per website (domain,
  subdomain or domain pointer). The plugin puts the entry on DirectAdmin's Let's Encrypt skip list, so DirectAdmin
  doesn't replace it.
- **Mail:** on multi-name orders customers can add `mail.<domain>`. DirectAdmin's mail server then uses the
  certificate for that name by itself.
- **Proof:** the plugin places a validation file on the website. If the website can't serve one, or the customer
  asks for DNS, it adds a DNS record instead. When the DNS is hosted elsewhere, the customer adds the record by hand.
- **When a certificate is no longer needed** (the order ended, the certificate was removed, or a renewal went to
  other websites), the plugin hands the website back to DirectAdmin's own certificates.
- **When someone else installs a certificate** on a website while the plugin's order is live, the plugin notices
  within minutes and puts its own back. The customer can choose to keep the other one instead.
- **Removed users, domains and pointers** are noticed through DirectAdmin's events and taken out of the
  overview.

## Security

- All certificate work runs as the customer, never as root. Private keys stay in the customer's home folder
  (`~/.sslplugin`, readable only by the customer).
- Root only runs the background job's schedule. For each customer it asks DirectAdmin for a short-lived login
  key, which is never written to disk.
- Every form is tied to the DirectAdmin session.
- Updates are installed only with a valid publisher signature, never an older or the same version again, and the
  previous version is kept to go back to (see *Update*).

## Troubleshooting

| What you see | What to do |
|---|---|
| "The scheduled task is missing" | Install the same version again; it puts `/etc/cron.d/sslplugin` back. |
| "The background job has not finished a run for over an hour" | Check the **Log** page and `/etc/cron.d/sslplugin`. |
| An order waits on "A test file … could not be seen from outside" | The domain points to another server, or something in front of the website (redirect, firewall, proxy) hides the file. For a domain added a moment ago, wait a few minutes: DirectAdmin reloads the web server for it about a minute later (nginx and OpenLiteSpeed take longer). |
| "Please upload the package as sslplugin.tar.gz" | Remove the entry and upload the file again under exactly that name. |
| A certificate needs attention | Open the customer's certificate (log in as the customer); the page says what is wrong and what to do. |
