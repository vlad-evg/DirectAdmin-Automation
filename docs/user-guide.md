# SSL Certificates: user guide

Your hosting panel installs the SSL certificate you bought (https) and keeps it up to date. All you need is the
**token** you got with your order.

## Add a certificate

1. In DirectAdmin open **Extra Features → SSL Certificates** and click **+ Add certificate**.
2. Paste your token and click **Check token**, then **Continue**.
3. **Choose what to protect:**
   - **Domain:** one of your domains, subdomains or domain pointers. On a single-domain certificate the `www.`
     address is included automatically; on a multi-domain certificate keep **Also protect the www. address**
     ticked to cover it.
   - **Other names** (multi-domain certificates only): tick the other websites it should protect. You can also
     tick `mail.<your domain>`, so mail programs see a valid certificate.
   - **Contact:** who the certificate authority writes to, if it needs to.
   - **How to prove you own the domain:**
     - **Automatic** (recommended): we place the proof for you. This works when the domain's website or DNS is on
       this server.
     - **File on the website:** a small text file is placed on your website.
     - **DNS record:** a record is added to your domain's DNS. If your DNS is hosted elsewhere, you add it
       yourself; the page shows exactly what to add.
4. Click **Issue certificate**.

Before anything is sent, the plugin checks your domain the way the certificate authority will. It checks that the
domain points to this server, that no CAA record blocks the order, and that no proxy is in front of the website.
If something would make the order get stuck, you see what to fix, and you can still tick **Place the order anyway**.

## After the order

The certificate authority checks the proof, usually within minutes. When the certificate is issued, it is
installed on your website by itself. You don't need to keep the page open. The list shows each certificate's
status:

| Status | Meaning |
|---|---|
| In progress | The certificate authority is checking the request. |
| Active | The certificate is installed and protects your website. |
| Needs attention | Something needs your action; open the certificate to see what. |
| Renew soon | Your order ends soon: buy the next period and add the new token. |
| Replaced | A newer order took over this website; the entry can be removed. |

You also get an e-mail when something needs your attention, for example when the order ends soon or validation
waits for more than a day. They go to your DirectAdmin contact address; under **E-mail alerts** on the list you can
send them to another address or switch them off.

## On the certificate's page

- **Download:** the certificate, the chain, or a PFX file with the private key (for use on another server).
- **Replace certificate…:** reissue the certificate with a new key or other names. The new certificate replaces
  the old one by itself.
- **I have a new token / Renew:** add the token of your renewal order. The new certificate takes over when it is
  issued.
- **Check again:** ask the certificate authority now instead of waiting for the next check.
- **Remove from this list:** stops the plugin looking after this certificate. The certificate stays on the website
  until it ends.

## If another certificate shows up

If someone installs a different certificate on your website while your order is live, the plugin puts yours back
within minutes. If you want to keep the other one, choose **Keep it** on the certificate's page.

## If the certificate was replaced somewhere else

If a new certificate is issued for your order somewhere else (for example in your provider's client area, with a
private key made there), the page shows **Needs your decision**. Your website keeps its current certificate. Choose:

- **Take over here:** a new certificate is requested with a key of this server; from then on this server replaces
  it before it ends.
- **I uploaded the key:** install the new certificate in DirectAdmin yourself (SSL Certificates, paste the
  certificate together with its private key), then press the button. The plugin picks it up and adds the
  intermediate certificates.
- **Leave it to the other system:** this server stops replacing the certificate and only installs a new version
  once its key is here.

## Moved from another server

After an account is moved or restored from another server, the list says so and nothing is checked or installed
until you confirm that this server looks after your certificates.

## Questions

Use the support link at the bottom of the page, or contact your hosting provider.
