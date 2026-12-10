<?php
/**
 * DirectAdmin administrator: server-wide settings.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array<string,string> $values  environment, brand_name, accent_colour, support_url, renewal_url
 * @var array<string,string> $errors  field => message
 * @var array<string,string>|null $flash
 * @var string $version
 * @var string $logoUri  the saved logo as an img src, '' when there is none
 */
$bad     = static fn (string $key): string => isset($errors[$key]) ? ' sp-input--bad' : '';
$problem = static fn (string $key): string => isset($errors[$key]) ? '<p class="sp-error">' . $e($errors[$key]) . '</p>' : '';
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Settings</h1>
        <p class="sp-lead">These apply to every customer on this server.</p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<form method="post" action="<?= $e($self . '?page=settings') ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('settings')) ?>">

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">How your customers see it</h2></div>
        <div class="sp-card__body sp-stack">
            <p class="sp-help sp-help--top">The pages your customers see carry no seller name. Whatever you set here is all the branding a customer sees.</p>
            <div>
                <label class="sp-label" for="sp-brand">Name shown above the pages</label>
                <input class="sp-input<?= $bad('brand_name') ?>" id="sp-brand" name="brand_name" type="text" maxlength="60" value="<?= $e($values['brand_name']) ?>" placeholder="Your company name">
                <?= $problem('brand_name') ?>
                <p class="sp-help">Optional. Also used in the names of the certificate entries the plugin creates.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-logo">Logo</label>
<?php if (($logoUri ?? '') !== ''): ?>
                <div class="sp-logo-now"><img src="<?= $e($logoUri) ?>" alt="Your logo"></div>
                <label class="sp-check">
                    <input type="checkbox" name="logo_remove" value="1">
                    <span>Remove this logo</span>
                </label>
