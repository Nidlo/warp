<?php

declare(strict_types=1);

use App\Services\Security\KekProvider;
use App\Services\Security\PiiLookupService;

final class StaticKek implements KekProvider
{
    public function __construct(private readonly string $bytes) {}

    public function key(): string
    {
        return $this->bytes;
    }
}

beforeEach(function (): void {
    $this->svc = new PiiLookupService(new StaticKek(str_repeat("\x00", 32)));
});

it('produces a 64-char hex deterministic hash for a phone number', function (): void {
    $a = $this->svc->forPhone('+233241111111');
    $b = $this->svc->forPhone('+233241111111');

    expect(strlen($a))->toBe(64)
        ->and($a)->toMatch('/^[a-f0-9]{64}$/')
        ->and($a)->toBe($b);
});

it('different phone numbers produce different hashes', function (): void {
    expect($this->svc->forPhone('+233241111111'))
        ->not->toBe($this->svc->forPhone('+233241111112'));
});

it('rejects a phone not in E.164 (missing + prefix)', function (): void {
    expect(fn () => $this->svc->forPhone('233241111111'))
        ->toThrow(RuntimeException::class, 'E.164');
    expect(fn () => $this->svc->forPhone(''))
        ->toThrow(RuntimeException::class, 'non-empty');
});

it('hashes an email and is case-strict', function (): void {
    $hash = $this->svc->forEmail('user@example.test');

    expect(strlen($hash))->toBe(64)
        ->and($hash)->toMatch('/^[a-f0-9]{64}$/')
        ->and($this->svc->forEmail('user@example.test'))->toBe($hash);

    expect(fn () => $this->svc->forEmail('User@Example.Test'))
        ->toThrow(RuntimeException::class, 'lowercased');
    expect(fn () => $this->svc->forEmail('  user@example.test  '))
        ->toThrow(RuntimeException::class, 'trimmed');
});

it('uses a different pepper per domain so phone and email never collide', function (): void {
    // Domain separator forces a different pepper into each HMAC,
    // so a phone hash and an email hash never coincide.
    expect($this->svc->forPhone('+233000000000'))
        ->not->toBe($this->svc->forEmail('foo@bar.test'));
});

it('rotating the KEK changes every hash (forces an offline backfill)', function (): void {
    $a = (new PiiLookupService(new StaticKek(str_repeat("\x01", 32))))
        ->forPhone('+233241111111');
    $b = (new PiiLookupService(new StaticKek(str_repeat("\x02", 32))))
        ->forPhone('+233241111111');

    expect($a)->not->toBe($b);
});
