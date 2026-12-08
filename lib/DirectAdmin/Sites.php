<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Order\CertBundle;

/**
 * The certificate DirectAdmin serves for a domain (and its www name, mail and the other service names that
 * DirectAdmin ties to the domain).
 *
 * Every install goes through DirectAdmin's TLS API with the ACME skip list switched on: since DirectAdmin 1.706
 * its own ACME (Let's Encrypt, ZeroSSL...) replaces any certificate it does not manage, an invalid one within
 * minutes and a valid one once 65% of its lifetime has passed. A domain on the skip list is left alone.
 */
final class Sites implements \SslPlugin\Panel\Sites
{
    public function __construct(private readonly Api $api)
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
        try {
            $answer = $this->api->json('GET', self::path($domain) . '/certs/' . rawurlencode($domain) . '/files');
        } catch (ApiException $e) {
            return null;
        }
        $data        = is_array($answer['data']) ? $answer['data'] : [];
        $certificate = trim((string)($data['cert'] ?? ''));
        if ($answer['status'] !== 200 || $certificate === '' || !empty($data['certData']['selfSigned'])) {
            return null;
        }
        $chain = array_values(array_filter(array_map(static fn ($c): string => trim((string)$c), (array)($data['chain'] ?? []))));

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
        $this->put($domain, $certificate, $key, $chain, true);
    }

    /** Puts back what current() returned, with the skip list as it was. */
    public function restore(string $domain, array $previous): bool
    {
        if (($previous['key'] ?? '') === '' || ($previous['certificate'] ?? '') === '') {
            return false;
        }
        try {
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
        try {
            $config = $this->acmeConfig($domain);
            if (empty($config['enabled'])) {
                return false;
            }
            $this->setSkipped($domain, false);
            $this->api->json('POST', self::path($domain) . '/provision-certs?nonblock=true');
        } catch (ApiException $e) {
            return false;
        }

        return true;
    }

    private function put(string $domain, string $certificate, string $key, string $chain, bool $skip): void
    {
        $domain = self::plain($domain);
        $body   = ['cert' => trim($certificate), 'key' => trim($key), 'chain' => self::split($chain)];
        $base   = self::path($domain) . '/certs/' . rawurlencode($domain) . '/files';

        $check = $this->api->json('PUT', $base . '?dry-run=true', $body);
        $this->refuseOnError($check, 'DirectAdmin did not accept the certificate');

        $save = $this->api->json('PUT', $base . ($skip ? '?update-acme-skiplist=true' : ''), $body);
        $this->refuseOnError($save, 'DirectAdmin could not install the certificate');
    }

    /** @param array{status:int,data:mixed} $answer */
    private function refuseOnError(array $answer, string $what): void
    {
        $data  = is_array($answer['data']) ? $answer['data'] : [];
        $error = (string)($data['error'] ?? '');
        if ($answer['status'] === 200 && $error === '' && !empty($data['certData']['matchesKey'] ?? true)) {
            return;
        }
        $reason = $error !== '' ? $error : (string)($data['type'] ?? $data['message'] ?? ('HTTP ' . $answer['status']));
        if ($answer['status'] === 404) {
            $reason = 'this domain is not one of yours in DirectAdmin';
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
        $answer = $this->api->json('GET', self::path($domain) . '/acme-config');
        if ($answer['status'] !== 200 || !is_array($answer['data'])) {
            throw new ApiException('The ACME settings of ' . $domain . ' could not be read.');
        }

        return $answer['data'];
    }

    private function setSkipped(string $domain, bool $skipped): void
    {
        $config = $this->acmeConfig($domain);
        $list   = array_values(array_filter((array)($config['skipDNSNames'] ?? []), static fn ($n): bool => strtolower((string)$n) !== $domain));
        if ($skipped) {
            $list[] = $domain;
        }
        $config['skipDNSNames'] = $list;
        $answer                 = $this->api->json('PUT', self::path($domain) . '/acme-config', $config);
        if ($answer['status'] >= 300) {
            throw new ApiException('The ACME settings of ' . $domain . ' could not be changed.');
        }
    }

    /** @return string[] one PEM per certificate */
    private static function split(string $chain): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $chain, $match);

        return array_map('trim', $match[0]);
    }

    private static function path(string $domain): string
    {
        return '/api/domain-tls/domains/' . rawurlencode($domain);
    }

    private static function plain(string $domain): string
    {
        return rtrim(strtolower(trim($domain)), '.');
    }
}
