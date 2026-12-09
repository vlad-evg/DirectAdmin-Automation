<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * The websites of ONE DirectAdmin user, as DirectAdmin lists them for that user (the API answers only with the
 * user's own domains). Every website is one certificate slot in DirectAdmin's TLS settings (a "cert id"):
 *
 *   main_domain / addon_domain   the domain itself, also serves its www name; folder domains/<d>/public_html
 *   sub_domain                   shop.example.com; its own folder, which DirectAdmin lists. DirectAdmin serves no
 *                                www name for it, but certificate authorities add www.shop.example.com to a
 *                                single-name order on their own; that name counts as the subdomain's (its file goes
 *                                into the subdomain's folder), so the customer is never asked to act on it
 *   alias                        a domain pointer shown as the same site (alias); www included; the domain's folder
 *   redirect                     a domain pointer that redirects to the domain; www included; no folder, because
 *                                every address (/.well-known/ too) answers with a redirect, so only DNS proves it
 *
 * Each row also names the domain the slot belongs to ("parent"): DirectAdmin's TLS API and its ACME skip list
 * live under that domain.
 */
final class Domains implements \SslPlugin\Panel\Domains
{
    public const MAIN     = 'main_domain';
    public const ADDON    = 'addon_domain';
    public const SUB      = 'sub_domain';
    public const ALIAS    = 'alias';
    public const REDIRECT = 'redirect';
    /** the server's host name, for the administrator account chosen on the administrator's page (Hostname) */
    public const HOSTNAME = Hostname::TYPE;

    /** Types that have a DNS zone of their own in DirectAdmin. */
    private const ZONES = [self::MAIN, self::ADDON, self::ALIAS, self::REDIRECT];

    /** @var array<int,array{name:string,type:string,root:string,parent:string}>|null */
    private ?array $cache = null;

    /** @var array<string,mixed>|null */
    private ?array $config = null;

    public function __construct(private readonly Api $api, private readonly string $home)
    {
    }

    /**
     * The user's default domain first, then the rest by name.
     *
     * @return array<int,array{name:string,type:string,root:string,parent:string}>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $answer = $this->api->json('GET', '/api/domain-tls/domains');
        if ($answer['status'] !== 200 || !is_array($answer['data'])) {
            throw new ApiException('The list of your domains could not be read from DirectAdmin.');
        }
        $main = self::plain((string)($this->userConfig()['domain'] ?? ''));
        $rows = [];
        foreach ($answer['data'] as $row) {
            $name = is_array($row) ? self::plain((string)($row['domain'] ?? '')) : '';
            if (!self::validName($name) || isset($rows[$name]) || strtolower((string)($row['username'] ?? '')) !== $this->api->user) {
                continue;
            }
            $rows[$name] = [
                'name'   => $name,
                'type'   => $name === $main ? self::MAIN : self::ADDON,
                'root'   => $this->home . '/domains/' . $name . '/public_html',
                'parent' => $name,
            ];
        }
        foreach (array_keys($rows) as $domain) {
            foreach ($this->subdomains($domain) as $name => $root) {
                $rows[$name] ??= ['name' => $name, 'type' => self::SUB, 'root' => $root, 'parent' => $domain];
            }
            foreach ($this->pointers($domain) as $name => $alias) {
                $rows[$name] ??= [
                    'name'   => $name,
                    'type'   => $alias ? self::ALIAS : self::REDIRECT,
                    'root'   => $alias ? $rows[$domain]['root'] : '',
                    'parent' => $domain,
                ];
            }
        }
        // the server's own certificate: only for the account that orders it, and only while no user has a website
        // of that name (then that website is the one the name belongs to)
        $hostname = Hostname::forUser($this->api->user);
        if ($hostname !== '' && !isset($rows[$hostname])) {
            $rows[$hostname] = ['name' => $hostname, 'type' => self::HOSTNAME, 'root' => Hostname::ROOT, 'parent' => $hostname];
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$a['type'] !== self::MAIN, $a['name']] <=> [$b['type'] !== self::MAIN, $b['name']]);

        return $this->cache = $rows;
    }

    /** @return string[] */
    public function names(): array
    {
        return array_column($this->all(), 'name');
    }

    /** @return string[] the names that are DNS zones in DirectAdmin (domains and pointers, not subdomains) */
    public function zones(): array
    {
        return array_values(array_column(array_filter($this->all(), static fn (array $d): bool => in_array($d['type'], self::ZONES, true)), 'name'));
    }

    /**
     * The website a certificate name belongs to: the website itself, its www name or its wildcard, or for the
     * mail name of a domain (mail.<domain>) that domain. Null otherwise.
     *
     * @return array{name:string,type:string,root:string,parent:string}|null
     */
    public function owner(string $certificateName): ?array
    {
        $name = self::plain($certificateName);
        $base = str_starts_with($name, '*.') ? substr($name, 2) : $name;
        foreach ($this->all() as $domain) {
            if ($domain['name'] === $base) {
                return $domain;
            }
        }
        if (!str_starts_with($name, '*.') && str_starts_with($name, 'www.')) {
            foreach ($this->all() as $domain) {
                if ($domain['name'] === substr($name, 4)) {
                    return $domain;
                }
            }
        }
        if (in_array($name, $this->extraNames(), true)) {
            foreach ($this->all() as $domain) {
                if ($domain['name'] === substr($name, 5)) {
                    return $domain;
                }
            }
        }

        return null;
    }

    /**
     * A name no validation file can prove: a redirecting domain pointer (and its www name) answers every address
     * with a redirect to its domain. The core then proves it with a DNS record when the customer left the method
     * to the plugin.
     */
    public function provenByDnsOnly(string $name): bool
    {
        return ($this->owner($name)['type'] ?? '') === self::REDIRECT || in_array(self::plain($name), $this->extraNames(), true);
    }

    /**
     * Names that are no website of their own but can be added to a multi-name order of a domain: mail.<domain> of
     * every main and addon domain (unless the user made a subdomain of that name). DirectAdmin's mail server picks
     * its certificate by name (mail_sni, /etc/virtual/snidomains lists every name of the domain's certificate), so
     * mail clients get the domain's certificate once it covers mail.<domain>. No website answers there, so such a
     * name is always proven with a DNS record.
     *
     * @return string[]
     */
    public function extraNames(): array
    {
        $websites = $this->names();
        $out      = [];
        foreach ($this->all() as $domain) {
            if (in_array($domain['type'], [self::MAIN, self::ADDON], true) && !in_array('mail.' . $domain['name'], $websites, true)) {
                $out[] = 'mail.' . $domain['name'];
            }
        }

        return $out;
    }

    /** The domain whose TLS settings hold the slot of this website ('' when it is not one of the user's). */
    public function parentOf(string $site): string
    {
        $site = self::plain($site);
        foreach ($this->all() as $domain) {
            if ($domain['name'] === $site) {
                return $domain['parent'];
            }
        }

        return '';
    }

    /** The e-mail address the user has set in DirectAdmin, '' when none. */
    public function contactEmail(): string
    {
        $email = trim((string)($this->userConfig()['email'] ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
    }

    /**
     * The subdomains of one domain with their folders. A folder DirectAdmin reports that is not a plain path
     * below the user's home falls back to the classic place (public_html/<sub> of the domain).
     *
     * @return array<string,string> name => folder
     */
    private function subdomains(string $domain): array
    {
        try {
            $data = $this->api->command('CMD_SUBDOMAIN', ['domain' => $domain, 'ipp' => '1000'], false);
        } catch (ApiException $e) {
            return [];
        }
        $out = [];
        foreach ((array)($data['subdomains'] ?? []) as $key => $row) {
            if ($key === 'info' || !is_array($row)) {
                continue;
            }
            $label = strtolower(trim((string)($row['subdomain_name'] ?? '')));
            $name  = $label . '.' . $domain;
            if ($label === '' || !self::validName($name)) {
                continue;
            }
            $out[$name] = self::folder($this->home, (string)($row['public_html'] ?? ''))
                ?? $this->home . '/domains/' . $domain . '/public_html/' . $label;
        }

        return $out;
    }

    /** @return array<string,bool> pointer name => true for an alias, false for a redirect */
    private function pointers(string $domain): array
    {
        try {
            $data = $this->api->command('CMD_DOMAIN_POINTER', ['domain' => $domain, 'ipp' => '1000'], false);
        } catch (ApiException $e) {
            return [];
        }
        $out = [];
        foreach ((array)($data['domain_pointers'] ?? []) as $key => $row) {
            if ($key === 'info' || !is_array($row)) {
                continue;
            }
            $name = self::plain((string)($row['domain_pointer'] ?? ''));
            if (self::validName($name)) {
                $out[$name] = strtolower((string)($row['type'] ?? '')) === 'alias';
            }
        }

        return $out;
    }

    /** A folder DirectAdmin gives relative to the home ("/domains/x/public_html"), in full; null when unusable. */
    private static function folder(string $home, string $relative): ?string
    {
        $relative = '/' . trim(str_replace('\\', '/', $relative), '/');
        if ($relative === '/' || preg_match('#(^|/)\.\.?(/|$)#', $relative) === 1 || preg_match('/[\x00-\x1f]/', $relative) === 1) {
            return null;
        }

        return rtrim($home, '/') . $relative;
    }

    /** @return array<string,mixed> */
    private function userConfig(): array
    {
        if ($this->config === null) {
            try {
                $this->config = $this->api->command('CMD_API_SHOW_USER_CONFIG', [], false);
            } catch (ApiException $e) {
                $this->config = [];
            }
        }

        return $this->config;
    }

    private static function validName(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $name) === 1;
    }

    private static function plain(string $name): string
    {
        return rtrim(strtolower(trim($name)), '.');
    }
}
