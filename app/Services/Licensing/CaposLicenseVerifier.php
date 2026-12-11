<?php

namespace App\Services\Licensing;

use App\Models\LicensePublicKey;
use App\Models\LicenseSigningRequest;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class CaposLicenseVerifier
{
    public function verify(string $token, LicenseSigningRequest $request): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'CAPOS1'
            || $parts[1] === '' || $parts[2] === '') {
            throw new InvalidArgumentException('Invalid CAPOS1 token grammar.');
        }
        $payloadPart = $parts[1];
        $signaturePart = $parts[2];
        $payloadJson = $this->base64UrlDecode($payloadPart);
        $signature = $this->base64UrlDecode($signaturePart);
        $payload = json_decode($payloadJson, true);
        if (! is_array($payload)
            || ($payload['v'] ?? null) !== 1
            || ($payload['tier'] ?? null) !== 'PRO') {
            throw new InvalidArgumentException('Invalid license payload.');
        }
        if (($payload['store_uuid'] ?? null) !== $request->store_uuid) {
            throw new InvalidArgumentException('License store_uuid does not match the signing request.');
        }
        if (! isset($payload['issued_at'])) {
            throw new InvalidArgumentException('License issued_at is missing.');
        }
        try {
            $issuedAt = Carbon::parse((string) $payload['issued_at'])->utc();
        } catch (\Throwable) {
            throw new InvalidArgumentException('License issued_at is invalid.');
        }
        $expiresAt = null;
        if (array_key_exists('expires_at', $payload) && $payload['expires_at'] !== null) {
            try {
                $expiresAt = Carbon::parse((string) $payload['expires_at'])->utc();
            } catch (\Throwable) {
                throw new InvalidArgumentException('License expires_at is invalid.');
            }
            if ($expiresAt->lt($issuedAt)) {
                throw new InvalidArgumentException('License expires_at must not precede issued_at.');
            }
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new InvalidArgumentException('Invalid Ed25519 signature length.');
        }

        $signedBytes = 'CAPOS1.'.$payloadPart;
        $matchedKey = null;
        foreach (LicensePublicKey::query()
            ->whereIn('status', ['ACTIVE', 'VERIFY_ONLY'])
            ->orderByDesc('valid_from')
            ->get() as $key) {
            $publicKey = $this->base64Decode((string) $key->public_key_base64);
            if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                continue;
            }
            if (sodium_crypto_sign_verify_detached($signature, $signedBytes, $publicKey)) {
                $matchedKey = $key;
                break;
            }
        }
        if (! $matchedKey) {
            throw new InvalidArgumentException('License signature is invalid or the public key is retired.');
        }

        return [
            'key_id' => $matchedKey->key_id,
            'store_uuid' => $payload['store_uuid'],
            'licensee' => $payload['licensee'] ?? null,
            'issued_at' => $issuedAt->toIso8601String(),
            'expires_at' => $expiresAt?->toIso8601String(),
        ];
    }

    private function base64UrlDecode(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid base64url encoding.');
        }
        $base64 = strtr($value, '-_', '+/');
        $base64 .= str_repeat('=', (4 - (mb_strlen($base64) % 4)) % 4);
        $decoded = base64_decode($base64, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url encoding.');
        }

        return $decoded;
    }

    private function base64Decode(string $value): string
    {
        $decoded = base64_decode($value, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid public key encoding.');
        }

        return $decoded;
    }
}
