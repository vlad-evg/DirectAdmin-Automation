<?php

declare(strict_types=1);

/**
 * Prints what the DirectAdmin adapter sees for one user: websites with type, folder and parent domain, DNS zones,
 * the owner of a few names, and what each website serves now. Run as root on the DirectAdmin server:
 *   php -n tests/manual/domains.php USER [name ...]
 * It asks DirectAdmin for the user's login key and runs the check as that user, like the background job.
 */

if ($argc < 2 || (getenv('SSLPLUGIN_DA_API') === false && posix_geteuid() !== 0)) {
    fwrite(STDERR, "usage (as root): php -n domains.php USER [name ...]\n");
    exit(1);
}
$user = $argv[1];
if (getenv('SSLPLUGIN_DA_API') === false) {
    $url = trim((string)shell_exec('/usr/local/directadmin/directadmin api-url --user=' . escapeshellarg($user) . ' 2>/dev/null | tail -n 1'));
    $cmd = ['/usr/sbin/runuser', '-u', $user, '--', '/usr/local/bin/php', '-n', __FILE__, ...array_slice($argv, 1)];
    $p   = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes, '/', ['SSLPLUGIN_DA_API' => $url, 'PATH' => '/usr/bin:/bin']);
    exit(proc_close($p));
}

require '/usr/local/directadmin/plugins/sslplugin/core/src/Autoload.php';

use SslPlugin\DirectAdmin\Api;
use SslPlugin\DirectAdmin\Panel;

$home  = (string)posix_getpwnam($user)['dir'];
$panel = new Panel(Api::fromUrl((string)getenv('SSLPLUGIN_DA_API')), $home, $home . '/.sslplugin');
$d     = $panel->domains();
foreach ($d->all() as $row) {
    $now = $panel->sites()->current($row['name']);
    printf("%-32s %-12s %-28s parent=%-20s serves=%s skipped=%s\n", $row['name'], $row['type'], str_replace($home, '~', $row['root']), $row['parent'],
        $now === null ? '-' : substr($now['fingerprint'], 0, 12), $now === null ? '-' : ($now['skipped'] ? 'yes' : 'no'));
}
echo 'zones: ', implode(' ', $d->zones()), "\n";
foreach (array_slice($argv, 2) as $name) {
    $o = $d->owner($name);
    $z = $panel->proofZones()->authority($name);
    printf("owner(%s) = %s; zone %s (%s)\n", $name, $o['name'] ?? 'none', $z['zone'] ?: '-', $z['local'] ? 'local' : 'not local');
}
