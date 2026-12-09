<?php

declare(strict_types=1);

/**
 * Manual check of the hand-over (lib/DirectAdmin/Handover.php), run as root on the DirectAdmin dev server:
 *   php -n handover.php USER SLOT
 * Pretends, IN MEMORY ONLY, that the certificate installed on SLOT has ended (the user's store is not written),
 * then runs the real hand-over: the slot leaves the ACME skip list and DirectAdmin is asked for its own
 * certificate. Prints the ledger and the skip list before and after.
 */

if ($argc < 3 || (getenv('SSLPLUGIN_DA_API') === false && posix_geteuid() !== 0)) {
    fwrite(STDERR, "usage (as root): php -n handover.php USER SLOT\n");
    exit(1);
}
if (getenv('SSLPLUGIN_DA_API') === false) {
    $url = trim((string)shell_exec('/usr/local/directadmin/directadmin api-url --user=' . escapeshellarg($argv[1]) . ' 2>/dev/null | tail -n 1'));
    $p   = proc_open(['/usr/sbin/runuser', '-u', $argv[1], '--', '/usr/local/bin/php', '-n', __FILE__, $argv[1], $argv[2]], [STDIN, STDOUT, STDERR], $pipes, '/', ['SSLPLUGIN_DA_API' => $url, 'PATH' => '/usr/bin:/bin']);
    exit(proc_close($p));
}

require '/usr/local/directadmin/plugins/sslplugin/core/src/Autoload.php';

use SslPlugin\DirectAdmin\Api;
use SslPlugin\DirectAdmin\Panel;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;

[, $user, $slot] = $argv;
$home  = (string)posix_getpwnam($user)['dir'];
$store = new AccountStore($home, ServerId::current());
$panel = new Panel(Api::fromUrl((string)getenv('SSLPLUGIN_DA_API')), $home, $store->directory());
$show  = static function (string $when) use ($panel, $slot): void {
    $now = $panel->sites()->current($slot);
    printf("%s: ledger %s; %s serves %s, skipped=%s\n", $when, json_encode(array_keys($panel->ledger()->all())), $slot,
        $now === null ? 'nothing' : substr($now['fingerprint'], 0, 12), $now === null ? '-' : ($now['skipped'] ? 'yes' : 'no'));
};

$data  = $store->read();
$found = false;
foreach ($data->all() as $record) {
    if (in_array($slot, (array)($record->installed['sites'] ?? []), true)) {
        $record->stage = Snapshot::STAGE_ENDED; // in memory only
        $data->put($record);
        $found = true;
    }
}
echo $found ? "certificate on $slot marked as ended (in memory)\n" : "no certificate of the plugin is installed on $slot\n";
$show('before');
echo 'handed back: ', json_encode($panel->handover()->run($data)), "\n";
$show('after');
