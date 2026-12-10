<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Order\CertBundle;

/**
 * The certificate DirectAdmin serves for a website: a domain (with its www name, mail and the other service names
 * DirectAdmin ties to it), a subdomain or a domain pointer. Each is one certificate slot (cert id = the website's
 * name) in the TLS settings of the domain it belongs to; Domains::parentOf() names that domain.
 *
 * Every install goes through DirectAdmin's TLS API with the ACME skip list switched on: since DirectAdmin 1.706
 * its own ACME (Let's Encrypt, ZeroSSL...) replaces any certificate it does not manage, an invalid one within
 * minutes and a valid one once 65% of its lifetime has passed. A slot on the domain's skip list is left alone.
 *
 * The server's host name (Hostname) is no domain slot: it goes through DirectAdmin's server TLS API, and instead of
 * a skip list DirectAdmin's ACME for the host name is switched off ("skipped" = ACME off).
 */
final class Sites implements \SslPlugin\Panel\Sites
{
    public function __construct(private readonly Api $api, private readonly ?Domains $domains = null, private readonly ?SkipLedger $ledger = null)
    {
    }

    /**
     * What the domain serves now, complete enough to install it again, and whether DirectAdmin's ACME was told
     * to leave it alone.
     *
     * @return array{fingerprint:string,certificate:string,key:string,chain:string,skipped:bool}|null
     */
    public function current(string $domain): ?array
    {
        $domain = self::plain($domain);
        if ($this->isHostname($domain)) {
            return $this->serverCurrent();
        }
        try {
            $answer = $this->api->json('GET', $this->slot($domain) . '/files');
        } catch (ApiException $e) {
            return null;
        }
        $data        = is_array($answer['data']) ? $answer['data'] : [];
        $certificate = trim((string)($data['cert'] ?? ''));
        if ($answer['status'] !== 200 || $certificate === '' || !empty($data['certData']['selfSigned'])) {
            return null;
        }
        $chain = array_values(array_filter(array_map(static fn ($c): string => trim((string)$c), (array)($data['chain'] ?? []))));
        if ($chain !== [] && !$this->chainServed($domain)) {
            $chain = []; // DirectAdmin keeps an old chain file but does not serve it: the core then installs again with the chain
        }

        return [
            'fingerprint' => CertBundle::fingerprintOf($certificate),
            'certificate' => $certificate,
            'key'         => trim((string)($data['key'] ?? '')),
            'chain'       => implode("\n", $chain),
            'skipped'     => in_array($domain, $this->skipList($domain), true),
        ];
    }

    public function fingerprint(string $domain): string
    {
        return $this->current($domain)['fingerprint'] ?? '';
    }

    /**
     * Checks the files with DirectAdmin first (key matches, chain is complete), then saves them and puts the
     * domain on the ACME skip list in the same call.
     *
     * @throws ApiException with DirectAdmin's reason
     */
    public function install(string $domain, string $certificate, string $key, string $chain): void
    {
        if ($this->isHostname($domain)) {
            $this->serverPut($certificate, $key, $chain);
            $this->setServerAcme(false);
            $this->ledger?->record(self::plain($domain), CertBundle::fingerprintOf($certificate));

            return;
        }
        $this->put($domain, $certificate, $key, $chain, true);
        $this->ledger?->record(self::plain($domain), CertBundle::fingerprintOf($certificate));
    }

    /** Puts back what current() returned, with the skip list as it was. */
    public function restore(string $domain, array $previous): bool
    {
        if (($previous['key'] ?? '') === '' || ($previous['certificate'] ?? '') === '') {
            return false;
        }
        try {
            if ($this->isHostname($domain)) {
                $this->serverPut((string)$previous['certificate'], (string)$previous['key'], (string)($previous['chain'] ?? ''));
                $this->setServerAcme(empty($previous['skipped']));

                return true;
            }
            $this->put($domain, (string)$previous['certificate'], (string)$previous['key'], (string)($previous['chain'] ?? ''), (bool)($previous['skipped'] ?? false));
            if (empty($previous['skipped'])) {
                $this->setSkipped($domain, false);
            }
        } catch (ApiException $e) {
            return false;
        }

        return true;
    }

    /**
     * Gives the domain back to DirectAdmin's own ACME: takes it off the skip list and asks for a certificate now
     * (DirectAdmin's own check would do the same within minutes). Only when ACME is switched on for the domain;
     * otherwise the certificate stays as it is. True when handed over.
     */
    public function handBack(string $domain): bool
    {
        $domain = self::plain($domain);
        if ($this->isHostname($domain)) {
            return $this->serverHandBack();
        }
        try {
            $config = $this->acmeConfig($domain);
            if (empty($config['enabled'])) {
                return false;
            }
            $this->setSkipped($domain, false);
            $this->api->json('POST', $this->path($domain) . '/provision-certs?nonblock=true');
        } catch (ApiException $e) {
            return false;
        }

        return true;
    }

