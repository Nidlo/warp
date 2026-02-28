<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MomoNetwork;
use App\Enums\WalletType;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WalletAccount>
 */
class WalletAccountFactory extends Factory
{
    protected $model = WalletAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $network = fake()->randomElement(MomoNetwork::cases());

        return [
            'user_id' => User::factory(),
            'type' => WalletType::Momo,
            'account_number' => '+233' . fake()->numerify('#########'),
            'account_name' => fake()->name(),
            'bank_code' => $network->paystackBankCode(),
            'network' => $network,
            'is_primary' => false,
            'is_verified' => false,
        ];
    }

    public function verified(): static
    {
        return $this->state(fn () => [
            'is_verified' => true,
            'verified_at' => now(),
        ]);
    }

    public function primary(): static
    {
        return $this->state(fn () => [
            'is_primary' => true,
            'is_verified' => true,
            'verified_at' => now(),
        ]);
    }

    public function mtn(): static
    {
        return $this->state(fn () => [
            'network' => MomoNetwork::Mtn,
            'bank_code' => 'MTN',
            'account_number' => '+233241234567',
        ]);
    }

    public function telecel(): static
    {
        return $this->state(fn () => [
            'network' => MomoNetwork::Telecel,
            'bank_code' => 'VOD',
            'account_number' => '+233201234567',
        ]);
    }
}
