# Encryption at rest: threat model + runbook

This is the canonical doc for what is encrypted, why, under which key, and
what an operator does when keys rotate. If you change column casts or move
the KEK source, update this file in the same PR.

## What we defend against

The threat we have **closed** with Inc 1A (this rollout):

> An attacker exfiltrates a Postgres backup, a `pg_dump`, an EBS snapshot,
> a misconfigured S3 bucket holding a DB image, or a forwarded log payload
> containing row data. They have ciphertext only. Without the KEK they
> cannot read message bodies.

The threats we have **not** closed yet:

| Threat | Why not | Closed by |
|---|---|---|
| Compromised app server with APP_KEY in memory reads message bodies | The server has to read messages for FCM push, Reverb broadcast, admin dispute viewing | Inc 1B (KMS-held KEK + per-call audit) |
| Sender of a message wants forward secrecy from the server itself | Server-readable on purpose this increment | Inc 2 (Option D sealed-evidence E2EE) |
| Compromised admin reads disputed messages | Mediated dispute model is by design | Out of scope until product redesign |
| Side-channel via Sentry, structured logs, push notification body | Sentry + logger scrubbers not landed | Inc 1B |

## What is encrypted today (after Inc 1C-a)

| Table | Column | Scope | Cast |
|---|---|---|---|
| `messages` | `body` | `messages` | `EnvelopeEncrypted::class.':messages'` |
| `payments` | `metadata` | `payments` | `EnvelopeEncrypted::class.':payments,array'` |
| `users` | `address_line` | `users_pii` | `EnvelopeEncrypted::class.':users_pii'` |
| `users` | `postal_code` | `users_pii` | `EnvelopeEncrypted::class.':users_pii'` |
| `verification_documents` | `rejection_reason` | `verification` | `EnvelopeEncrypted::class.':verification'` |
| `measurements` | `data_mm` | `measurements` | `EnvelopeEncrypted::class.':measurements,array'` |
| `measurements` | `ai_baseline_mm` | `measurements` | `EnvelopeEncrypted::class.':measurements,array'` |
| `measurements` | `manual_overrides_mm` | `measurements` | `EnvelopeEncrypted::class.':measurements,array'` |
| `users` | `phone` | `users_lookup` | `EnvelopeEncrypted::class.':users_lookup'` + `phone_hash` HMAC |
| `users` | `email` | `users_lookup` | `EnvelopeEncrypted::class.':users_lookup'` + `email_hash` HMAC |

Inc 1C-a also dropped the `correction_examples` Postgres view (Fitscan
training-data export). The view used `jsonb_each()` against now-encrypted
columns and cannot survive the encryption. `CorrectionExportService` was
rewritten to do the per-field explosion in PHP after the cast decrypts
each row. JSONL output shape is unchanged; the training pipeline does
not need to know.

## Hash-and-lookup for `users.phone` + `users.email` (Inc 1D)

Phone and email are lookup keys (login, signup dedupe, walk-in claim,
admin search). Envelope encryption alone breaks every `WHERE phone = ?`
because every encrypt produces a different nonce, so the standard
hash-and-lookup pattern from Signal / WhatsApp applies:

- Each row stores a 64-char hex HMAC-SHA256 in `phone_hash` /
  `email_hash`. The HMAC is keyed by a pepper derived from
  `KekProvider::key()` via a domain-separated SHA-256
  (`PiiLookupService`).
- The unique constraint moved from `phone` / `email` to
  `phone_hash` / `email_hash`. Plaintext columns are now TEXT
  ciphertext.
- Code lookups go through `User::lookupByPhone($e164)` and
  `User::lookupByEmail($any_case)` which hash the input first.
- Auth + Filament login work because the `HashLookupUserProvider`
  rewrites `'email' => $value` credentials into
  `'email_hash' => $hashed` before delegating to the stock
  Eloquent provider.

**UX trade-off, documented and accepted**: substring search on
phone/email is gone. `SearchClients` and the two Filament admin
search surfaces now exact-match when the operator pastes an E.164
phone or a full email, and fall back to name substring otherwise.
This is the same model WhatsApp / Telegram use for support search.

Threat coverage gained:
- DB leak alone: phone + email ciphertext is meaningless; the
  pepper for the hash lookup is not stored on disk.
