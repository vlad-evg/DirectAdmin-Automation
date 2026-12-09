<?php

declare(strict_types=1);

/**
 * The server's scheduler, started as root by /etc/cron.d/sslplugin every ten minutes:
 *   runs bin/job.php as each DirectAdmin user that has certificates of this plugin, and keeps what the jobs
 *   report in data/index.json for the administrator's page.
 *
 * Root does no certificate work and reads nothing inside a home directory (it only looks whether the plugin's
 * folder exists there). For each user it asks DirectAdmin for that user's login key (`directadmin api-url`) and
 * hands it to the job in its environment; the key is never written anywhere.
 *
 *   scheduler.php              normal run (waits a random moment first)
 *   scheduler.php --now        no waiting
 *   scheduler.php --only=USER  one user (after a DirectAdmin event, see hooks/)
 *   scheduler.php --gone=USER  take a removed user out of the overview
 *   scheduler.php --sites      the jobs also check that the websites of their certificates still exist
 *   scheduler.php --look=SLOT  the job compares the certificate on that slot with the plugin's now (a certificate was
 *                              saved there, see hooks/domain_tls_cert_save_post.sh)
 *   scheduler.php --delay=N    wait N seconds first
 */

use SslPlugin\DirectAdmin\Api;
use SslPlugin\DirectAdmin\Hostname;
use SslPlugin\DirectAdmin\Plugin;
use SslPlugin\Worker\Index;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();

const SP_TIMEOUT = 300;

$now   = in_array('--now', $argv, true);
$sites = in_array('--sites', $argv, true);
$only  = '';
$gone  = '';
$delay = 0;
$look  = '';
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--only=')) {
        $only = substr($argument, 7);
        $now  = true;
        if (!Api::validUser($only)) {
            exit(1);
        }
    }
    if (str_starts_with($argument, '--gone=')) {
        $gone = substr($argument, 7);
        $now  = true;
        if (!Api::validUser($gone)) {
            exit(1);
        }
    }
    if (str_starts_with($argument, '--look=') && preg_match('/^[a-z0-9.-]{1,253}$/', substr($argument, 7)) === 1) {
        $look = substr($argument, 7);
    }
    if (str_starts_with($argument, '--delay=')) {
        $delay = max(0, min(300, (int)substr($argument, 8)));
    }
}
if ($delay > 0) {
    sleep($delay);
}

@mkdir(Plugin::DATA, 0755, true);
$lock = fopen(Plugin::DATA . '/scheduler.lock', 'c');
@chmod(Plugin::DATA . '/scheduler.lock', 0600);
// a run for one user waits for its turn, so an event DirectAdmin reported is not lost behind a long run
if ($lock === false || !flock($lock, $only !== '' || $gone !== '' ? LOCK_EX : LOCK_EX | LOCK_NB)) {
    exit(0);
}
if (!$now) {
    sleep(random_int(0, 90));
}

// the server certificate's setting and validation folder (Hostname): host name changed, account removed, folder reset
Hostname::refresh();

$runAs = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
if ($runAs === '') {
    Plugin::log('scheduler: runuser was not found', 'error');
    exit(1);
}

$known    = is_readable(Plugin::INDEX) ? json_decode((string)file_get_contents(Plugin::INDEX), true) : null;
$accounts = is_array($known['accounts'] ?? null) ? $known['accounts'] : [];
$seen     = [];

if ($gone !== '' && !is_file(Plugin::USERS . '/' . $gone . '/user.conf')) {
    unset($accounts[$gone]);
    Plugin::log('user ' . $gone . ' was removed: taken out of the overview');
}
$jobs = $gone === '' || $only !== '';

