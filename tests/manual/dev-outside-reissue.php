<?php

declare(strict_types=1);

/**
 * Development only, not in the package: replaces a certificate the way another system would, to try "replaced
 * somewhere else" on DirectAdmin. Run as the user who owns the certificate:
 *   runuser -u USER -- /usr/local/bin/php -n dev-outside-reissue.php PLUGIN_DIR RECORD [KEYFILE]
 * Asks for a new certificate of the record's order (same names, same validation) for a private key made here
 * and thrown away at once, so no key of this server fits what comes back. With KEYFILE the key is written there
 * (owner only) instead, to try "I uploaded the key". Test box and test orders only; the token and the key are never printed.
 */

use SslPlugin\Config;
use SslPlugin\DirectAdmin\Plugin;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Token;
use SslPlugin\Order\DomainState;
use SslPlugin\Order\Snapshot;
use SslPlugin\Panel\LocalCsr;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;

[$dir, $id, $keep] = [(string)($argv[1] ?? ''), (string)($argv[2] ?? ''), (string)($argv[3] ?? '')];
require $dir . '/core/src/Autoload.php';
Plugin::boot();
if (posix_geteuid() === 0) {
    fwrite(STDERR, "Run it as the user, not root.\n");
    exit(1);
}
$home   = (string)(posix_getpwuid(posix_geteuid())['dir'] ?? '');
$record = (new AccountStore($home, ServerId::current()))->read()->get($id);
if ($record === null) { // test box only: GoGetSSL test orders run on the production address with a sandbox account
    fwrite(STDERR, "No such certificate.\n");
    exit(1);
}
$api    = new Client(new CurlTransport(), Config::load(Plugin::CONFIG)->environment());
$token  = Token::parse($record->token);
$before = Snapshot::fromGateway($api->details($token));
$names  = $before->names() !== [] ? $before->names() : $record->names;
if ($before->stage !== Snapshot::STAGE_ISSUED || $names === []) {
    fwrite(STDERR, 'The order is not issued (' . $before->stage . ").\n");
    exit(1);
}
$method = static function (string $name) use ($before): string {
    $state = $before->domain($name);
    if (str_starts_with($name, '*.')) {
        return DomainState::METHOD_DNS;
    }

    return $state !== null && $state->method !== '' ? $state->method : DomainState::METHOD_HTTP;
};
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
openssl_pkey_export($key, $pem);
$rest = [];
foreach (array_slice($names, 1) as $name) {
    if ($name !== 'www.' . $names[0]) {
        $rest[] = ['name' => $name, 'validation_method' => $method($name)];
    }
}
$api->reissue($token, [
    'csr'                         => LocalCsr::build($pem, $names[0]),
    'common_name'                 => ['name' => $names[0], 'validation_method' => $method($names[0])],
    'existing_alternative_names'  => $rest,
    'submitted_alternative_names' => $rest,
]);
if ($keep !== '') {
    touch($keep);
    chmod($keep, 0600);
    file_put_contents($keep, $pem);
}
unset($pem, $key);
echo 'asked for a new certificate of ' . implode(', ', $names) . ' with a key that is ' . ($keep !== '' ? 'in ' . $keep : 'not kept') . "\n";
echo 'order is now: ' . Snapshot::fromGateway($api->details($token))->stage . "\n";
