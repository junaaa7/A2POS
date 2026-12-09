<?php

namespace App\Domain\License;

use App\Models\License;

class LicenseKeyGenerator
{
    // Menghindari karakter ambigu: 0, O, 1, I
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function generate(): string
    {
        $alphabetLen = strlen(self::ALPHABET);

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $bytes = random_bytes(16);
            $chars = '';
            for ($i = 0; $i < 16; $i++) {
                $chars .= self::ALPHABET[ord($bytes[$i]) % $alphabetLen];
            }

            $key = sprintf(
                'A2POS-%s-%s-%s-%s',
                substr($chars, 0, 4),
                substr($chars, 4, 4),
                substr($chars, 8, 4),
                substr($chars, 12, 4)
            );

            $exists = License::withoutGlobalScopes()->where('license_key', $key)->exists();
            if (!$exists) {
                return $key;
            }
        }

        throw new \RuntimeException('Gagal menghasilkan license key unik.');
    }
}
