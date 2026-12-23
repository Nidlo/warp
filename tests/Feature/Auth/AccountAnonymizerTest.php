<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Review;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Auth\AccountAnonymizer;
use App\Services\Measurement\MeasurementService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function clientWithHistory(): array
{
    $client = User::factory()->client()->create([
        'first_name' => 'Ama',
        'last_name' => 'Owusu',
        'phone' => '+233241112233',
        'email' => 'ama@example.test',
        'address_line' => '12 Ring Road',
        'fcm_token' => 'device-token',
    ]);
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
    ]);
    $payment = Payment::factory()->success()->create(['order_id' => $order->id, 'payer_id' => $client->id]);
    $conversation = Conversation::factory()->create(['client_id' => $client->id, 'designer_id' => $designer->id]);
    $message = Message::factory()->create(['conversation_id' => $conversation->id, 'sender_id' => $client->id, 'body' => 'My number is 024 111 2233']);

    return compact('client', 'designer', 'order', 'payment', 'message');
}

it('removes everything that identifies the person', function () {
    ['client' => $client, 'message' => $message] = clientWithHistory();
    app(MeasurementService::class)->create(user: $client, label: 'Mine', unit: 'cm', data: ['upper_body' => ['bust' => 90.0]], source: 'manual');
    WalletAccount::factory()->create(['user_id' => $client->id]);
    Notification::factory()->create(['user_id' => $client->id]);
    $client->delete();

    app(AccountAnonymizer::class)->anonymize($client);

    $tombstone = User::withTrashed()->find($client->id);
    expect($tombstone->full_name)->toBe('Deleted user')
        ->and($tombstone->phone)->toBeNull()
        ->and($tombstone->email)->toBeNull()
        ->and($tombstone->address_line)->toBeNull()
        ->and($tombstone->fcm_token)->toBeNull()
        ->and($tombstone->anonymized_at)->not->toBeNull()
        ->and($tombstone->measurements()->count())->toBe(0)
        ->and($tombstone->walletAccounts()->count())->toBe(0)
        ->and($tombstone->notifications()->count())->toBe(0)
        ->and($message->fresh()->body)->toBe('');
});

it('keeps the order, payment and review for the other party', function () {
    ['client' => $client, 'designer' => $designer, 'order' => $order, 'payment' => $payment] = clientWithHistory();
    $review = Review::factory()->create(['order_id' => $order->id, 'reviewer_id' => $client->id, 'designer_id' => $designer->id]);
    $client->delete();

    app(AccountAnonymizer::class)->anonymize($client);

    expect($order->fresh())->not->toBeNull()
        ->and($payment->fresh()->payer_id)->toBe($client->id)
        ->and($review->fresh())->not->toBeNull();
});

it('refuses to hard-delete a user who has payments', function () {
    ['client' => $client] = clientWithHistory();

    expect(fn () => $client->forceDelete())->toThrow(QueryException::class);
});

it('does nothing the second time', function () {
    ['client' => $client] = clientWithHistory();
    $anonymizer = app(AccountAnonymizer::class);
    $anonymizer->anonymize($client);
    $stamp = $client->fresh()->anonymized_at;

    $this->travel(1)->minutes();
    $anonymizer->anonymize($client->fresh());

    expect($client->fresh()->anonymized_at->equalTo($stamp))->toBeTrue();
});

it('cannot be restored once anonymised', function () {
    ['client' => $client] = clientWithHistory();
    $client->delete();
    app(AccountAnonymizer::class)->anonymize($client);

    expect(fn () => app(App\Services\Auth\AuthService::class)->restoreSoftDeletedUser($client->id))
        ->toThrow(Illuminate\Validation\ValidationException::class);
});
