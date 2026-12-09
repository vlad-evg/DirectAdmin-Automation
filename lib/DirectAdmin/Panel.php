<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * The shared core's view of DirectAdmin for ONE user. Built on a page from the user's session and in the
 * background job from a login key root asked DirectAdmin for; either way it runs as that user.
 *
 * Validation files use the core's home-bound file writer through ProofFiles (it only ever writes below the user's
 * home directory, and refuses redirecting pointers, which have no folder).
 */
final class Panel implements \SslPlugin\Panel\Panel
{
    private ?Domains $domains = null;
    private ?Sites $sites     = null;
    private ?SkipLedger $ledger = null;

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
        return $this->sites ??= new Sites($this->api, $this->domains(), $this->ledger());
    }

    /** The slots the plugin put on DirectAdmin's ACME skip list (see Handover). */
    public function ledger(): SkipLedger
    {
        return $this->ledger ??= new SkipLedger($this->storeFolder . '/da-skipped.json');
    }

    /** Hands slots no certificate of the plugin needs any more back to DirectAdmin's own certificates. */
    public function handover(): Handover
    {
        return new Handover($this->domains(), $this->sites(), $this->ledger());
    }

    public function proofFiles(): \SslPlugin\Panel\ProofFiles
    {
        return new ProofFiles($this->home);
    }

    public function proofZones(): ProofZones
    {
        return new ProofZones($this->api, $this->domains());
    }
}
