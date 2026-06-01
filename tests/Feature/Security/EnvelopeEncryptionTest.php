<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Security\EnvelopeEncryptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->svc = app(EnvelopeEncryptionService::class);
});

function pairOfUsers(): array
{
    return [User::factory()->create(), User::factory()->create()];
}

function conversationFor(User $designer, User $client): Conversation
{
    return Conversation::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);
}

it('roundtrips plaintext through the envelope service', function (): void {
    $plaintext = 'attack at dawn';

    $envelope = $this->svc->encrypt('messages', $plaintext);

    expect($envelope)->toStartWith('v1:')
        ->and($envelope)->not->toContain($plaintext)
        ->and($this->svc->decrypt('messages', $envelope))->toBe($plaintext);
});

it('produces a different ciphertext on every encrypt (random nonce)', function (): void {
    $a = $this->svc->encrypt('messages', 'hello');
    $b = $this->svc->encrypt('messages', 'hello');

    expect($a)->not->toBe($b)
        ->and($this->svc->decrypt('messages', $a))->toBe('hello')
        ->and($this->svc->decrypt('messages', $b))->toBe('hello');
});

it('rejects tampered ciphertext (auth tag) without leaking which byte changed', function (): void {
    $envelope = $this->svc->encrypt('messages', 'sensitive');

    // Flip one bit inside the base64 payload.
    [$version, $payload] = explode(':', $envelope, 2);
    $raw = base64_decode($payload);
    $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);
    $tampered = $version.':'.base64_encode($raw);

    expect(fn () => $this->svc->decrypt('messages', $tampered))
        ->toThrow(RuntimeException::class, 'decrypt failed');
});

it('rejects a malformed envelope (missing version prefix)', function (): void {
    expect(fn () => $this->svc->decrypt('messages', 'not-an-envelope'))
        ->toThrow(RuntimeException::class, 'missing version prefix');
});

it('identifies the envelope wire format heuristically', function (): void {
    expect($this->svc->looksLikeEnvelope('v1:abcDEF=='))->toBeTrue()
        ->and($this->svc->looksLikeEnvelope('v42:ZGVm'))->toBeTrue()
        ->and($this->svc->looksLikeEnvelope('plaintext message'))->toBeFalse()
        ->and($this->svc->looksLikeEnvelope('v0abc'))->toBeFalse();
});

it('stores ciphertext at rest while surfacing plaintext through the cast', function (): void {
    [$designer, $client] = pairOfUsers();
    $conversation = conversationFor($designer, $client);

    $message = Message::create([
        'conversation_id' => $conversation->id,
        'sender_id' => $designer->id,
        'body' => 'meet me at 5pm with the lace samples',
    ]);

    $rawColumn = DB::table('messages')->where('id', $message->id)->value('body');

    expect($rawColumn)->toStartWith('v1:')
        ->and($rawColumn)->not->toContain('lace samples')
        ->and($message->fresh()->body)->toBe('meet me at 5pm with the lace samples');
});

it('persists null body without trying to encrypt', function (): void {
    [$designer, $client] = pairOfUsers();
    $conversation = conversationFor($designer, $client);

    $message = Message::create([
        'conversation_id' => $conversation->id,
        'sender_id' => $designer->id,
        'media_url' => 'https://example.test/photo.jpg',
        'media_type' => 'image/jpeg',
        'body' => null,
    ]);

    $raw = DB::table('messages')->where('id', $message->id)->value('body');

    expect($raw)->toBeNull()
        ->and($message->fresh()->body)->toBeNull();
});

it('returns legacy plaintext rows verbatim during the backfill window', function (): void {
    [$designer, $client] = pairOfUsers();
    $conversation = conversationFor($designer, $client);

    // Insert raw plaintext directly, bypassing the cast - simulates a
    // pre-encryption row that the backfill migration would have
    // re-encrypted in production.
    $id = (string) Str::uuid();
    DB::table('messages')->insert([
        'id' => $id,
        'conversation_id' => $conversation->id,
        'sender_id' => $designer->id,
        'body' => 'i was written before encryption shipped',
        'is_hidden' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $message = Message::find($id);

    expect($message->body)->toBe('i was written before encryption shipped');
});

it('roundtrips ciphertext across versions when a DEK is rotated', function (): void {
    $v1Envelope = $this->svc->encrypt('messages', 'sealed under v1');

    // Retire v1, insert a brand-new v2 DEK manually.
    DB::table('data_encryption_keys')
        ->where('scope', 'messages')
        ->where('version', 1)
        ->update(['retired_at' => now()]);

    $dek = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $appKey = (string) config('app.key');
    if (str_starts_with($appKey, 'base64:')) {
        $appKey = base64_decode(substr($appKey, 7));
    }
    $kek = hash('sha256', $appKey, true);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $wrapped = base64_encode($nonce.sodium_crypto_secretbox($dek, $nonce, $kek));

    DB::table('data_encryption_keys')->insert([
        'id' => (string) Str::uuid(),
        'scope' => 'messages',
        'version' => 2,
        'wrapped_dek' => $wrapped,
        'retired_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Fresh service so caches are empty.
    $svc = new EnvelopeEncryptionService;

    // New writes go under v2.
    $v2Envelope = $svc->encrypt('messages', 'sealed under v2');
    expect($v2Envelope)->toStartWith('v2:');

    // Old v1 ciphertext still decrypts because v1 DEK is retained.
    expect($svc->decrypt('messages', $v1Envelope))->toBe('sealed under v1')
        ->and($svc->decrypt('messages', $v2Envelope))->toBe('sealed under v2');
});
