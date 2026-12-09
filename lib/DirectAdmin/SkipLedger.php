<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * Which certificate slots the plugin put on DirectAdmin's ACME skip list, and the fingerprint of the certificate
 * it installed there (~/.sslplugin/da-skipped.json, the user's own file, 0600).
 *
 * The skip list itself does not say who added an entry. This ledger lets the plugin give back only what it took:
 * a slot is handed back to DirectAdmin's own certificates only while the plugin's certificate is still the one in
 * place (see Handover).
 */
final class SkipLedger
{
    /** @var array<string,string>|null slot => fingerprint */
    private ?array $rows = null;

    public function __construct(private readonly string $file)
    {
    }

    /** @return array<string,string> slot => fingerprint of the certificate the plugin installed there */
    public function all(): array
    {
        if ($this->rows === null) {
            $data       = is_file($this->file) ? json_decode((string)@file_get_contents($this->file), true) : null;
            $this->rows = [];
            foreach (is_array($data['slots'] ?? null) ? $data['slots'] : [] as $slot => $fingerprint) {
                if (is_string($slot) && is_string($fingerprint) && $slot !== '') {
                    $this->rows[strtolower($slot)] = $fingerprint;
                }
            }
        }

        return $this->rows;
    }

    public function record(string $slot, string $fingerprint): void
    {
        $rows                    = $this->all();
        $rows[strtolower($slot)] = $fingerprint;
        $this->save($rows);
    }

    public function forget(string $slot): void
    {
        $rows = $this->all();
        if (!isset($rows[strtolower($slot)])) {
            return;
        }
        unset($rows[strtolower($slot)]);
        $this->save($rows);
    }

    /** @param array<string,string> $rows */
    private function save(array $rows): void
    {
        ksort($rows);
        $this->rows = $rows;
        if (!is_dir(dirname($this->file))) {
            return; // no store yet: nothing of the plugin's is installed
        }
        $temp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = (string)json_encode(['slots' => $rows], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (@file_put_contents($temp, $json, LOCK_EX) === false || !@chmod($temp, 0600) || !@rename($temp, $this->file)) {
            @unlink($temp);
        }
    }
}
