<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Panel\PanelName;

/**
 * Where the plugin lives in DirectAdmin and what it tells the shared core about the panel.
 *
 *   /usr/local/directadmin/plugins/sslplugin/
 *     plugin.conf          DirectAdmin's plugin entry (version)
 *     user/ admin/         the pages (run as the user / as root)
 *     bin/                 scheduler (root, cron) and job (as each user)
 *     hooks/               DirectAdmin events that start a run for one user
 *     core/                the shared core with this adapter (core/src/DirectAdmin)
 *     data/                config.json (readable by the pages), index.json and job.log (root only)
 */
final class Plugin
{
    public const ID      = 'sslplugin';
    public const DIR     = '/usr/local/directadmin/plugins/' . self::ID;
    public const DATA    = self::DIR . '/data';
    public const CONFIG  = self::DATA . '/config.json';
    public const INDEX   = self::DATA . '/index.json';
    public const LOG     = self::DATA . '/job.log';
    public const PHP     = '/usr/local/bin/php';
    public const DA      = '/usr/local/directadmin/directadmin';
    public const USERS   = '/usr/local/directadmin/data/users';

    public static function boot(): void
    {
        PanelName::set('DirectAdmin');
        PanelName::setKeyPlace('under SSL Certificates, pasted together with its certificate (DirectAdmin takes no key on its own)');
    }

    /** Version of the plugin, from plugin.conf. */
    public static function version(): string
    {
        $conf = @file_get_contents(self::DIR . '/plugin.conf');

        return is_string($conf) && preg_match('/^version=([0-9A-Za-z.+-]+)$/m', $conf, $m) ? $m[1] : 'unknown';
    }

    /**
     * The request of a plugin page: DirectAdmin passes it in the environment (QUERY_STRING, POST,
     * REQUEST_METHOD). Standard input is never read: DirectAdmin keeps it open and a read would wait forever.
     *
     * @return array{0:string,1:array<string,mixed>,2:array<string,mixed>} method, query, form
     */
    public static function request(): array
    {
        parse_str((string)getenv('QUERY_STRING'), $query);
        parse_str((string)getenv('POST'), $post);
        $method = strtoupper((string)(getenv('REQUEST_METHOD') ?: 'GET'));

        return [$method === 'POST' ? 'POST' : 'GET', $query, $post];
    }

    /** One line in the plugin's log (root only); $kind is run or error. */
    public static function log(string $line, string $kind = 'run'): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        @mkdir(self::DATA, 0755, true);
        $text = gmdate('Y-m-d H:i:s') . ' ' . ($kind === 'error' ? 'error' : 'run') . ' ' . preg_replace('/[\x00-\x1f]+/', ' ', $line) . "\n";
        @file_put_contents(self::LOG, $text, FILE_APPEND | LOCK_EX);
        @chmod(self::LOG, 0600);
        if (@filesize(self::LOG) > 2097152) {
            @rename(self::LOG, self::LOG . '.1');
        }
    }

    /** @return array<int,array{time:string,kind:string,text:string}> the last lines of the log, newest first */
    public static function tail(int $lines): array
    {
        $out = [];
        foreach (array_reverse(array_slice(@file(self::LOG, FILE_IGNORE_NEW_LINES) ?: [], -$lines)) as $line) {
            if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) ([a-z]+) (.*)$/', $line, $m) === 1) {
                $out[] = ['time' => $m[1], 'kind' => $m[2], 'text' => $m[3]];
            }
        }

        return $out;
    }
}