foreach ($jobs ? (glob(Plugin::USERS . '/*/user.conf') ?: []) : [] as $file) {
    $user = basename(dirname($file));
    if (!Api::validUser($user) || ($only !== '' && $user !== $only)) {
        continue;
    }
    $account = posix_getpwnam($user);
    if ($account === false || (int)$account['uid'] === 0 || !is_dir((string)$account['dir'])) {
        continue;
    }
    $seen[$user] = true;
    // nothing of this plugin in the home folder: nothing to do (is_dir only looks, it opens nothing)
    if (!is_dir($account['dir'] . '/.sslplugin')) {
        continue;
    }
    $conf = (string)@file_get_contents($file);
    if (preg_match('/^suspended=yes$/m', $conf)) {
        continue; // a suspended user is left as it is
    }

    // alert mails come from the user's hosting provider (the reseller or admin who created the account): the job
    // runs as the user, whose own address on this server (user@hostname) is often not a real mailbox
    $from    = '';
    $creator = preg_match('/^creator=(.+)$/m', $conf, $m) === 1 ? trim($m[1]) : '';
    if ($creator !== '' && Api::validUser($creator)
        && preg_match('/^email=(.+)$/m', (string)@file_get_contents(Plugin::USERS . '/' . $creator . '/user.conf'), $m) === 1) {
        $from = trim(explode(',', $m[1])[0]);
        $from = filter_var($from, FILTER_VALIDATE_EMAIL) !== false ? $from : '';
    }

    $url = trim((string)shell_exec(escapeshellarg(Plugin::DA) . ' api-url --user=' . escapeshellarg($user) . ' 2>/dev/null | tail -n 1'));
    if (!str_starts_with($url, 'http')) {
        Plugin::log('user ' . $user . ': DirectAdmin gave no login key, skipped', 'error');
        continue;
    }

    $process = proc_open(
        array_merge([$runAs, '-u', $user, '--', Plugin::PHP, '-n', __DIR__ . '/job.php', 'job:run'], $sites ? ['--sites'] : [], $look !== '' && $only === $user ? ['--look=' . $look] : []),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        '/',
        ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => (string)$account['dir'], 'USER' => $user, 'LOGNAME' => $user, 'LANG' => 'C', 'SSLPLUGIN_DA_API' => $url, 'SSLPLUGIN_MAIL_FROM' => $from],
    );
    unset($url);
    if (!is_resource($process)) {
        continue;
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out      = '';
    $err      = '';
    $deadline = microtime(true) + SP_TIMEOUT;
    while (true) {
        $out .= (string)stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2], 4096);
        if (strlen($out) > 262144) {
            $out = '';
            proc_terminate($process, 9);
            break;
        }
        if (!proc_get_status($process)['running']) {
            $out .= (string)stream_get_contents($pipes[1]);
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process, 9);
            $out = '';
            Plugin::log('user ' . $user . ': the job took too long and was stopped', 'error');
            break;
        }
        usleep(50000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    $report = json_decode($out, true);
    if (!is_array($report)) {
        Plugin::log('user ' . $user . ': no usable report' . (trim($err) !== '' ? ': ' . substr(trim($err), 0, 300) : ''), 'error');
        continue;
    }
    $rows = Index::clean($report);
    if ($rows === []) {
        unset($accounts[$user]);
    } else {
        $accounts[$user] = $rows;
    }
    if (!empty($report['ran'])) {
        Plugin::log('user ' . $user . ': ' . count($rows) . ' certificate(s) checked');
    }
    foreach (array_slice((array)($report['handed_back'] ?? []), 0, 50) as $slot) {
        if (is_string($slot) && preg_match('/^[a-z0-9.-]{1,253}$/', $slot) === 1) {
            Plugin::log('user ' . $user . ': ' . $slot . " handed back to DirectAdmin's own certificates (no certificate of the plugin needs it any more)");
        }
    }
}

if ($only === '' && $jobs) {
    $accounts = array_intersect_key($accounts, $seen);
}
ksort($accounts);
Index::write($accounts, Plugin::INDEX);
@chmod(Plugin::INDEX, 0600);
resellerFiles($accounts);
flock($lock, LOCK_UN);
exit(0);

/**
 * A reseller sees the certificates of its own account and of the accounts it created (reseller/index.html, which
 * runs as the reseller and can read nothing of root's). One file per reseller in data/resellers/, the same format as
 * data/index.json, owned by that reseller and readable by it alone. Files of resellers with nothing left are removed.
 *
 * @param array<string,array<int,array<string,mixed>>> $accounts
 */
function resellerFiles(array $accounts): void
{
    $reseller = static function (string $user): bool {
        return Api::validUser($user) && preg_match('/^usertype=reseller$/m', (string)@file_get_contents(Plugin::USERS . '/' . $user . '/user.conf')) === 1;
    };
    $by = [];
    foreach ($accounts as $account => $rows) {
        $account = (string)$account;
        if (!Api::validUser($account)) {
            continue;
        }
        if ($reseller($account)) {
            $by[$account][$account] = $rows;
        }
        $creator = preg_match('/^creator=(.+)$/m', (string)@file_get_contents(Plugin::USERS . '/' . $account . '/user.conf'), $m) === 1 ? trim($m[1]) : '';
        if ($creator !== $account && $reseller($creator)) {
            $by[$creator][$account] = $rows;
        }
    }
    $folder = Plugin::DATA . '/resellers';
    @mkdir($folder, 0711, true);
    @chown($folder, 0);
    @chmod($folder, 0711);
    foreach ($by as $name => $rows) {
        $owner = posix_getpwnam((string)$name);
        if ($owner === false || (int)$owner['uid'] === 0) {
            unset($by[$name]);
            continue;
        }
        ksort($rows);
        $file = $folder . '/' . $name . '.json';
        $temp = $file . '.new';
        @unlink($temp);
        if (!Index::write($rows, $temp)) {
            continue;
        }
        // owned by the reseller before it gets its place: never a moment where another user could read it
        @chown($temp, (int)$owner['uid']);
        @chmod($temp, 0600);
        @rename($temp, $file);
    }
    foreach (glob($folder . '/*.json') ?: [] as $file) {
        if (!isset($by[basename($file, '.json')])) {
            @unlink($file);
        }
    }
}
