<?php

declare(strict_types=1);

use App\Enums\ConsentSource;
use App\Enums\NotificationCategory;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Resources\UserResource\RelationManagers\NotificationConsentsRelationManager;
use App\Models\ContactChannel;
use App\Models\NotificationConsent;
use App\Models\User;
use App\Services\Messaging\ConsentRecorder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('stores a consent with its category, channel, choice and source', function (): void {
    $user = User::factory()->create();

    $consent = app(ConsentRecorder::class)->record($user, NotificationCategory::Marketing, 'whatsapp', true, ConsentSource::Settings);

    expect($consent->fresh())
        ->user_id->toBe($user->id)
        ->category->toBe(NotificationCategory::Marketing)
        ->channel->toBe('whatsapp')
        ->granted->toBeTrue()
        ->source->toBe(ConsentSource::Settings)
        ->created_at->not->toBeNull();
});

it('refuses an unknown channel', function (): void {
    app(ConsentRecorder::class)->record(User::factory()->create(), null, 'carrier_pigeon', true, ConsentSource::Settings);
})->throws(InvalidArgumentException::class);

it('never changes or deletes a consent row', function (): void {
    $consent = app(ConsentRecorder::class)->record(User::factory()->create(), null, 'telegram', true, ConsentSource::Connect);

    expect(fn () => $consent->update(['granted' => false]))->toThrow(LogicException::class)
        ->and(fn () => $consent->delete())->toThrow(LogicException::class)
        ->and($consent->fresh()->granted)->toBeTrue();
});

it('records a withdrawn consent when a chat app is disconnected', function (): void {
    $user = User::factory()->create();
    $channel = ContactChannel::factory()->for($user)->create();

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!) { disconnectContactChannel(id: $id) }',
        'variables' => ['id' => $channel->id],
    ])->assertJsonPath('data.disconnectContactChannel', true);

    $consent = NotificationConsent::query()->sole();
    expect($consent)
        ->category->toBeNull()
        ->channel->toBe('telegram')
        ->granted->toBeFalse()
        ->source->toBe(ConsentSource::Disconnect);
});

it('records only the switches a settings save actually changed', function (): void {
    $user = User::factory()->create(['phone' => '+233241234567']);

    foreach ([['SMS', true], ['SMS', true]] as [$channel, $enabled]) {
        $this->actingAs($user, 'sanctum')->postJson('/graphql', [
            'query' => 'mutation ($ch: NotificationChannelKey!, $e: Boolean!) { setNotificationPreference(category: ORDERS, channel: $ch, enabled: $e) { category } }',
            'variables' => ['ch' => $channel, 'e' => $enabled],
        ])->assertJsonMissingPath('errors');
    }

    $consent = NotificationConsent::query()->sole();
    expect($consent)
        ->category->toBe(NotificationCategory::Orders)
        ->channel->toBe('sms')
        ->granted->toBeTrue()
        ->source->toBe(ConsentSource::Settings);
});

it('records an email opt-out for each category the unsubscribe link turned off', function (): void {
    $user = User::factory()->create(['notification_preferences' => []]);

    $this->post(URL::signedRoute('notifications.unsubscribe', ['user' => $user->getKey()]))->assertSuccessful();

    $categories = NotificationConsent::query()->pluck('category')->map->value->sort()->values()->all();
    expect($categories)->toBe(['orders', 'payments', 'reminders', 'team'])
        ->and(NotificationConsent::query()->where('granted', true)->exists())->toBeFalse()
        ->and(NotificationConsent::query()->distinct()->pluck('source')->map->value->all())->toBe(['email_unsubscribe']);
});

it('shows the consent history read-only to admins', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    $user = User::factory()->create();
    app(ConsentRecorder::class)->record($user, NotificationCategory::Payments, 'whatsapp', true, ConsentSource::Connect);

    $this->actingAs($admin);

    Livewire::test(NotificationConsentsRelationManager::class, ['ownerRecord' => $user, 'pageClass' => ViewUser::class])
        ->assertSuccessful()
        ->assertCanSeeTableRecords($user->notificationConsents)
        ->assertTableActionDoesNotExist('edit')
        ->assertTableActionDoesNotExist('delete');
});
