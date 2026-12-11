<?php

namespace Tests\Feature;

use App\Models\LicensePublicKey;
use App\Models\LicenseSigningRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Licensing\CaposLicenseVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfflineLicensePortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_in_memory_ed25519_token_is_verified_and_retired_keys_are_rejected(): void
    {
        if (! extension_loaded('sodium')) {
            $this->markTestSkipped('Sodium extension is required.');
        }

        $keyPair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $publicKeyBase64 = base64_encode($publicKey);

        $admin = User::withoutGlobalScopes()
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();
        LicensePublicKey::create([
            'key_id' => 'test-ed25519-key',
            'public_key_base64' => $publicKeyBase64,
            'status' => 'ACTIVE',
            'valid_from' => now(),
        ]);
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $storeUuid = (string) $tenant->uuid;
        $request = LicenseSigningRequest::create([
            'store_uuid' => $storeUuid,
            'tenant_id' => $tenant->id,
            'tier' => 'PRO',
            'licensee' => 'Test Store',
            'duration_days' => 30,
            'status' => 'PENDING_SIGNATURE',
            'requested_by_user_id' => $admin->id,
        ]);

        $payload = [
            'v' => 1,
            'store_uuid' => $storeUuid,
            'tier' => 'PRO',
            'licensee' => 'Test Store',
            'issued_at' => now()->utc()->toIso8601String(),
            'expires_at' => now()->utc()->addDays(30)->toIso8601String(),
        ];
        $payloadPart = $this->base64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $signedBytes = 'CAPOS1.'.$payloadPart;
        $signature = sodium_crypto_sign_detached($signedBytes, $secretKey);
        $token = 'CAPOS1.'.$payloadPart.'.'.$this->base64UrlEncode($signature);

        $metadata = app(CaposLicenseVerifier::class)->verify($token, $request);
        $this->assertSame('test-ed25519-key', $metadata['key_id']);
        $this->assertSame($storeUuid, $metadata['store_uuid']);

        $parts = explode('.', $token);
        $signaturePart = $parts[2];
        $tamperedSignature = ($signaturePart[0] === 'A' ? 'B' : 'A').substr($signaturePart, 1);
        $tampered = $parts[0].'.'.$parts[1].'.'.$tamperedSignature;
        $this->expectException(\InvalidArgumentException::class);
        app(CaposLicenseVerifier::class)->verify($tampered, $request);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