    private function put(string $domain, string $certificate, string $key, string $chain, bool $skip): void
    {
        $domain = self::plain($domain);
        $body   = ['cert' => trim($certificate), 'key' => trim($key), 'chain' => self::split($chain)];
        $base   = $this->slot($domain) . '/files';

        $check = $this->api->json('PUT', $base . '?dry-run=true', $body);
        $this->refuseOnError($check, 'DirectAdmin did not accept the certificate');

        $save = $this->api->json('PUT', $base . ($skip ? '?update-acme-skiplist=true' : ''), $body);
        $this->refuseOnError($save, 'DirectAdmin could not install the certificate');
    }

    private function isHostname(string $site): bool
    {
        $name = Hostname::forUser($this->api->user);

        return $name !== '' && $name === self::plain($site) && ($this->domains === null || in_array($name, $this->domains->names(), true)
            && ($this->domains->owner($name)['type'] ?? '') === Hostname::TYPE);
    }

    /** @return array{fingerprint:string,certificate:string,key:string,chain:string,skipped:bool}|null */
    private function serverCurrent(): ?array
    {
        try {
            $files  = $this->api->json('GET', '/api/server-tls/files');
            $status = $this->api->json('GET', '/api/server-tls/status');
        } catch (ApiException $e) {
            return null;
        }
        $data  = is_array($files['data']) ? $files['data'] : [];
        $pems  = self::split((string)($data['certificate'] ?? ''));
        if ($files['status'] !== 200 || $pems === []) {
            return null;
        }

        return [
            'fingerprint' => CertBundle::fingerprintOf($pems[0]),
            'certificate' => $pems[0],
            'key'         => trim((string)($data['key'] ?? '')),
            'chain'       => implode("\n", array_slice($pems, 1)),
            'skipped'     => empty(is_array($status['data']) ? ($status['data']['acmeEnabled'] ?? false) : false),
        ];
    }

    private function serverPut(string $certificate, string $key, string $chain): void
    {
        $body  = ['certificate' => implode("\n", array_merge([trim($certificate)], self::split($chain))) . "\n", 'key' => trim($key) . "\n"];
        $check = $this->api->json('PUT', '/api/server-tls/files?dry-run=true', $body);
        $this->refuseOnError($check, 'DirectAdmin did not accept the server certificate');
        $save = $this->api->json('PUT', '/api/server-tls/files', $body);
        $this->refuseOnError($save, 'DirectAdmin could not install the server certificate');
    }

    /** @return array<string,mixed> */
    private function serverAcme(): array
    {
        $answer = $this->api->json('GET', '/api/server-tls/acme-config');
        if ($answer['status'] !== 200 || !is_array($answer['data'])) {
            throw new ApiException('The ACME settings of the server certificate could not be read.');
        }

        return $answer['data'];
    }

    /** DirectAdmin's own ACME for the host name on or off (it would replace a certificate it does not manage). */
    private function setServerAcme(bool $on): void
    {
        $config = $this->serverAcme();
        if ((bool)($config['enabled'] ?? false) === $on) {
            return;
        }
        $config['enabled'] = $on;
        foreach ($config as $field => $value) {
            if ($value === [] && $field !== 'additionalDomains') {
                $config[$field] = new \stdClass(); // dnsEnvironment is a JSON object (see setSkipped)
            }
        }
        $answer = $this->api->json('PUT', '/api/server-tls/acme-config', $config);
        if ($answer['status'] >= 300) {
            throw new ApiException('The ACME settings of the server certificate could not be changed.');
        }
    }

    /**
     * Back to DirectAdmin's own certificate for the host name: only when its ACME was set up before (a provider is
     * chosen); then ACME is switched on and asked for a certificate now. Otherwise the certificate stays.
     */
    private function serverHandBack(): bool
    {
        try {
            if ((string)($this->serverAcme()['provider'] ?? '') === '') {
                return false;
            }
            $this->setServerAcme(true);
            $this->api->json('POST', '/api/server-tls/obtain');
        } catch (ApiException $e) {
            return false;
        }

        return true;
    }

