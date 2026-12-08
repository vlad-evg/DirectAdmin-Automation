<?php
/**
 * DirectAdmin administrator: what the background job did lately.
 * @var callable $e
 * @var string $self
 * @var array<int,array{time:string,kind:string,text:string}> $lines  newest first
 * @var string $version
 */
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Log</h1>
        <p class="sp-lead">The latest background runs, newest first. Times are UTC. Tokens and private keys are never written here.</p>
    </div>
</div>

<?php if ($lines === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">Nothing yet</h2>
        <p class="sp-lead">The first line appears after the next background run, within ten minutes.</p>
    </div>
</div>
<?php else: ?>
<div class="sp-card">
    <div class="sp-card__body">
        <table class="sp-log">
            <thead><tr><th>Time</th><th>What</th><th>Detail</th></tr></thead>
            <tbody>
<?php foreach ($lines as $line): ?>
                <tr>
                    <td class="sp-log__time"><?= $e($line['time']) ?></td>
                    <td><span class="sp-badge sp-badge--<?= $line['kind'] === 'error' ? 'danger' : 'info' ?>"><?= $e($line['kind'] === 'error' ? 'Error' : 'Run') ?></span></td>
                    <td class="sp-log__text"><?= $e($line['text']) ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?> &middot; Errors of a page a user saw are in DirectAdmin's error log (/var/log/directadmin/error.log).</p>
