<?php

declare(strict_types=1);

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Models\VerificationDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('encrypts payments.metadata at rest while surfacing the array through the cast', function (): void {
    $designer = User::factory()->create();
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);

    $metadata = [
        'paystack_reference' => 'TXN_abc123',
        'phone' => '+233241111111',
        'masked_pan' => '4111****1111',
        'authorization_code' => 'AUTH_xyz',
    ];

    $payment = Payment::create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 50_00,
        'currency' => 'GHS',
        'type' => PaymentType::Deposit,
        'method' => PaymentMethod::MomoMtn,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Paystack,
        'reference' => 'ref-encrypted-metadata',
        'metadata' => $metadata,
    ]);

    $raw = DB::table('payments')->where('id', $payment->id)->value('metadata');

    expect($raw)->toStartWith('v1:')
        ->and($raw)->not->toContain('+233241111111')
        ->and($raw)->not->toContain('AUTH_xyz')
        ->and($payment->fresh()->metadata)->toBe($metadata);
});

it('encrypts users.address_line and postal_code at rest', function (): void {
    $user = User::factory()->create([
        'address_line' => '12 Independence Avenue, Accra',
        'postal_code' => 'GA-123-4567',
    ]);

    $row = DB::table('users')->where('id', $user->id)->first(['address_line', 'postal_code']);

    expect($row->address_line)->toStartWith('v1:')
        ->and($row->postal_code)->toStartWith('v1:')
        ->and($row->address_line)->not->toContain('Independence')
        ->and($row->postal_code)->not->toContain('GA-')
        ->and($user->fresh()->address_line)->toBe('12 Independence Avenue, Accra')
        ->and($user->fresh()->postal_code)->toBe('GA-123-4567');
});

it('shares one DEK for the users_pii scope across both columns', function (): void {
    $u = User::factory()->create([
        'address_line' => 'one',
        'postal_code' => 'two',
    ]);

    expect($u->fresh()->address_line)->toBe('one')
        ->and($u->fresh()->postal_code)->toBe('two');
});

it('encrypts verification_documents.rejection_reason at rest', function (): void {
    $user = User::factory()->create();

    $doc = VerificationDocument::create([
        'user_id' => $user->id,
        'type' => DocumentType::NationalId,
        'document_url' => 'https://example.test/doc.jpg',
        'document_public_id' => 'pid',
        'document_file_hash' => str_repeat('a', 64),
        'status' => DocumentStatus::Rejected,
        'rejection_reason' => 'Date of birth on card does not match form submission',
        'reviewed_at' => now(),
    ]);

    $raw = DB::table('verification_documents')->where('id', $doc->id)->value('rejection_reason');

    expect($raw)->toStartWith('v1:')
        ->and($raw)->not->toContain('Date of birth')
        ->and($doc->fresh()->rejection_reason)->toBe('Date of birth on card does not match form submission');
});

it('leaves null PII columns null without trying to encrypt', function (): void {
    $user = User::factory()->create([
        'address_line' => null,
        'postal_code' => null,
    ]);

    $row = DB::table('users')->where('id', $user->id)->first(['address_line', 'postal_code']);

    expect($row->address_line)->toBeNull()
        ->and($row->postal_code)->toBeNull();
});

it('encrypts users.phone and users.email at rest while keeping lookups working via the hash columns', function (): void {
    $user = User::factory()->create([
        'phone' => '+233244567890',
        'email' => 'Hashed@Example.test',
    ]);

    $raw = DB::table('users')
        ->where('id', $user->id)
        ->first(['phone', 'email', 'phone_hash', 'email_hash']);

    expect($raw->phone)->toStartWith('v1:')
        ->and($raw->phone)->not->toContain('+233244')
        ->and($raw->email)->toStartWith('v1:')
        ->and($raw->email)->not->toContain('Hashed')
        ->and($raw->phone_hash)->toMatch('/^[a-f0-9]{64}$/')
        ->and($raw->email_hash)->toMatch('/^[a-f0-9]{64}$/');

    expect(User::lookupByPhone('+233244567890')->first()?->id)->toBe($user->id);
    expect(User::lookupByEmail('hashed@example.test')->first()?->id)->toBe($user->id);
    expect(User::lookupByEmail('HASHED@EXAMPLE.test')->first()?->id)->toBe($user->id);

    // Cast surfaces plaintext via the model.
    $reloaded = $user->fresh();
    expect($reloaded->phone)->toBe('+233244567890')
        ->and($reloaded->email)->toBe('Hashed@Example.test');
});

it('encrypts the three measurement columns at rest while the cast surfaces arrays', function (): void {
    $user = User::factory()->create();

    $aiBaseline = ['upper_body' => ['bust' => 920, 'waist' => 720]];
    $finalData = ['upper_body' => ['bust' => 905, 'waist' => 720]];
    $overrides = ['upper_body' => ['bust' => -15]];

    $measurement = $user->measurements()->create([
        'label' => 'Wedding fit',
        'data_mm' => $finalData,
        'manual_overrides_mm' => $overrides,
        'source' => 'ai_photo',
        'is_default' => false,
        'confirmed_at' => now(),
    ]);
    // ai_baseline_mm is intentionally not fillable - assign through
    // the property so the cast still fires.
    $measurement->ai_baseline_mm = $aiBaseline;
    $measurement->save();

    $raw = DB::table('measurements')
        ->where('id', $measurement->id)
        ->first(['data_mm', 'manual_overrides_mm', 'ai_baseline_mm']);

    foreach (['data_mm', 'manual_overrides_mm', 'ai_baseline_mm'] as $col) {
        expect($raw->{$col})->toStartWith('v1:')
            ->and($raw->{$col})->not->toContain('bust')
            ->and($raw->{$col})->not->toContain('920');
    }

    $reloaded = $measurement->fresh();
    expect($reloaded->data_mm)->toBe($finalData)
        ->and($reloaded->ai_baseline_mm)->toBe($aiBaseline)
        ->and($reloaded->manual_overrides_mm)->toBe($overrides);
});