- KEK + DB leak: pepper is recoverable so a brute-force of the
  ~10^9 valid phone-number space becomes feasible. That blast
  radius equals the rest of the envelope work and is the same
  failure mode the existing column casts inherit.

## Object storage encryption (Backblaze B2 / S3)

Inc 1C-c enabled server-side encryption on the `s3` filesystem disk.

## Object storage encryption (Backblaze B2 / S3)

Inc 1C-c enabled server-side encryption on the `s3` filesystem disk.
Every `PutObject` request now sends the
`x-amz-server-side-encryption: AES256` header so the bucket stores
the object encrypted under the provider's managed keys (Backblaze
calls this SSE-B2; AWS calls it SSE-S3). Configured via:

```ini
S3_SSE=AES256   # default; set empty to opt out
```

This is **transparent encryption**: the provider holds the key, so
a leaked bucket dump alone is useless. It does NOT defend against a
compromised AWS / Backblaze account API key, which is why the
matching bucket-side configuration matters:

1. In Backblaze console, the bucket Default Server-Side Encryption
   should be set to **SSE-B2 with AES-256** so requests that somehow
   omit the header still encrypt.
2. Bucket lifecycle policy should require encryption for new objects
   (Backblaze: Bucket Settings -> Default Encryption: SSE-B2).
3. Application Key scope: the key the app uses must be restricted to
   a single bucket, not the whole account.

ImageKit attachments are NOT covered by this. The ImageKit roadmap
section in the threat model lists the ImageKit-side decisions
required to extend encryption there.

## Signed URL TTLs

Signed (temporary) URLs are issued in one place today:

- `MeasurementPhotoStorage::urlFor` for body-measurement photos.
  TTL is `MEASUREMENTS_PHOTO_TTL_MINUTES` (env, default **30
  minutes**). Photos are PII; the short TTL bounds the
  share-by-accident blast radius.

Any future signed-URL surface should use a comparable TTL bound:
under 60 minutes for PII, 24 hours absolute maximum. Track new
sites in this section so the audit posture stays current.

## Architecture

```
+---------+   wrap   +---------+   encrypt   +---------+
|   KEK   | -------> |   DEK   | ----------> |   row   |
+---------+          +---------+             +---------+
   sha256(APP_KEY)     random_bytes(32)      libsodium secretbox
   (-> KMS later)      per scope             nonce + AEAD tag
```

- **KEK** (Key Encryption Key): sourced through a `KekProvider` since
  Inc 1B. The driver-class map in
  [config/encryption.php](../../config/encryption.php) selects which
  provider the container wires up. Two providers ship today:
  - `app_key` (default, `AppKeyKekProvider`): `sha256(APP_KEY)`. Same
    behaviour Inc 1A had. KEK rotation = APP_KEY rotation.
  - `file` (`FileKekProvider`, Inc 1C-b): reads 32 raw bytes from the
    path in `ENCRYPTION_KEK_PATH`. The KEK lives outside the `.env` and
    therefore outside `php artisan config:show`, `config:cache`
    snapshots, and the env-var dumps Sentry occasionally surfaces.
    Generate the file once:

    ```bash
    head -c 32 /dev/urandom > /etc/nidlo/kek.bin
    chmod 0400 /etc/nidlo/kek.bin
    chown deploy:deploy /etc/nidlo/kek.bin
    ```

    Then in the env: `ENCRYPTION_KEK_DRIVER=file`,
    `ENCRYPTION_KEK_PATH=/etc/nidlo/kek.bin`. Still trusts the host
    filesystem - a compromise of the deploy user reads both APP_KEY
    and the KEK file. Defence in depth requires a real KMS where the
    host never sees raw key bytes.

  To swap to KMS: add an `AwsKmsKekProvider` (or Vault, GCP KMS, etc.)
  implementing `KekProvider`, register the class in the driver map,
  set `ENCRYPTION_KEK_DRIVER` in env. No service rewrite, no row rewrap.
- **DEK** (Data Encryption Key): one row per (scope, version) in
  `data_encryption_keys`. The DEK is `sodium_crypto_secretbox` 32 bytes
  random, sealed under the KEK with a fresh nonce.
