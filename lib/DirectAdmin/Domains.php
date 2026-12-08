<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * The websites of ONE DirectAdmin user, as DirectAdmin lists them for that user (the API answers only with the
 * user's own domains). In DirectAdmin a certificate belongs to a domain and also serves its www name; that domain
 * is the website a certificate is installed on.
 *
 * Subdomains and domain pointers are not offered yet (0.2.0): their names are refused like any foreign name.
 */
final class Domains implements \SslPlugin\Panel\Domains
{
    /** @var array<int,array{name:string,type:string,root:string}>|null */
    private ?array $cache = null;

    public function __construct(private readonly Api $api, private readonly string $home)
    {
    }

    /**
     * The user's default domain first, then the rest by name.
     *
     * @return array<int,array{name:string,type:string,root:string}>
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
        $main = $this->mainDomain();
        $rows = [];
        foreach ($answer['data'] as $row) {
            $name = is_array($row) ? strtolower(trim((string)($row['domain'] ?? ''))) : '';
            if ($name === '' || isset($rows[$name]) || strtolower((string)($row['username'] ?? '')) !== $this->api->user) {
                continue;
            }
            $rows[$name] = [
                'name' => $name,
                'type' => $name === $main ? 'main_domain' : 'addon_domain',
                'root' => $this->home . '/domains/' . $name . '/public_html',
            ];
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$a['type'] !== 'main_domain', $a['name']] <=> [$b['type'] !== 'main_domain', $b['name']]);

        return $this->cache = $rows;
    }

    /** @return string[] */
    public function names(): array
    {
        return array_column($this->all(), 'name');
    }

    /**
     * The domain a certificate name belongs to: the domain itself, its www name or its wildcard. Null otherwise.
     *
     * @return array{name:string,type:string,root:string}|null
     */
    public function owner(string $certificateName): ?array
    {
        $name = strtolower(trim($certificateName));
        $base = str_starts_with($name, '*.') ? substr($name, 2) : $name;
        if (!str_starts_with($name, '*.') && str_starts_with($name, 'www.')) {
            $bare = substr($name, 4);
            foreach ($this->all() as $domain) {
                if ($domain['name'] === $bare) {
                    return $domain;
                }
            }
        }
        foreach ($this->all() as $domain) {
            if ($domain['name'] === $base) {
                return $domain;
            }
        }

        return null;
    }

    /** The e-mail address the user has set in DirectAdmin, '' when none. */
    public function contactEmail(): string
    {
        try {
            $config = $this->api->command('CMD_API_SHOW_USER_CONFIG', [], false);
        } catch (ApiException $e) {
            return '';
        }
        $email = trim((string)($config['email'] ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
    }

    private function mainDomain(): string
    {
        try {
            $config = $this->api->command('CMD_API_SHOW_USER_CONFIG', [], false);
        } catch (ApiException $e) {
            return '';
        }

        return strtolower(trim((string)($config['domain'] ?? '')));
    }
}
