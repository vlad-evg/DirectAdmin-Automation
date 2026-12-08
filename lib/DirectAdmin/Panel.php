<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Cpanel\ProofFile;

/**
 * The shared core's view of DirectAdmin for ONE user. Built on a page from the user's session and in the
 * background job from a login key root asked DirectAdmin for; either way it runs as that user.
 *
 * Validation files use the core's home-bound file writer (it is panel-independent and only ever writes below the
 * user's home directory).
 */
final class Panel implements \SslPlugin\Panel\Panel
{
    private ?Domains $domains = null;
    private ?Sites $sites     = null;

    /**
     * @param string $home        the user's home directory
     * @param string $storeFolder the plugin's folder in it (~/.sslplugin)
     */
    public function __construct(private readonly Api $api, private readonly string $home, private readonly string $storeFolder)
    {
    }

    public function keys(string $label = ''): \SslPlugin\Panel\Keys
    {
        return new Keys($this->storeFolder, $this->sites(), $this->domains());
    }

    public function domains(): Domains
    {
        return $this->domains ??= new Domains($this->api, $this->home);
    }

    public function sites(): Sites
    {
        return $this->sites ??= new Sites($this->api);
    }

    public function proofFiles(): \SslPlugin\Panel\ProofFiles
    {
        return new ProofFile($this->home);
    }

    public function proofZones(): ProofZones
    {
        return new ProofZones($this->api, $this->domains());
    }
}
