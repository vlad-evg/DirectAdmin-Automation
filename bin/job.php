<?php

declare(strict_types=1);

ini_set('serialize_precision', '-1');

/**
 * The background run for ONE DirectAdmin user, started by bin/scheduler.php as that user (never as root).
 * It follows the user's orders (validation, issue, install, renewal, replacement) exactly as the pages do,
 * through DirectAdmin's API with the login key the scheduler passed in SSLPLUGIN_DA_API.
 *
 *   job.php job:run [--sites] [--look=SLOT]   prints the report the scheduler keeps for the administrator's page
 *   job.php version
 */

use SslPlugin\Alert\Alerts;
use SslPlugin\Alert\SendmailMailer;
use SslPlugin\Config;
use SslPlugin\Support\ActivityLog;
use SslPlugin\DirectAdmin\Api;
use SslPlugin\DirectAdmin\Panel;
use SslPlugin\DirectAdmin\Plugin;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Reissuer;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;
use SslPlugin\Version;
use SslPlugin\Worker\AccountJob;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();

$command = $argv[1] ?? 'help';
if ($command === 'version') {
    echo Plugin::version(), ' (core ', Version::current(), ', PHP ', PHP_VERSION, ")\n";
    exit(0);
}
if ($command !== 'job:run') {
    fwrite(STDERR, "Commands: version, job:run [--sites] [--look=SLOT]\n");
    exit(2);
}
if (posix_geteuid() === 0) {
    fwrite(STDERR, "The job never runs as root.\n");
    exit(2);
}

try {
    $user   = posix_getpwuid(posix_geteuid());
    $home   = (string)($user['dir'] ?? '');
    $api    = Api::fromUrl((string)getenv('SSLPLUGIN_DA_API'));
    if ($api->user !== (string)($user['name'] ?? '')) {
        throw new RuntimeException('The login key belongs to another user.');
    }
    $config = Config::load(Plugin::CONFIG);
    $files  = new AccountStore($home, ServerId::current());
    // every Gateway call goes into the account's activity list (?page=activity), like on the pages
    $client = new Client(new CurlTransport(), $config->environment(), (new ActivityLog($files->directory()))->gateway(...));
    $panel  = new Panel($api, $home, $files->directory());
    $keys   = $panel->keys();
    $domains = $panel->domains();
    $job    = new AccountJob(
        $files,
        $client,
        new Enroller($client, $files, $keys),
        new Prover($client, $files, $domains, $panel->proofFiles(), $panel->proofZones(), null, $config),
        new Installer($client, $files, $keys, $domains, $panel->sites()),
        $keys,
        new Reissuer($client, $files, $keys),
        new Alerts($files, new SendmailMailer($config->brandName(), '/usr/sbin/sendmail', (string)getenv('SSLPLUGIN_MAIL_FROM')), static fn (): string => $domains->contactEmail(), $config),
        $domains,
    );
    // a certificate was saved on this slot (DirectAdmin's hook): the certificates of the plugin installed there are
    // compared with what the slot serves in this run, not only at the daily look
    foreach ($argv as $argument) {
        $slot = str_starts_with($argument, '--look=') ? strtolower(substr($argument, 7)) : '';
        if ($slot !== '' && preg_match('/^[a-z0-9.-]{1,253}$/', $slot) === 1) {
            $files->update(static function (StoreData $data) use ($slot): void {
                foreach ($data->all() as $record) {
                    if ($record->unseenSince === 0 && in_array($slot, array_map('strval', (array)($record->installed['sites'] ?? [])), true)) {
                        $record->unseenSince = time();
                        $data->put($record);
                    }
                }
            });
        }
    }
    $report = $job->run(in_array('--sites', $argv, true));
    // DirectAdmin only: slots no certificate of the plugin needs any more go back to DirectAdmin's own
    // certificates (see Handover). Also when the user has no certificate left, which the core's run skips.
    $data = $files->read();
    if (!$files->isFromAnotherServer($data)) {
        try {
            $report['handed_back'] = $panel->handover()->run($data);
        } catch (Throwable $e) {
            fwrite(STDERR, 'handover: ' . $e->getMessage() . "\n"); // tried again on the next run
        }
    }
    echo json_encode($report, JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
