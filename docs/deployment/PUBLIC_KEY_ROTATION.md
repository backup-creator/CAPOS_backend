# Public Key Rotation Runbook

## Scope

This runbook rotates Ed25519 public keys for offline `CAPOS1` licenses. Laravel never generates or stores the Ed25519 private key.

## 1. Generate the new keypair offline

On a controlled signing workstation with the signing tool, generate a replacement keypair outside the Laravel repository:

```powershell
dart run tool/capos_keygen.dart init
```

Do not run this command on the Laravel web server. Export only the Ed25519 public key to the HQ administrator. Keep the private signing key encrypted and access-controlled on the offline workstation.

The private key must never be placed in `.env`, `app/`, `resources/`, logs, database tables, screenshots, or source control.

## 2. Register and activate the new public key

In Cloud HQ:

1. Open `/platform/licensing`.
2. Register the new public key with a unique `key_id`, the base64 public key, and status `ACTIVE`.
3. Locate the previous key and set it to `VERIFY_ONLY`.

The overlap period allows existing `CAPOS1...` tokens to remain valid while all newly issued licenses use the active key.

## 3. Issue and verify a test license

1. Create a `PENDING_SIGNATURE` signing request.
2. Copy the generated offline signing command.
3. Run the command on the offline signing workstation.
4. Paste the returned `CAPOS1...` token into HQ and click `Verify & Issue`.
5. Confirm `verified_by_key_id` equals the new key ID.
6. Install or activate the token on a disposable Flutter test store.
7. Verify the Flutter client accepts the token and rejects an altered or mismatched token.

## 4. Retire old keys

Keep the previous key in `VERIFY_ONLY` for the replacement and expiry window.

Set a key to `RETIRED` only after:

- all required replacement stores have active licenses,
- the accepted license expiry/replacement window has elapsed, or
- key compromise requires immediate removal.

Set `retired_at` when retiring. Retired keys must not verify any token.

## 5. Compromise response

If the signing private key is compromised:

1. Immediately register a replacement public key as `ACTIVE`.
2. Retire the compromised public key immediately.
3. Reissue affected licenses from the offline signing workstation.
4. Record the incident and invalidate distributor copies of the compromised token.
5. Review Laravel audit and license signing-request logs.
