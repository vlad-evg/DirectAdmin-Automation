<?php
/**
 * DirectAdmin administrator: every customer's certificates.
 * @var string $pages  the pages a customer sees (the administrator can use them for any website)
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array<string,string>|null $flash
 * @var array<int,array<string,mixed>> $rows  owner, account, name, names, label, tone, days, not_after, sites, problem, checked_at
 * @var array<string,int> $counts  accounts, certificates, active, progress, problems, expiring, renewals
 * @var int $writtenAt  when the scheduler last finished, 0 = never
 * @var bool $scheduled  the cron entry exists
 * @var bool $sandbox
 * @var string $version
 * @var string $newVersion  a newer signed version waits on the Updates page, '' when not
 * @var bool $reseller  a reseller's page: only its own account and the accounts it created, no server settings
 */
use SslPlugin\View\View;

$ago = static function (int $time): string {
    $seconds = max(0, time() - $time);

    return match (true) {
        $seconds < 90    => 'just now',
        $seconds < 5400  => round($seconds / 60) . ' minutes ago',
        $seconds < 86400 => round($seconds / 3600) . ' hours ago',
        default          => round($seconds / 86400) . ' days ago',
    };
};
?>
<div class="sp-head">
    <div>
        <h1 class="sp-title">SSL Certificates</h1>
        <p class="sp-lead"><?= ($reseller ?? false) ? 'Certificates of your customers (and of your own account) managed with the plugin. Customers add and manage them on their own SSL Certificates page.' : 'Certificates the customers on this server manage with the plugin.' ?></p>
    </div>
<?php if (!($reseller ?? false)): ?>
    <div class="sp-row">
        <a class="sp-btn" href="<?= $e($pages) ?>">Add or manage certificates</a>
        <a class="sp-btn" href="<?= $e($self . '?page=log') ?>">Log</a>
        <a class="sp-btn" href="<?= $e($self . '?page=settings') ?>">Settings</a>
        <a class="sp-btn" href="<?= $e($self . '?page=update') ?>">Updates</a>
        <form method="post" action="<?= $e($self) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('run')) ?>">
            <input type="hidden" name="do" value="run">
            <button class="sp-btn sp-btn--primary" type="submit">Check all customers now</button>
        </form>
    </div>
<?php endif; ?>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>
<?php if (($newVersion ?? '') !== '' && !($reseller ?? false)): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'Version ' . $newVersion . ' is available', 'text' => 'See what is new and install it on the Updates page.', 'action' => '<a class="sp-btn" href="' . $e($self . '?page=update') . '">Updates</a>']) ?>
<?php endif; ?>
<?php if ($sandbox && !($reseller ?? false)): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Test mode is on', 'text' => 'Tokens are checked against the test environment and certificates are not trusted by browsers. Switch it off in Settings before customers use the plugin.']) ?>
<?php endif; ?>
<?php if ($reseller ?? false): ?>
<?php elseif (!$scheduled): ?>
<?= $this->part('notice', ['tone' => 'danger', 'title' => 'The scheduled task is missing', 'text' => 'Without it certificates only move on when a customer opens the page. Install the plugin again (same version) to put the task back (/etc/cron.d/sslplugin).']) ?>
<?php elseif ($writtenAt > 0 && time() - $writtenAt > 3600): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'The background job has not finished a run for over an hour', 'text' => 'Last run: ' . gmdate('j M Y, H:i', $writtenAt) . ' UTC. Check /etc/cron.d/sslplugin and the Log page.']) ?>
<?php endif; ?>

<?php if (!($reseller ?? false) && isset($hostname) && $hostname['name'] !== ''): ?>
<?php $now = $hostname['installed']; ?>
<div class="sp-card"><div class="sp-card__body">
    <h2 class="sp-subtitle">Server certificate</h2>
    <p class="sp-lead">The certificate of <strong><?= $e($hostname['name']) ?></strong>, used by the DirectAdmin panel (port 2222) and by the mail and FTP servers.
<?php if ($now !== null): ?>
        Now: <?= $e($now['issuer']) ?>, for <?= $e(implode(', ', $now['names'] !== [] ? $now['names'] : [$now['subject']])) ?>, ends <?= $e(gmdate('j M Y', $now['not_after'])) ?>.
<?php endif; ?>
    </p>
<?php if ($hostname['user'] === ''): ?>
    <p class="sp-help">Buy a token for <?= $e($hostname['name']) ?> and order the certificate from your own account: the host name then shows up among your websites at user level, and the plugin proves, installs and renews it like any website. When it installs the certificate, DirectAdmin's own automatic certificate for the host name is switched off.</p>
