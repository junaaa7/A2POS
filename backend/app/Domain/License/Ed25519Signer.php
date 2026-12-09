<?php

namespace App\Domain\License;

use RuntimeException;

class Ed25519Signer
{
    public function signPayload(array $payload, ?string $privateKeyBase64 = null): string
    {
        $keyB64 = $privateKeyBase64 ?? (string) config('a2pos.license.private_key');
        if ($keyB64 === '') {
            throw new RuntimeException('A2POS_LICENSE_PRIVATE_KEY belum dikonfigurasi. Jalankan php artisan a2pos:license-keygen --write.');
        }

        $secretKey = base64_decode($keyB64, true);
        if ($secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Format A2POS_LICENSE_PRIVATE_KEY tidak valid (harus 64 byte Ed25519 secret key dalam Base64).');
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $payloadB64Url = $this->base64UrlEncode($json);

        // Tandatangani bytes ASCII dari payloadB64Url agar 100% deterministik antara PHP dan TypeScript
        $signature = sodium_crypto_sign_detached($payloadB64Url, $secretKey);
        $signatureB64Url = $this->base64UrlEncode($signature);

        return "{$payloadB64Url}.{$signatureB64Url}";
    }

    public function verifyToken(string $token, ?string $publicKeyBase64 = null): ?array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2) {
            return null;
        }

        [$payloadB64Url, $signatureB64Url] = $parts;
        if ($payloadB64Url === '' || $signatureB64Url === '') {
            return null;
        }

        $publicKey = $this->resolvePublicKeyBinary($publicKeyBase64);
        if ($publicKey === null) {
            return null;
        }

        $signature = $this->base64UrlDecode($signatureB64Url);
        if ($signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        if (!sodium_crypto_sign_verify_detached($signature, $payloadB64Url, $publicKey)) {
            return null;
        }

        $json = $this->base64UrlDecode($payloadB64Url);
        if ($json === null) {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function resolvePublicKeyBinary(?string $publicKeyBase64): ?string
    {
        $pubB64 = $publicKeyBase64 ?? (string) config('a2pos.license.public_key');
        if ($pubB64 !== '') {
            $bin = base64_decode($pubB64, true);
            if ($bin !== false && strlen($bin) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                return $bin;
            }
        }

        // Fallback turunkan public key dari secret key jika hanya private key yang diset
        $privB64 = (string) config('a2pos.license.private_key');
        if ($privB64 !== '') {
            $privBin = base64_decode($privB64, true);
            if ($privBin !== false && strlen($privBin) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                return sodium_crypto_sign_publickey_from_secretkey($privBin);
            }
        }

        return null;
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $b64Url): ?string
    {
        $padded = strtr($b64Url, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
