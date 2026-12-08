<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Panel\ProofException;

/**
 * Validation records in DirectAdmin's DNS, through the user's own DNS management (CMD_API_DNS_CONTROL).
 *
 * A zone counts as "local" only when the internet really asks this server's DNS for it: the public NS records
 * of the zone must name one of the NS records DirectAdmin keeps in it. A domain whose DNS is elsewhere (a
 * registrar, Cloudflare, Route 53...) gets the record shown to the user instead; a record placed here would be
 * read by nobody.
 */
final class ProofZones implements \SslPlugin\Panel\ProofZones
{
    public const TYPES = ['TXT', 'CNAME'];

    /** @var array<string,array<int,array<string,string>>> */
    private array $records = [];

    /** @param \Closure(string):string[]|null $publicNs public NS names of a zone (tests) */
    public function __construct(private readonly Api $api, private readonly Domains $domains, private readonly ?\Closure $publicNs = null)
    {
    }

    /** @return array{zone:string,local:bool} */
    public function authority(string $name): array
    {
        $name = self::plain(str_starts_with($name, '*.') ? substr($name, 2) : $name);
        $zone = '';
        foreach ($this->domains->names() as $domain) {
            if (($name === $domain || str_ends_with($name, '.' . $domain)) && strlen($domain) > strlen($zone)) {
                $zone = $domain;
            }
        }
        if ($zone === '') {
            return ['zone' => '', 'local' => false];
        }
        try {
            $own = [];
            foreach ($this->zoneRecords($zone) as $record) {
                if ($record['type'] === 'NS') {
                    $own[] = self::plain($record['value']);
                }
            }
        } catch (ApiException $e) {
            return ['zone' => $zone, 'local' => false];
        }
        $public = $this->publicNs !== null ? ($this->publicNs)($zone) : self::lookupNs($zone);

        return ['zone' => $zone, 'local' => $own !== [] && array_intersect($own, array_map([self::class, 'plain'], $public)) !== []];
    }

    public function place(string $zone, string $host, string $type, string $value): void
    {
        [$zone, $host, $type, $value] = $this->checked($zone, $host, $type, $value);
        try {
            if ($this->find($zone, $host, $type, $value) !== null) {
                return;
            }
            $this->api->command('CMD_API_DNS_CONTROL', [
                'domain' => $zone,
                'action' => 'add',
                'type'   => $type,
                'name'   => self::relative($host, $zone),
                'value'  => $type === 'TXT' ? '"' . $value . '"' : $value . '.',
                'ttl'    => '300',
            ]);
        } catch (ApiException $e) {
            throw new ProofException('DirectAdmin could not add the DNS record. ' . $e->getMessage());
        }
        unset($this->records[$zone]);
    }

    public function remove(string $zone, string $host, string $type, string $value): void
    {
        try {
            [$zone, $host, $type, $value] = $this->checked($zone, $host, $type, $value);
            $record = $this->find($zone, $host, $type, $value);
            if ($record === null || ($record['combined'] ?? '') === '') {
                return;
            }
            $this->api->command('CMD_API_DNS_CONTROL', [
                'domain'                      => $zone,
                'action'                      => 'select',
                strtolower($type) . 'recs0'   => $record['combined'],
                'delete'                      => 'yes',
            ]);
            unset($this->records[$zone]);
        } catch (ApiException | ProofException $e) {
            // a leftover validation record harms nothing; it is tried again with the next cleanup
        }
    }

    /** @return array<string,string>|null */
    private function find(string $zone, string $host, string $type, string $value): ?array
    {
        foreach ($this->zoneRecords($zone) as $record) {
            if ($record['type'] !== $type || self::absolute($record['name'], $zone) !== $host) {
                continue;
            }
            $data = $type === 'TXT' ? trim($record['value'], '"') : self::plain($record['value']);
            if ($data === $value) {
                return $record;
            }
        }

        return null;
    }

    /** @return array<int,array<string,string>> */
    private function zoneRecords(string $zone): array
    {
        if (!isset($this->records[$zone])) {
            $data = $this->api->command('CMD_API_DNS_CONTROL', ['domain' => $zone], false);
            $rows = [];
            foreach ((array)($data['records'] ?? []) as $row) {
                if (is_array($row)) {
                    $rows[] = [
                        'type'     => strtoupper((string)($row['type'] ?? '')),
                        'name'     => (string)($row['name'] ?? ''),
                        'value'    => (string)($row['value'] ?? ''),
                        'combined' => (string)($row['combined'] ?? ''),
                    ];
                }
            }
            $this->records[$zone] = $rows;
        }

        return $this->records[$zone];
    }

    /** @return array{0:string,1:string,2:string,3:string} */
    private function checked(string $zone, string $host, string $type, string $value): array
    {
        $zone  = self::plain($zone);
        $host  = self::plain($host);
        $type  = strtoupper(trim($type));
        $value = trim($value);
        if ($type === 'CNAME') {
            $value = self::plain($value);
        }
        $label = '/^(?:\*\.)?(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?$/';
        if (!in_array($type, self::TYPES, true) || $zone === '' || !in_array($zone, $this->domains->names(), true)
            || !preg_match($label, $host) || ($host !== $zone && !str_ends_with($host, '.' . $zone))) {
            throw new ProofException('The certificate authority gave a DNS record the plugin does not accept.');
        }
        if ($value === '' || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f"\\\\]/', $value) || ($type === 'CNAME' && !preg_match($label, $value))) {
            throw new ProofException('The certificate authority gave a DNS record value the plugin does not accept.');
        }

        return [$zone, $host, $type, $value];
    }

    /** The name DirectAdmin's DNS form wants: relative to the zone, the zone itself with a final dot. */
    private static function relative(string $host, string $zone): string
    {
        return $host === $zone ? $zone . '.' : substr($host, 0, -strlen('.' . $zone));
    }

    /** A record name as DirectAdmin lists it ("www", "@", "example.com.") in full. */
    private static function absolute(string $name, string $zone): string
    {
        $name = strtolower(trim($name));
        if ($name === '' || $name === '@') {
            return $zone;
        }

        return str_ends_with($name, '.') ? self::plain($name) : self::plain($name) . '.' . $zone;
    }

    /** @return string[] */
    private static function lookupNs(string $zone): array
    {
        $rows = @dns_get_record($zone, DNS_NS);

        return is_array($rows) ? array_values(array_filter(array_map(static fn ($r): string => (string)($r['target'] ?? ''), $rows))) : [];
    }

    private static function plain(string $name): string
    {
        return rtrim(strtolower(trim($name)), '.');
    }
}
