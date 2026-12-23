<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\RoleResource\Pages;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Section as FormSection;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Spatie Role admin surface. Full CRUD for super-admin;
 * list/view for any privileged role. Permissions render as a CheckboxList
 * grouped by dot-prefix (user.*, payment.*, etc.). The "super-admin" role
 * is locked from rename + delete in the page-level guards (rename would
 * break the Gate::before pass; delete would brick admin access).
 */
class RoleResource extends Resource
{
    protected static ?string $model = Role::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationGroup = 'Permissions';

    protected static ?string $navigationLabel = 'Roles';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Form $form): Form
    {
        return $form->schema([
            FormSection::make('Identity')
                ->icon('heroicon-o-identification')
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(60)
                        ->regex('/^[a-z0-9-_]+$/')
                        ->helperText('Lowercase, digits, dashes, underscores. Used in code as `$user->hasRole(...)`.'),
                    TextInput::make('guard_name')
                        ->required()
                        ->default('web')
                        ->maxLength(60),
                ])->columns(2),

            FormSection::make('Permissions')
                ->icon('heroicon-o-key')
                ->description('Pick which abilities this role grants. Permissions group by dot-prefix in the seeder; this list reflects whatever has been seeded.')
                ->schema([
                    CheckboxList::make('permissions')
                        ->relationship('permissions', 'name')
                        ->options(fn (): array => self::groupedPermissionOptions())
                        ->columns(2)
                        ->searchable()
                        ->bulkToggleable()
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount(['permissions', 'users']))
            ->defaultSort('name', 'asc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('guard_name')->badge()->toggleable(),
                TextColumn::make('permissions_count')->label('Permissions')->badge()->color('gray')->sortable(),
                TextColumn::make('users_count')->label('Users')->badge()->color('gray')->sortable(),
                TextColumn::make('created_at')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('guard_name')
                    ->options(fn (): array => Role::query()
                        ->select('guard_name')
                        ->distinct()
                        ->pluck('guard_name', 'guard_name')
                        ->toArray()),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Role')
                ->icon('heroicon-o-user-group')
                ->schema([
                    TextEntry::make('name')->copyable(),
                    TextEntry::make('guard_name')->badge(),
                    TextEntry::make('permissions_count')
                        ->label('Permissions')
                        ->state(fn (Role $record): int => $record->permissions()->count()),
                    TextEntry::make('users_count')
                        ->label('Users with this role')
                        ->state(fn (Role $record): int => $record->users()->count()),
                ])->columns(2),

            Section::make('Assigned permissions')
                ->icon('heroicon-o-key')
                ->schema([
                    TextEntry::make('permissions.name')
                        ->label('')
                        ->listWithLineBreaks()
                        ->badge()
                        ->placeholder('No permissions assigned'),
                ]),
        ]);
    }

    /**
     * Group permissions by dot-prefix so the checkbox-list shows
     * "user.view / user.deactivate" together rather than alphabetised
     * across categories.
     *
     * @return array<string, string>
     */
    private static function groupedPermissionOptions(): array
    {
        $names = Permission::query()->orderBy('name')->pluck('name')->all();

        $byGroup = [];
        foreach ($names as $name) {
            $group = str_contains((string) $name, '.') ? explode('.', (string) $name)[0] : '_';
            $byGroup[$group][] = $name;
        }

        ksort($byGroup);

        $options = [];
        foreach ($byGroup as $names) {
            sort($names);
            foreach ($names as $name) {
                $options[$name] = $name;
            }
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRoles::route('/'),
            'create' => Pages\CreateRole::route('/create'),
            'view' => Pages\ViewRole::route('/{record}'),
            'edit' => Pages\EditRole::route('/{record}/edit'),
        ];
    }
}
