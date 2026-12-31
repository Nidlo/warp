<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\OrganizationResource\Pages;
use App\Models\Organization;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Read-only view of ateliers for support. Owners manage their ateliers in
 * the app; the resource registers only index and view pages.
 */
class OrganizationResource extends Resource
{
    protected static ?string $model = Organization::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationGroup = 'People';

    protected static ?string $navigationLabel = 'Ateliers';

    protected static ?string $modelLabel = 'atelier';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('owner')
            ->withCount('members')
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('slug')->toggleable(),
                TextColumn::make('owner.full_name')->label('Owner')
                    ->searchable(['users.first_name', 'users.last_name', 'users.email']),
                TextColumn::make('members_count')->label('Members')->sortable(),
                TextColumn::make('city')->placeholder('-')->toggleable(),
                TextColumn::make('created_at')->label('Created')->since()->sortable(),
                TextColumn::make('deleted_at')->label('Closed')->since()->placeholder('-')->toggleable(),
            ])
            ->filters([TrashedFilter::make()]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Atelier')->schema([
                ImageEntry::make('logo_url')->label('Logo')->placeholder('-'),
                TextEntry::make('name'),
                TextEntry::make('slug'),
                TextEntry::make('owner.full_name')->label('Owner'),
                TextEntry::make('city')->placeholder('-'),
                TextEntry::make('country_code')->label('Country'),
                TextEntry::make('description')->placeholder('-')->columnSpanFull(),
                TextEntry::make('members_count')->label('Members'),
                TextEntry::make('deleted_at')->label('Closed')->dateTime()->placeholder('Open'),
            ])->columns(2),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrganizations::route('/'),
            'view' => Pages\ViewOrganization::route('/{record}'),
        ];
    }
}
