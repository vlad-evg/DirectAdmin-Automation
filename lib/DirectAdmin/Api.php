<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * Calls DirectAdmin's own API on this server, always as ONE user:
 *   - on a plugin page with the visitor's session (the cookie DirectAdmin hands to the page), so the page can do
 *     no more than the user could do in DirectAdmin;
 *   - in the background job with a login key root asked DirectAdmin for (`directadmin api-url --user=X`), passed
 *     to the job in its environment and never written anywhere.
 *
 * DirectAdmin answers another user's domain with 404, so a wrong domain can never reach someone else's data.
 */
final class Api
{
    private const TIMEOUT = 60;

    /**
     * @param string $base  https://127.0.0.1:2222 (no trailing slash)
     * @param array<int,string> $headers Cookie or Authorization header for every call
     */
    private function __construct(private readonly string $base, private readonly array $headers, public readonly string $user)
    {
    }

    /** On a plugin page: the logged-in user's own session. */
    public static function fromPage(): self
    {
        $id   = (string)getenv('SESSION_ID');
        $key  = (string)getenv('SESSION_KEY');
        $user = (string)getenv('USERNAME');
        $port = (int)(getenv('SERVER_PORT') ?: 2222);
        if ($id === '' || $key === '' || !self::validUser($user)) {
            throw new ApiException('The DirectAdmin session was not found.');
        }

        return new self(self::local($port), ['Cookie: session=' . $id . '; key=' . $key], $user);
    }

    /**
     * In the background job: the URL `directadmin api-url` printed (https://user:key@host:port).
     * Only the user and the key are taken from it; the call always goes to this server itself.
     */
    public static function fromUrl(string $url): self
    {
        $part = parse_url(trim($url));
        $user = rawurldecode((string)($part['user'] ?? ''));
        $key  = rawurldecode((string)($part['pass'] ?? ''));
        if (!is_array($part) || !self::validUser($user) || $key === '') {
            throw new ApiException('The DirectAdmin login key for the background job is missing.');
        }

        return new self(self::local((int)($part['port'] ?? 2222)), ['Authorization: Basic ' . base64_encode($user . ':' . $key)], $user);
    }

    public static function validUser(string $user): bool
    {
        return preg_match('/^[a-z][a-z0-9]{0,15}$/', $user) === 1;
    }

    /**
     * A call to the JSON API (/api/...).
     *
     * @param array<string,mixed>|null $body sent as JSON
     * @return array{status:int,data:mixed}
     * @throws ApiException when DirectAdmin cannot be reached
     */
    public function json(string $method, string $path, ?array $body = null): array
    {
        $headers = $this->headers;
        $payload = null;
        if ($body !== null) {
            $payload   = (string)json_encode($body, JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        [$status, $raw] = $this->send($method, $path, $headers, $payload);

        return ['status' => $status, 'data' => $raw === '' ? null : json_decode($raw, true)];
    }

    /**
     * A call to the older command API (CMD_API_...), answered in JSON.
     *
     * @param array<string,string> $fields
     * @return array<string,mixed>
     * @throws ApiException with DirectAdmin's reason when it refuses
     */
    public function command(string $command, array $fields, bool $post = true): array
    {
        $fields['json'] = 'yes';
        $query          = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        $headers        = $this->headers;
        if ($post) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        [$status, $raw] = $this->send($post ? 'POST' : 'GET', '/' . $command . ($post ? '' : '?' . $query), $headers, $post ? $query : null);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new ApiException('DirectAdmin gave an answer the plugin cannot read (' . $command . ', HTTP ' . $status . ').');
        }
        if (isset($data['error']) && (string)$data['error'] !== '' && (string)$data['error'] !== '0') {
            $reason = trim((string)($data['result'] ?? $data['details'] ?? $data['error']));
            throw new ApiException('DirectAdmin refused the request: ' . ($reason !== '' ? $reason : 'no reason given') . '.');
        }

        return $data;
    }

    /**
     * @param array<int,string> $headers
     * @return array{0:int,1:string}
     */
    private function send(string $method, string $path, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new ApiException('PHP has no curl on this server.');
        }
        $curl = curl_init($this->base . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => array_merge($headers, ['Accept: application/json', 'Referer: ' . $this->base . '/']),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            // the call goes to this very server by its loopback address: its certificate names the host name,
            // never 127.0.0.1, so the name cannot be checked; nothing leaves the machine
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $raw    = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($curl);
        curl_close($curl);
        if ($raw === false || $status === 0) {
            throw new ApiException('DirectAdmin could not be reached on this server' . ($error !== '' ? ' (' . $error . ')' : '') . '.');
        }
        if ($status === 401 || $status === 403) {
            throw new ApiException('DirectAdmin did not accept the login (HTTP ' . $status . '). Please log in again.');
        }

        return [$status, (string)$raw];
    }

    private static function local(int $port): string
    {
        $port = $port > 0 && $port < 65536 ? $port : 2222;
        $ssl  = (string)getenv('SSL');

        return ($ssl === '0' ? 'http' : 'https') . '://127.0.0.1:' . $port;
    }
}