    /** @param array{status:int,data:mixed} $answer */
    private function refuseOnError(array $answer, string $what): void
    {
        $data  = is_array($answer['data']) ? $answer['data'] : [];
        $error = (string)($data['error'] ?? '');
        // the domain API answers 200 with the certificate's data, the server TLS API 204 without a body
        if ($answer['status'] >= 200 && $answer['status'] < 300 && $error === '' && !empty($data['certData']['matchesKey'] ?? true)) {
            return;
        }
        $reason = $error !== '' ? $error : (string)($data['type'] ?? $data['message'] ?? ('HTTP ' . $answer['status']));
        if ($answer['status'] === 404) {
            $reason = 'this domain is not one of yours in DirectAdmin';
        }
        if ($error === 'untrusted') {
            // DirectAdmin installs only certificates that chain to a trusted root; a certificate of the test environment
            // (Sectigo's test root) never does, and DirectAdmin has no way to install it anyway
            $reason = 'it does not chain to a trusted root (certificates of the test environment do not, so DirectAdmin cannot install them)';
        }
        throw new ApiException($what . ': ' . strtolower(str_replace('_', ' ', $reason)) . '.');
    }

    /** @return string[] */
    private function skipList(string $domain): array
    {
        try {
            return array_map(static fn ($n): string => strtolower((string)$n), (array)($this->acmeConfig($domain)['skipDNSNames'] ?? []));
        } catch (ApiException $e) {
            return [];
        }
    }

    /** @return array<string,mixed> */
    private function acmeConfig(string $domain): array
    {
        $answer = $this->api->json('GET', $this->path($domain) . '/acme-config');
        if ($answer['status'] !== 200 || !is_array($answer['data'])) {
            throw new ApiException('The ACME settings of ' . $this->parent($domain) . ' could not be read.');
        }

        return $answer['data'];
    }

    private function setSkipped(string $domain, bool $skipped): void
    {
        $domain = self::plain($domain);
        $config = $this->acmeConfig($domain);
        $list   = array_values(array_filter((array)($config['skipDNSNames'] ?? []), static fn ($n): bool => strtolower((string)$n) !== $domain));
        if ($skipped) {
            $list[] = $domain;
        }
        $config['skipDNSNames'] = $list;
        // DirectAdmin sends dnsEnvironment as a JSON object; decoded into a PHP array an empty one would go back
        // as [] and DirectAdmin refuses the whole change (HTTP 400)
        foreach ($config as $field => $value) {
            if ($value === [] && $field !== 'skipDNSNames') {
                $config[$field] = new \stdClass();
            }
        }
        $answer = $this->api->json('PUT', $this->path($domain) . '/acme-config', $config);
        if ($answer['status'] >= 300) {
            throw new ApiException('The ACME settings of ' . $this->parent($domain) . ' could not be changed.');
        }
    }

    /** @return string[] one PEM per certificate */
    private static function split(string $chain): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $chain, $match);

        return array_map('trim', $match[0]);
    }

    /** The TLS settings of the domain the website belongs to. */
    private function path(string $site): string
    {
        return '/api/domain-tls/domains/' . rawurlencode($this->parent($site));
    }

    /** The website's own certificate slot. */
    private function slot(string $site): string
    {
        return $this->path($site) . '/certs/' . rawurlencode(self::plain($site));
    }

    /**
     * Whether DirectAdmin serves the domain's chain. A certificate pasted on DirectAdmin's own SSL page writes its
     * own SSLCertificateFile line into the domain's settings, and with "Use a CA certificate" off the website then
     * sends the certificate alone, while the JSON API still lists the old chain file. A certificate saved through
     * the JSON API leaves that line empty and is always served with its chain (its "CA certificate" switch reads
     * off as well, so the switch alone says nothing). Only main and addon domains have these settings; for the
     * rest, and whenever DirectAdmin does not answer, the JSON answer stands.
     */
    private function chainServed(string $domain): bool
    {
        $domain = self::plain($domain);
        if ($this->parent($domain) !== $domain) {
            return true;
        }
        try {
            $settings = $this->api->command('CMD_API_ADDITIONAL_DOMAINS', [], false)[$domain] ?? null;
            if (!is_array($settings) || trim((string)($settings['SSLCertificateFile'] ?? '')) === '') {
                return true;
            }
            $answer = $this->api->command('CMD_API_SSL', ['domain' => $domain, 'view' => 'cacert'], false);
        } catch (ApiException $e) {
            return true;
        }

        return ($answer['enabled'] ?? 'yes') !== 'no';
    }

    /** A website that is not in the user's list is asked for as a domain: DirectAdmin answers 404 if it is not one. */
    private function parent(string $site): string
    {
        $site   = self::plain($site);
        $parent = $this->domains?->parentOf($site) ?? '';

        return $parent !== '' ? $parent : $site;
    }

    private static function plain(string $domain): string
    {
        return rtrim(strtolower(trim($domain)), '.');
    }
}
