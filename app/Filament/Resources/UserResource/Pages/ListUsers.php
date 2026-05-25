<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

/**
 * Top-of-list role tabs so admin can monitor clients, designers,
 * and other admin users separately without a separate page each.
 * "All" stays as the default so the page works the way it always
 * did when no tab is selected.
 */
class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    /**
     * Admin / staff role slugs (Spatie permission role names) that
     * count as "Admins" in this filter. Kept in sync with
     * AdminRoleSeeder; if a new admin role gets seeded, add it here.
     *
     * @var list<string>
     */
    private const ADMIN_ROLE_NAMES = ['super-admin', 'support', 'finance', 'moderator'];

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),

            'clients' => Tab::make('Clients')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereDoesntHave('designerProfile')
                    ->whereDoesntHave('roles', fn (Builder $q) => $q
                        ->whereIn('name', self::ADMIN_ROLE_NAMES))),

            'designers' => Tab::make('Designers')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereHas('designerProfile')),

            'admins' => Tab::make('Admins')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereHas('roles', fn (Builder $q) => $q
                        ->whereIn('name', self::ADMIN_ROLE_NAMES))),
        ];
    }
}