<?php endif; ?>
                <!-- DirectAdmin passes no uploaded files to plugin pages: the browser makes the picture logo-sized and
                     sends it as text in logo_data; the server checks and redraws it like any upload (Logo::prepare) -->
                <input class="sp-file<?= $bad('logo') ?>" id="sp-logo" type="file" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp">
                <input type="hidden" name="logo_data" id="sp-logo-data" value="">
                <?= $problem('logo') ?>
                <p class="sp-help" id="sp-logo-help">Optional. PNG, JPG or WebP; no SVG. Shown above the pages in place of the name, about 48 pixels high, so a wide logo works best. It is made smaller for you.</p>
                <script>
                (function () {
                    var input = document.getElementById('sp-logo'), data = document.getElementById('sp-logo-data'), help = document.getElementById('sp-logo-help');
                    input.addEventListener('change', function () {
                        data.value = '';
                        var file = input.files && input.files[0];
                        if (!file) { return; }
                        if (!/^image\/(png|jpeg|webp)$/.test(file.type)) { help.textContent = 'Only PNG, JPG and WebP pictures are accepted (no SVG).'; input.value = ''; return; }
                        var img = new Image(), url = URL.createObjectURL(file);
                        img.onload = function () {
                            var scale = Math.min(1, <?= (int)\SslPlugin\Branding\Logo::MAX_WIDTH ?> / img.naturalWidth, <?= (int)\SslPlugin\Branding\Logo::MAX_HEIGHT ?> / img.naturalHeight);
                            var c = document.createElement('canvas');
                            c.width = Math.max(1, Math.round(img.naturalWidth * scale));
                            c.height = Math.max(1, Math.round(img.naturalHeight * scale));
                            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                            data.value = c.toDataURL('image/png');
                            URL.revokeObjectURL(url);
                        };
                        img.onerror = function () { help.textContent = 'The picture could not be read. Please save it again as PNG and choose that.'; input.value = ''; URL.revokeObjectURL(url); };
                        img.src = url;
                    });
                })();
                </script>
            </div>
            <div>
                <label class="sp-label" for="sp-accent">Accent colour</label>
                <input class="sp-input sp-input--short<?= $bad('accent_colour') ?>" id="sp-accent" name="accent_colour" type="text" maxlength="7" value="<?= $e($values['accent_colour']) ?>" placeholder="#2563eb">
                <?= $problem('accent_colour') ?>
                <p class="sp-help">Buttons and links. Leave empty for the default blue.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Links</h2></div>
        <div class="sp-card__body sp-stack">
            <div>
                <label class="sp-label" for="sp-support">Support page</label>
                <input class="sp-input<?= $bad('support_url') ?>" id="sp-support" name="support_url" type="url" maxlength="300" value="<?= $e($values['support_url']) ?>" placeholder="https://">
                <?= $problem('support_url') ?>
                <p class="sp-help">Where a customer goes when something needs your help.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-renew">Renewal page</label>
                <input class="sp-input<?= $bad('renewal_url') ?>" id="sp-renew" name="renewal_url" type="url" maxlength="300" value="<?= $e($values['renewal_url']) ?>" placeholder="https://">
                <?= $problem('renewal_url') ?>
                <p class="sp-help">Where a customer buys the next period of a certificate, for example your client area.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">E-mail alerts</h2></div>
        <div class="sp-card__body sp-stack">
            <input type="hidden" name="alerts_shown" value="1">
            <div>
                <label class="sp-check">
                    <input type="checkbox" name="alerts" value="on"<?= ($values['alerts'] ?? 'on') !== 'off' ? ' checked' : '' ?>>
                    <span>Tell the customer by e-mail when a certificate <strong>needs them</strong></span>
                </label>
                <p class="sp-help">Sent to the e-mail address of the DirectAdmin user, through this server's own mail system: an order that ends soon, validation that waits for more than a day, an install or replacement that keeps failing, a certificate about to expire. Each occasion is sent once. The mails carry your name from above and no seller name.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-copy">Send a copy to</label>
                <input class="sp-input<?= $bad('alert_copy') ?>" id="sp-copy" name="alert_copy" type="email" maxlength="200" value="<?= $e($values['alert_copy'] ?? '') ?>" placeholder="ssl@your-company.tld">
                <?= $problem('alert_copy') ?>
                <p class="sp-help">Optional. Your own address, to see what your customers are told, for example to offer the renewal.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Validation</h2></div>
        <div class="sp-card__body sp-stack">
            <p class="sp-help sp-help--top">A file on the website or a DNS record proves a domain. When a DNS record is not confirmed by the certificate authority in time, the name is changed to an approval e-mail (to admin@ the domain) and the customer is told. A file is never changed by itself.</p>
            <div>
                <label class="sp-label" for="sp-dns-hours">Change a DNS record to an approval e-mail after (hours)</label>
                <input class="sp-input sp-input--short<?= $bad('dns_email_hours') ?>" id="sp-dns-hours" name="dns_email_hours" type="number" min="0" max="72" step="1" value="<?= $e($values['dns_email_hours'] ?? '8') ?>">
                <?= $problem('dns_email_hours') ?>
                <p class="sp-help">8 by default. 0 = never.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-wild-minutes">The same for a wildcard name, after (minutes)</label>
                <input class="sp-input sp-input--short<?= $bad('wildcard_dns_email_minutes') ?>" id="sp-wild-minutes" name="wildcard_dns_email_minutes" type="number" min="0" max="4320" step="1" value="<?= $e($values['wildcard_dns_email_minutes'] ?? '65') ?>">
                <?= $problem('wildcard_dns_email_minutes') ?>
                <p class="sp-help">65 by default. 0 = never. A wildcard name cannot be proven with a file, so it gets less time.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Updates</h2></div>
        <div class="sp-card__body">
            <input type="hidden" name="updates_shown" value="1">
            <label class="sp-check">
                <input type="checkbox" name="updates" value="auto"<?= ($values['updates'] ?? 'notify') === 'auto' ? ' checked' : '' ?>>
                <span>Install new versions <strong>automatically</strong></span>
            </label>
            <p class="sp-help">The plugin looks for a new version once a day. Off: a new version is only shown on the <a href="<?= $e($self . '?page=update') ?>">Updates</a> page, where you install it. Every version is checked against the publisher's signature before it is installed, and the previous version is kept so you can go back.</p>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Test mode</h2></div>
        <div class="sp-card__body">
            <label class="sp-check">
                <input type="checkbox" name="environment" value="sandbox"<?= $values['environment'] === 'sandbox' ? ' checked' : '' ?>>
                <span>Use the <strong>test environment</strong> for tokens that have one</span>
            </label>
            <p class="sp-help">For trying the plugin out. Test certificates are not trusted by browsers. Keep it off on a server with real customers.</p>
        </div>
    </div>

    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit">Save settings</button>
        <a class="sp-btn" href="<?= $e($self) ?>">Back</a>
    </div>
</form>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?></p>