- **Row ciphertext**: `v{N}:base64(nonce[24] || ciphertext)` where N is
  the DEK version the row was sealed under. The version prefix lets a
  rotated scope still decrypt older rows during the rotation window.

Why libsodium secretbox specifically: it is the only AEAD primitive
shipped with PHP that authenticates the ciphertext (so an attacker who
flips bits in the DB gets `decrypt failed`, not garbled plaintext), is
not vulnerable to nonce-reuse-as-key-recovery the way AES-GCM is, and
has no obscure parameter choices for an operator to get wrong.

Source: [`EnvelopeEncryptionService`](../../app/Services/Security/EnvelopeEncryptionService.php),
[`EnvelopeEncrypted` cast](../../app/Casts/EnvelopeEncrypted.php).

## Backfill semantics

The cast intentionally returns legacy plaintext rows verbatim if the
column value does not match the `v{N}:base64...` envelope shape. This
keeps the application running while the
`encrypt_existing_message_bodies` migration sweeps rows.

After every existing row has been rewritten through the cast at least
once (the migration does this inline for the `messages` scope), every
column read should produce an envelope. If you ever audit and find a
plaintext row, the path that wrote it bypassed the cast - investigate
that path, do not silently re-encrypt.

## Rotation runbook

### Rotating a DEK (cheap, frequent)

Rotate when: an APP_KEY exposure is suspected, a developer with DB
access leaves, or on a scheduled cadence (recommend yearly).

```sql
-- 1. Mark current DEK retired
UPDATE data_encryption_keys
SET retired_at = NOW()
WHERE scope = 'messages' AND retired_at IS NULL;

-- 2. (App code) insert a new DEK
--    php artisan tinker --execute=
--    'app(App\Services\Security\EnvelopeEncryptionService::class)
--     ->createInitialDek("messages")'
--    No: createInitialDek skips when ANY row exists. Run the
--    equivalent insert manually OR rebuild against a fresh column.
```

The current code path inserts a v1 DEK only if no row at all exists for
the scope. A `crypt:rotate` artisan command is on the Inc 1B punch
list - until then rotation is a manual three-step (retire row, insert
new row with `version = old + 1`, re-encrypt rows at leisure).

New writes immediately go under the new DEK. Old rows decrypt under
their (retired but retained) DEK. To force re-encryption, run a one-off
backfill that reads + writes each row through the model.

### Rotating the KEK (rare, expensive)

Rotate when: the APP_KEY itself leaks, OR you are moving from APP_KEY
to KMS / Vault.

Sequence:

1. Generate a new KEK (or wire KMS).
2. Inside a maintenance window, for every row in
   `data_encryption_keys`:
   - Unwrap `wrapped_dek` under the **old** KEK.
   - Wrap the same DEK under the **new** KEK.
   - Write back.
3. Swap the KEK source in `EnvelopeEncryptionService::kek()`.
4. Deploy.

Row payloads do not need to change. This is the whole point of
envelope encryption.

### Restoring from backup

A backup encrypted at filesystem level (Backblaze SSE-S3, gpg-encrypted
`pg_dump`) carries the ciphertext columns AND the
`data_encryption_keys` table. As long as APP_KEY is the same in the
target environment, restore is a normal `psql < dump.sql`. If APP_KEY
differs (e.g. restoring a prod dump into staging), the wrapped DEKs
will not unwrap and every encrypted column will throw `decrypt failed`.

The workaround is to re-wrap the DEKs under the destination APP_KEY
before bringing the app up, using the **rotating the KEK** sequence
above with `old KEK = prod APP_KEY` and `new KEK = staging APP_KEY`.

**Do not ever ship a database backup without the matching APP_KEY.**

## What we are NOT promising

- This is not end-to-end encryption. The server reads message bodies as
  part of normal operation. Anyone who can run code on the app server
  with APP_KEY in memory can read every message. That is the design.
- This does not protect against an admin reading messages via the
  Filament panel. Dispute resolution depends on that read path.
- This does not protect against ImageKit storing image attachments in
  plaintext. ImageKit is end-to-end clear-text for the image bytes.
  Sensitive images should be stored on Backblaze SSE-S3, not ImageKit.

The Option D plan (sealed-evidence E2EE on chat) lifts the first two
limitations at the cost of admin dispute UX. See the encryption Inc 2
scope contract when it exists.
