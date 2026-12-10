<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Branding\Logo;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;

/**
 * The administrator's pages (Extra Features → SSL Certificates at admin level, run as root):
 *   ?page=          every user's certificates, from the overview the scheduler keeps; POST do=run starts a run;
 *                   POST do=hostname_on / hostname_off: the server certificate is ordered from this administrator's
 *                   account / from nobody (Hostname)
 *   ?page=settings  test mode, branding, links, alert e-mails (the same checks as the cPanel and Plesk plugins)
 *   ?page=log       what the background runs did lately
 *   ?page=update    the signed self-update: a newer version, POST do=check / install / rollback (run in the background)
 */
final class AdminApp
{
    /** @param string $user the administrator who opened the page */
    public function __construct(private readonly FormGuard $guard, private readonly View $view, private readonly string $user = '')
    {
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     */
    public function handle(string $method, array $query, array $post): string
    {
        return match ($query['page'] ?? '') {
            'settings' => $this->settings($method, $post),
            'log'      => $this->view->render('directadmin/log', ['lines' => Plugin::tail(200), 'version' => Plugin::version()]),
            'update'   => $this->update($method, $post),
            default    => $this->overview($method, $post),
        };
    }

    /** @param array<string,mixed> $post */
    private function overview(string $method, array $post): string
    {
        $flash = null;
        $do    = (string)($post['do'] ?? '');
        if ($method === 'POST') {
            if (in_array($do, ['hostname_on', 'hostname_off'], true) && $this->guard->accepts('hostname', $method, $post)) {
                $flash = $this->hostname($do === 'hostname_on');
            } elseif ($do === 'run' && $this->guard->accepts('run', $method, $post)) {
                $flash = self::startRun()
                    ? ['tone' => 'success', 'title' => 'A run was started', 'text' => 'Every user is checked now. Reload this page in a minute to see the result.']
                    : ['tone' => 'danger', 'title' => 'The run could not be started', 'text' => 'The next scheduled run will do the same within ten minutes.'];
            } else {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            }
        }
        Hostname::refresh();
        $setting  = Hostname::setting();
        $overview = Overview::load(Plugin::INDEX);
        $rows     = [];
        foreach ($overview->rows as $row) {
            $rows[] = ['owner' => (string)$row['account']] + $row;
        }

        return $this->view->render('directadmin/overview', [
            'flash'     => $flash,
            'rows'      => $rows,
            'counts'    => $overview->counts,
            'writtenAt' => $overview->writtenAt,
            'scheduled' => is_file('/etc/cron.d/' . Plugin::ID),
            'sandbox'   => Settings::current(Plugin::CONFIG)['environment'] === 'sandbox',
            'version'   => Plugin::version(),
            'newVersion' => ($update = self::updater()->state())['available'] ? (string)$update['latest'] : '',
            'pages'     => '/CMD_PLUGINS/' . Plugin::ID . '/index.html',
            'hostname'  => [
                'name'      => $setting['name'] ?? Hostname::serverName(),
                'user'      => $setting['user'] ?? '',
                'me'        => $this->user,
                'installed' => Hostname::installed(),
            ],
        ]);
    }

    /** @return array{tone:string,title:string,text:string} */
    private function hostname(bool $on): array
    {
        if (!$on) {
            Hostname::disable();
            Plugin::log('server certificate: ' . $this->user . ' stopped ordering it from an account');

            return ['tone' => 'success', 'title' => 'The server certificate is no longer ordered from an account', 'text' => 'The certificate in place stays until something else replaces it. An order that is still running ends on its own.'];
        }
        try {
            Hostname::enable($this->user);
        } catch (\RuntimeException $e) {
            return ['tone' => 'danger', 'title' => 'Nothing was changed', 'text' => $e->getMessage()];
        }
        Plugin::log('server certificate: ordered from the account ' . $this->user . ' from now on');

        return ['tone' => 'success', 'title' => 'Ready', 'text' => 'Switch to your user level, open SSL Certificates, add the token and pick ' . (Hostname::setting()['name'] ?? 'the host name') . '.'];
    }

    /** @param array<string,mixed> $post */
    private function settings(string $method, array $post): string
    {
        $saved = Settings::current(Plugin::CONFIG);
        $state = ['values' => $saved, 'errors' => [], 'flash' => null, 'version' => Plugin::version(), 'logoUri' => Logo::dataUri(Plugin::DATA, $saved['logo'])];
        if ($method !== 'POST') {
            return $this->view->render('directadmin/settings', $state);
        }
        if (!$this->guard->accepts('settings', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'Nothing was saved', 'text' => 'The page was open for too long. Please check the form and save again.'];

            return $this->view->render('directadmin/settings', $state);
        }
        $checked = Settings::fromForm($post);
        // the logo: kept, taken away, or replaced by the picture the page sent as text (DirectAdmin passes no
        // uploaded files to plugin pages), checked and redrawn like any upload
        $checked['values']['logo'] = isset($post['logo_remove']) ? '' : $saved['logo'];
        $picture = null;
        $sent    = is_string($post['logo_data'] ?? null) ? trim($post['logo_data']) : '';
        if ($sent !== '') {
            $bytes = preg_match('#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$#', $sent, $m) === 1 ? base64_decode($m[2], true) : false;
            try {
                $picture = Logo::prepare(is_string($bytes) ? $bytes : '');
            } catch (\InvalidArgumentException $e) {
                $checked['errors']['logo'] = $bytes === false ? 'The picture did not arrive. Please choose it again.' : $e->getMessage();
            }
        }
        $name = '';
        $state['values'] = $checked['values'];
        $state['errors'] = $checked['errors'];
        if ($checked['errors'] !== []) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'Nothing was saved.'];
        } elseif ($picture !== null && ($name = Logo::store($picture['bytes'], $picture['extension'], Plugin::DATA)) === '') {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The logo could not be written.'];
        } elseif (!Settings::save(['logo' => $picture !== null ? $name : $checked['values']['logo']] + $checked['values'], Plugin::CONFIG)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The settings file could not be written.'];
        } else {
            // the user pages run as each user and read it: readable, written by root only
            @chmod(Plugin::CONFIG, 0644);
            $state['values']['logo'] = $picture !== null ? $name : $checked['values']['logo'];
            Logo::clean(Plugin::DATA, $state['values']['logo']);
            $state['logoUri'] = Logo::dataUri(Plugin::DATA, $state['values']['logo']);
            Plugin::log('settings saved (test mode ' . ($checked['values']['environment'] === 'sandbox' ? 'on' : 'off') . ')');
            $state['flash'] = ['tone' => 'success', 'title' => 'Settings saved', 'text' => 'They apply to every user from the next page view.'];
        }

