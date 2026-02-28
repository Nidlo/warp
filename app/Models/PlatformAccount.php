<?php

declare(strict_types=1);

namespace App\Models;

use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Traits\HasWallet;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Singleton model representing the StitchHub platform account.
 * Holds the platform wallet for receiving client payments and deducting fees.
 */
class PlatformAccount extends Model implements Wallet
{
    use HasUuids, HasWallet;

    protected $table = 'platform_accounts';

    protected $fillable = ['name'];

    /**
     * Get the singleton platform account (created on first call).
     */
    public static function resolve(): self
    {
        return self::firstOrCreate(
            ['name' => 'StitchHub Platform'],
            ['name' => 'StitchHub Platform'],
        );
    }
}
