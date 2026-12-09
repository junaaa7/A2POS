<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class GenerateLicenseKeypair extends Command
{
    protected $signature = 'a2pos:license-keygen {--write : Tulis kunci secara otomatis ke backend/.env dan public key saja ke frontend/.env}';

    protected $description = 'Generate pasangan kunci kriptografi Ed25519 untuk penandatanganan lisensi komersial A2POS';

    public function handle(): int
    {
        if (!extension_loaded('sodium')) {
            $this->error('Ekstensi PHP libsodium tidak tersedia.');
            return self::FAILURE;
        }

        $keypair = sodium_crypto_sign_keypair();
        $privateKey = base64_encode(sodium_crypto_sign_secretkey($keypair));
        $publicKey = base64_encode(sodium_crypto_sign_publickey($keypair));

        $this->info('=== Ed25519 License Keypair Berhasil Dibuat ===');
        $this->line("A2POS_LICENSE_PRIVATE_KEY={$privateKey}");
        $this->line("A2POS_LICENSE_PUBLIC_KEY={$publicKey}");
        $this->line("VITE_LICENSE_PUBLIC_KEY={$publicKey}");
        $this->warn('PERINGATAN: Jangan pernah menaruh A2POS_LICENSE_PRIVATE_KEY di frontend atau repository publik!');

        if ($this->option('write')) {
            $backendEnv = base_path('.env');
            $frontendEnv = realpath(base_path('../frontend')) ? base_path('../frontend/.env') : null;

            if (file_exists($backendEnv)) {
                $this->upsertEnvKey($backendEnv, 'A2POS_LICENSE_PRIVATE_KEY', $privateKey);
                $this->upsertEnvKey($backendEnv, 'A2POS_LICENSE_PUBLIC_KEY', $publicKey);
                $this->info("Berhasil menulis private & public key ke {$backendEnv}");
            } else {
                $this->warn("File {$backendEnv} tidak ditemukan.");
            }

            if ($frontendEnv && file_exists($frontendEnv)) {
                // HANYA public key yang ditulis ke frontend/.env!
                $this->upsertEnvKey($frontendEnv, 'VITE_LICENSE_PUBLIC_KEY', "\"{$publicKey}\"");
                $this->info("Berhasil menulis public key SAJA ke {$frontendEnv}");
            } else {
                $this->warn('File ../frontend/.env tidak ditemukan.');
            }
        }

        return self::SUCCESS;
    }

    private function upsertEnvKey(string $path, string $key, string $value): void
    {
        $contents = file_get_contents($path) ?: '';
        $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
        $replacement = "{$key}={$value}";

        if (preg_match($pattern, $contents)) {
            $contents = (string) preg_replace($pattern, $replacement, $contents);
        } else {
            $contents = rtrim($contents, "\r\n") . PHP_EOL . $replacement . PHP_EOL;
        }

        file_put_contents($path, $contents);
    }
}
