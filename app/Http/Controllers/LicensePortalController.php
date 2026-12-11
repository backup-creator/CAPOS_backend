<?php

namespace App\Http\Controllers;

use App\Models\LicensePublicKey;
use App\Models\LicenseSigningRequest;
use App\Models\Tenant;
use App\Services\Licensing\CaposLicenseVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class LicensePortalController extends Controller
{
    public function registerKey(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key_id' => ['required', 'string', 'max:191'],
            'public_key_base64' => ['required', 'string'],
            'status' => ['required', 'in:ACTIVE,VERIFY_ONLY,RETIRED'],
        ]);
        $publicKey = base64_decode((string) $data['public_key_base64'], true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw ValidationException::withMessages([
                'public_key_base64' => ['The public key must be a valid Ed25519 public key.'],
            ]);
        }
        $key = LicensePublicKey::query()->updateOrCreate(
            ['key_id' => $data['key_id']],
            [
                'public_key_base64' => $data['public_key_base64'],
                'status' => $data['status'],
                'valid_from' => now(),
                'retired_at' => $data['status'] === 'RETIRED' ? now() : null,
            ],
        );

        return response()->json(['data' => $key], 201);
    }

    public function createRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tenant_id' => ['required', 'integer'],
            'store_uuid' => ['required', 'uuid'],
            'licensee' => ['nullable', 'string', 'max:255'],
            'duration_days' => ['nullable', 'integer', 'min:1'],
            'replaced_store_uuid' => ['nullable', 'uuid'],
        ]);
        abort_unless(
            Tenant::query()->whereKey($data['tenant_id'])->exists(),
            404,
        );
        $licenseRequest = LicenseSigningRequest::create([
            'store_uuid' => $data['store_uuid'],
            'tenant_id' => $data['tenant_id'],
            'tier' => 'PRO',
            'licensee' => $data['licensee'] ?: null,
            'duration_days' => $data['duration_days'] ?? null,
            'expires_at' => null,
            'status' => 'PENDING_SIGNATURE',
            'replaced_store_uuid' => $data['replaced_store_uuid'] ?? null,
            'requested_by_user_id' => $request->user()->id,
        ]);

        $licensee = $licenseRequest->licensee
            ? ' --licensee '.escapeshellarg($licenseRequest->licensee)
            : '';
        $command = $licenseRequest->duration_days
            ? 'dart run tool/capos_keygen.dart sign --store-uuid '.$licenseRequest->store_uuid.$licensee.' --days '.$licenseRequest->duration_days
            : 'dart run tool/capos_keygen.dart sign --store-uuid '.$licenseRequest->store_uuid.$licensee;

        return response()->json([
            'data' => [
                'request' => $licenseRequest,
                'offline_signing_command' => $command,
            ],
        ], 201);
    }

    public function submitToken(
        Request $request,
        LicenseSigningRequest $licenseSigningRequest,
        CaposLicenseVerifier $verifier,
    ): JsonResponse {
        $data = $request->validate([
            'signed_token' => ['required', 'string'],
        ]);
        try {
            $metadata = $verifier->verify((string) $data['signed_token'], $licenseSigningRequest);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'signed_token' => [$exception->getMessage()],
            ]);
        }
        $licenseSigningRequest->update([
            'signed_token' => $data['signed_token'],
            'verified_by_key_id' => $metadata['key_id'],
            'expires_at' => $metadata['expires_at'],
            'status' => 'ISSUED',
        ]);

        return response()->json([
            'data' => [
                'request' => $licenseSigningRequest->fresh(),
                'verification' => $metadata,
            ],
        ]);
    }

    public function cancel(LicenseSigningRequest $licenseSigningRequest): JsonResponse
    {
        if (! in_array($licenseSigningRequest->status, ['PENDING_SIGNATURE', 'ISSUED'], true)) {
            throw ValidationException::withMessages([
                'status' => ['This license request cannot be cancelled.'],
            ]);
        }
        $licenseSigningRequest->update(['status' => 'CANCELLED']);

        return response()->json(['data' => $licenseSigningRequest->fresh()]);
    }

    public function supersede(LicenseSigningRequest $licenseSigningRequest): JsonResponse
    {
        if ($licenseSigningRequest->status !== 'PENDING_SIGNATURE') {
            throw ValidationException::withMessages([
                'status' => ['Only pending signing requests can be superseded.'],
            ]);
        }
        $licenseSigningRequest->update(['status' => 'SUPERSEDED']);

        return response()->json(['data' => $licenseSigningRequest->fresh()]);
    }

    public function updateKeyStatus(
        Request $request,
        string $keyId,
    ): JsonResponse {
        $data = $request->validate([
            'status' => ['required', 'in:VERIFY_ONLY,RETIRED'],
        ]);
        $key = LicensePublicKey::query()->whereKey($keyId)->firstOrFail();
        $key->update([
            'status' => $data['status'],
            'retired_at' => $data['status'] === 'RETIRED' ? now() : null,
        ]);

        return response()->json(['data' => $key->fresh()]);
    }
}