        return $this->view->render('directadmin/settings', $state);
    }

    /** @param array<string,mixed> $post */
    private function update(string $method, array $post): string
    {
        $flash = null;
        if ($method === 'POST') {
            $do = (string)($post['do'] ?? '');
            if (!in_array($do, ['check', 'install', 'rollback'], true) || !$this->guard->accepts('update:' . $do, $method, $post)) {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            } elseif (self::updater()->state()['running']) {
                $flash = ['tone' => 'info', 'title' => 'An update is already running', 'text' => 'Reload this page in a minute.'];
            } elseif (!self::background('update.php', [$do])) {
                $flash = ['tone' => 'danger', 'title' => 'Nothing was started', 'text' => 'The update could not be started from this page. Run ' . Plugin::DIR . '/bin/update.php ' . $do . ' as root.'];
            } else {
                Plugin::log('update: ' . $do . ' started from the administrator page by ' . $this->user);
                if ($do === 'check') {
                    usleep(1500000); // usually done by now: the page shows the answer
                }
                $flash = match ($do) {
                    'check'   => ['tone' => 'success', 'title' => 'Looked for a new version', 'text' => 'If the answer is not shown yet, reload this page in a few seconds.'],
                    'install' => ['tone' => 'success', 'title' => 'The update was started', 'text' => 'It takes about a minute. Reload this page to see the result. The certificate pages keep working meanwhile.'],
                    default   => ['tone' => 'success', 'title' => 'Going back to the previous version', 'text' => 'It takes about a minute. Reload this page to see the result.'],
                };
            }
        }

        return $this->view->render('directadmin/update', [
            'flash'     => $flash,
            'state'     => self::updater()->state(),
            'automatic' => Settings::current(Plugin::CONFIG)['updates'] === 'auto',
            'signing'   => \SslPlugin\Update\Signature::available(),
        ]);
    }

    /** Only reads the state here: checks and installs run in bin/update.php */
    private static function updater(): Updater
    {
        $none = static fn (): never => throw new \LogicException('the page does not update');

        return new Updater($none, $none, $none);
    }

    /**
     * Starts a bin/ script as root in the background, detached from this page (an update replaces this page's own
     * files while it runs).
     *
     * @param string[] $args
     */
    private static function background(string $script, array $args): bool
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return false;
        }
        $command = 'exec ' . escapeshellarg(Plugin::PHP) . ' -n ' . escapeshellarg(Plugin::DIR . '/bin/' . $script) . ' ' . implode(' ', array_map('escapeshellarg', $args));
        $shell   = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : '';
        exec($shell . '/bin/sh -c ' . escapeshellarg($command) . ' </dev/null >/dev/null 2>&1 &', $out, $code);

        return $code === 0;
    }

    /** Starts the scheduler in the background, detached from this page. */
    private static function startRun(): bool
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return false;
        }
        $command = 'exec ' . escapeshellarg(Plugin::PHP) . ' -n ' . escapeshellarg(Plugin::DIR . '/bin/scheduler.php') . ' --now --sites';
        $shell   = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : '';
        exec($shell . '/bin/sh -c ' . escapeshellarg($command) . ' </dev/null >/dev/null 2>&1 &', $out, $code);
        Plugin::log('check of all customers started from the administrator page');

        return $code === 0;
    }
}