<?php else: ?>
    <p class="sp-help">Ordered from the account <strong><?= $e($hostname['user']) ?></strong>: at that account's user level, open SSL Certificates, add the token and pick <?= $e($hostname['name']) ?>.</p>
<?php endif; ?>
    <div class="sp-row">
<?php if ($hostname['user'] !== $hostname['me'] && $hostname['me'] !== ''): ?>
        <form method="post" action="<?= $e($self) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('hostname')) ?>">
            <input type="hidden" name="do" value="hostname_on">
            <button class="sp-btn<?= $hostname['user'] === '' ? ' sp-btn--primary' : '' ?>" type="submit">Order it from my account (<?= $e($hostname['me']) ?>)</button>
        </form>
<?php endif; ?>
<?php if ($hostname['user'] !== ''): ?>
        <form method="post" action="<?= $e($self) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('hostname')) ?>">
            <input type="hidden" name="do" value="hostname_off">
            <button class="sp-btn" type="submit">Stop ordering it from an account</button>
        </form>
<?php endif; ?>
    </div>
</div></div>
<?php endif; ?>

<div class="sp-stats">
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['certificates'] ?></span><span class="sp-stat__l">Certificates of <?= (int)$counts['accounts'] ?> <?= $counts['accounts'] === 1 ? 'customer' : 'customers' ?></span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['active'] ?></span><span class="sp-stat__l">Active</span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['progress'] ?></span><span class="sp-stat__l">In progress</span></div>
    <div class="sp-stat<?= $counts['problems'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['problems'] ?></span><span class="sp-stat__l">Need attention</span></div>
    <div class="sp-stat<?= $counts['expiring'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['expiring'] ?></span><span class="sp-stat__l">End within 30 days</span></div>
    <div class="sp-stat<?= ($counts['renewals'] ?? 0) > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)($counts['renewals'] ?? 0) ?></span><span class="sp-stat__l">Orders to renew</span></div>
</div>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">No certificates yet</h2>
        <p class="sp-lead"><?= ($reseller ?? false) ? 'None of your customers has added a certificate yet.' : 'Nobody on this server has added a certificate yet.' ?> A certificate shows up here a few minutes after a customer adds a token.</p>
    </div>
</div>
<?php else: ?>
<div class="sp-card sp-list--whm">
    <div class="sp-list__head" aria-hidden="true">
        <span>Customer</span>
        <span>Domain</span>
        <span>Status</span>
        <span>Certificate expires</span>
        <span>Last checked</span>
    </div>
    <ul>
<?php foreach ($rows as $row): ?>
        <li class="sp-list__row">
            <div class="sp-list__cell"><span class="sp-list__label">Customer </span><strong><?= $e($row['owner']) ?></strong></div>
            <div class="sp-list__cell">
                <?= $row['name'] !== '' ? $e($row['name']) : '<span class="sp-muted">No website chosen yet</span>' ?>
<?php if ($row['names'] > 1): ?>
                <span class="sp-muted">+<?= (int)$row['names'] - 1 ?> more</span>
<?php endif; ?>
            </div>
            <div class="sp-list__cell"><span class="sp-badge sp-badge--<?= $e($row['tone']) ?>"><?= $e($row['label']) ?></span></div>
            <div class="sp-list__cell"><span class="sp-list__label">Expires </span><?php if ($row['not_after'] > 0): ?><?= $e(View::date($row['not_after'])) ?><?php if ($row['days'] !== null && $row['days'] <= 30): ?> <span class="sp-muted">(<?= $row['days'] < 0 ? 'ended' : (int)$row['days'] . ' days' ?>)</span><?php endif; ?><?php else: ?><span class="sp-muted">Not installed</span><?php endif; ?><?php if (($row['order_days'] ?? null) !== null && $row['order_days'] <= 30): ?><div class="sp-list__sub"><span><?= $row['order_days'] < 0 ? 'Order ended ' : 'Order ends ' ?><?= $e(View::date($row['order_ends'])) ?>: needs a renewal</span></div><?php endif; ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Checked </span><?= $row['checked_at'] > 0 ? $e($ago($row['checked_at'])) : '<span class="sp-muted">Never</span>' ?></div>
<?php if ($row['problem'] !== ''): ?>
            <p class="sp-list__problem"><?= $e($row['problem']) ?></p>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?> &middot; <?= $writtenAt > 0 ? 'Background job last finished ' . $e($ago($writtenAt)) : 'The background job has not finished a run yet' ?></p>
