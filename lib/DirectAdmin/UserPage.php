<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Config;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Panel\WebLook;
use SslPlugin\Store\AccountStore;
use SslPlugin\Support\ActivityLog;
use SslPlugin\Store\ServerId;
use SslPlugin\View\View;
use SslPlugin\Web\App;
use SslPlugin\Web\FormGuard;

/**
 * The user side's two page files share this: user/index.html (the page inside DirectAdmin's frame) and
 * user/index.raw (sends a certificate file instead of a page; DirectAdmin puts no frame around a .raw file and takes
 * the HTTP headers from what it prints). Both run as the logged-in user with the request in the environment.
 */
final class UserPage
{
    public const PAGE = 'index.html';
    public const RAW  = 'index.raw';

    public readonly string $core;
    public readonly Config $config;
    public readonly FormGuard $guard;
    public readonly View $view;
    public readonly string $method;
    /** @var array<string,mixed> */
    public readonly array $query;
    /** @var array<string,mixed> */
    public readonly array $post;

    private ?App $app = null;

    public function __construct()
    {
        Plugin::boot();
        $this->core   = dirname(__DIR__, 2);
        $this->config = Config::load(Plugin::CONFIG);
        // forms are tied to this login session: DirectAdmin's session key is known only to this session
        $this->guard  = new FormGuard((string)getenv('SESSION_KEY'), (string)getenv('USERNAME'));
        $this->view   = new View($this->core . '/templates', ['self' => self::PAGE, 'guard' => $this->guard]);
        [$method, $query, $post] = Plugin::request();
        $this->method = $method;
        $this->query  = $query;
        $this->post   = $post;
    }

    /** @throws \RuntimeException when run as root */
    public function app(): App
    {
        if ($this->app !== null) {
            return $this->app;
        }
        if (posix_geteuid() === 0) {
            throw new \RuntimeException('The user page never runs as root.');
        }
        $account = posix_getpwuid(posix_geteuid());
        $home    = (string)($account['dir'] ?? '');
        $store   = new AccountStore($home, ServerId::current());
        $panel   = new Panel(Api::fromPage(), $home, $store->directory());
        $this->app = new App($store, new Client(new CurlTransport(), $this->config->environment(), (new ActivityLog($store->directory()))->gateway(...)), $this->config, $this->guard, $this->view, $panel, WebLook::fetch(...));
        $this->app->offersDownloads = true; // the download forms post to index.raw, see pointDownloads()
        $this->panel = $panel;

        return $this->app;
    }

    private ?Panel $panel = null;

    /**
     * The request as the core gets it. A redirecting domain pointer cannot show a validation file (every address of
     * it redirects), so when it is the certificate's domain and the customer left the method to the plugin, it is
     * proven with a DNS record. (The core does the same by itself for extra names through Domains::provenByDnsOnly.)
     *
     * @return array<string,mixed>
     */
    public function post(): array
    {
        $post = $this->post;
        $this->app();
        if ($this->method === 'POST' && ($this->query['page'] ?? '') === 'configure' && in_array((string)($post['proof'] ?? 'auto'), ['', 'auto'], true)
            && is_string($post['domain'] ?? null) && $this->panel?->domains()->provenByDnsOnly($post['domain'])) {
            $post['proof'] = 'dns';
        }

        return $post;
    }

    /**
     * The core's download forms post to the page itself; on DirectAdmin that page sits inside DirectAdmin's frame,
     * which cannot carry a file, so they post to index.raw instead (same folder, same session).
     */
    public static function pointDownloads(string $html): string
    {
        return str_replace(
            'action="' . View::e(self::PAGE . '?page=download&'),
            'action="' . View::e(self::RAW . '?page=download&'),
            $html,
        );
    }

    /** The certificate's page as a whole document, for index.raw when no file could be made. */
    public function document(string $content): string
    {
        $accent = $this->config->accentColour();

        return "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
            . '<title>SSL Certificates</title><style>' . (string)@file_get_contents($this->core . '/assets/sslplugin.css')
            . "\nbody{margin:0;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}.sp{max-width:1100px;margin:0 auto;padding:16px}</style></head><body>"
            . '<div class="sp"' . ($accent !== '' ? ' style="--sp-accent:' . View::e($accent) . '"' : '') . '>'
            . '<p class="sp-small"><a href="' . View::e(self::PAGE) . '">&larr; Back to SSL Certificates</a></p>'
            . self::pointDownloads($content) . '</div></body></html>';
    }
}
