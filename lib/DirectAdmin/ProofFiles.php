<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Panel\ProofException;

/**
 * Validation files, written by the core's home-bound writer (it only ever writes below the user's home).
 *
 * A website without a folder is a domain pointer that redirects: DirectAdmin answers every address of it, the
 * validation folder too, with a redirect to the domain, so a file cannot prove it. Such a name is refused here
 * with a reason the customer can act on, instead of letting an empty folder name reach the writer.
 */
final class ProofFiles implements \SslPlugin\Panel\ProofFiles
{
    private readonly ProofFile $files;

    public function __construct(string $home)
    {
        $this->files = new ProofFile($home);
    }

    public function place(string $websiteFolder, string $fileName, string $content): string
    {
        if (trim($websiteFolder) === '') {
            throw new ProofException('This domain pointer redirects to its domain, so the certificate authority cannot read a validation file on it. Choose a DNS record as the proof for this name.');
        }

        return $this->files->place($websiteFolder, $fileName, $content);
    }

    public function remove(string $path): void
    {
        $this->files->remove($path);
    }
}
