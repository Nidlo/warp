<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\RelationManagers;
use App\Models\User;
use Filament\Forms\Components\Section as FormSection;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Support team's primary workflow surface. Read-only
 * list with full PII visible (banner shown), edit limited to identity fields
 * (phone is immutable post-signup, email change goes through a verification
 * flow on the PWA), and a battery of audit-logged actions: suspend, force-
 * logout, trust-level edit, GDPR export, and RTBF cascade. Bulk-export and
 * impersonate land in later sprints (impersonation needs a library install).
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationGroup = 'People';

    protected static ?string $navigationLabel = 'Users';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'full_name';

    public static function getEloquentQuery(): Builder
    {
        // Include soft-deleted users so the Restore flow can find RTBF'd
        // accounts within their 30-day recovery window. The TrashedFilter
        // on the table defaults to "without trashed" so the list still
        // looks normal for day-to-day support work.
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class])
            ->with(['roles', 'designerProfile']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                FormSection::make('Identity')
                    ->icon('heroicon-o-identification')
                    ->description('Phone is immutable post-signup. Email changes route through the verification flow on the PWA - admin cannot bypass that.')
                    ->schema([
                        TextInput::make('first_name')->maxLength(100),
                        TextInput::make('other_names')->maxLength(100),
                        TextInput::make('last_name')->maxLength(100),
                        TextInput::make('country_code')
                            ->label('Country code')
                            ->placeholder('GH')
                            ->maxLength(5)
                            ->required(),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('last_active_at', 'desc')
            ->columns([
                TextColumn::make('phone')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('email')
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('full_name')
                    ->label('Full name')
                    ->placeholder('-')
                    ->searchable(['first_name', 'last_name', 'other_names']),
                TextColumn::make('country_code')
                    ->label('Country')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('roles.name')
                    ->label('Roles')
                    ->badge()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('account_status')
                    ->label('Status')
                    ->state(fn (User $record): string => self::accountStatus($record))
                    ->badge()
                    ->color(fn (string $state): string => self::accountStatusColor($state)),
                TextColumn::make('is_verified')
                    ->label('Verified')
                    ->badge()
                    ->color(fn ($state): string => $state ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state): string => $state ? 'Verified' : 'Unverified')
                    ->toggleable(),
                TextColumn::make('trust_level')
                    ->label('Trust')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'restricted' => 'danger',
                        'trusted' => 'success',
                        'standard' => 'info',
                        default => 'gray',
                    })
                    ->toggleable(),
                TextColumn::make('onboarded_at')
                    ->label('Onboarded')
                    ->since()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('last_active_at')
                    ->label('Last active')
                    ->since()
                    ->placeholder('Never')
                    ->sortable(),
                TextColumn::make('deactivated_at')
                    ->label('Suspended')
                    ->since()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('warning_count')
                    ->label('Warnings')
                    ->badge()
                    ->color(fn (?int $state): string => match (true) {
                        ($state ?? 0) >= 3 => 'danger',
                        ($state ?? 0) >= 1 => 'warning',
                        default => 'gray',
                    })
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Joined')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('country_code')
                    ->label('Country')
                    ->options(fn (): array => User::query()
                        ->whereNotNull('country_code')
                        ->distinct()
                        ->pluck('country_code', 'country_code')
                        ->toArray()),
                SelectFilter::make('roles')
                    ->label('Role')
                    ->relationship('roles', 'name'),
                TernaryFilter::make('is_verified')->label('Verified'),
                TernaryFilter::make('suspended')
                    ->label('Suspended')
                    ->placeholder('All')
                    ->trueLabel('Suspended only')
                    ->falseLabel('Active only')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('deactivated_at'),
                        false: fn (Builder $q) => $q->whereNull('deactivated_at'),
                    ),
                TernaryFilter::make('reported')
                    ->label('Reported')
                    ->placeholder('All')
                    ->trueLabel('With open reports')
                    ->falseLabel('No open reports')
                    ->queries(
                        // Cross-source: open reports against the
                        // user themselves OR against any of their messages /
                        // designer profile / reviews.
                        true: fn (Builder $q) => $q->whereExists(function ($sub) {
                            $sub->from('reports')
                                ->where('reports.status', 'open')
                                ->where(function ($w) {
                                    $w->where(function ($q) {
                                        $q->where('reports.target_type', User::class)
                                            ->whereColumn('reports.target_id', 'users.id');
                                    })->orWhere(function ($q) {
                                        $q->where('reports.target_type', \App\Models\DesignerProfile::class)
                                            ->whereIn('reports.target_id', function ($sq) {
                                                $sq->select('id')->from('designer_profiles')
                                                    ->whereColumn('user_id', 'users.id');
                                            });
                                    });
                                });
                        }),
                        false: fn (Builder $q) => $q->whereNotExists(function ($sub) {
                            $sub->from('reports')
                                ->where('reports.status', 'open')
                                ->where(function ($w) {
                                    $w->where(function ($q) {
                                        $q->where('reports.target_type', User::class)
                                            ->whereColumn('reports.target_id', 'users.id');
                                    })->orWhere(function ($q) {
                                        $q->where('reports.target_type', \App\Models\DesignerProfile::class)
                                            ->whereIn('reports.target_id', function ($sq) {
                                                $sq->select('id')->from('designer_profiles')
                                                    ->whereColumn('user_id', 'users.id');
                                            });
                                    });
                                });
                        }),
                    ),
                SelectFilter::make('trust_level')
                    ->options([
                        'new' => 'New',
                        'standard' => 'Standard',
                        'trusted' => 'Trusted',
                        'restricted' => 'Restricted',
                    ]),
                Filter::make('onboarded_range')
                    ->form([
                        \Filament\Forms\Components\DatePicker::make('from')->label('Onboarded from'),
                        \Filament\Forms\Components\DatePicker::make('until')->label('Onboarded until'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('onboarded_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('onboarded_at', '<=', $date))),
                Filter::make('created_range')
                    ->form([
                        \Filament\Forms\Components\DatePicker::make('from')->label('Joined from'),
                        \Filament\Forms\Components\DatePicker::make('until')->label('Joined until'),
                    ])
                    ->query(fn (Builder $q, array $data): Builder => $q
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
                TrashedFilter::make(),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Identity')
                    ->icon('heroicon-o-identification')
                    ->description('PII visible - every action on this page is audit-logged.')
                    ->schema([
                        TextEntry::make('full_name')->placeholder('-'),
                        TextEntry::make('phone')->copyable(),
                        TextEntry::make('email')->copyable()->placeholder('-'),
                        TextEntry::make('country_code')->badge(),
                        TextEntry::make('city')->placeholder('-'),
                        TextEntry::make('roles.name')
                            ->label('Roles')
                            ->badge()
                            ->placeholder('No roles assigned'),
                    ])->columns(3),

                Section::make('Status')
                    ->icon('heroicon-o-shield-check')
                    ->schema([
                        TextEntry::make('account_status')
                            ->label('Account')
                            ->state(fn (User $record): string => self::accountStatus($record))
                            ->badge()
                            ->color(fn (string $state): string => self::accountStatusColor($state)),
                        TextEntry::make('is_verified')
                            ->badge()
                            ->color(fn ($state): string => $state ? 'success' : 'gray')
                            ->formatStateUsing(fn ($state): string => $state ? 'Verified' : 'Unverified'),
                        TextEntry::make('trust_level')
                            ->badge()
                            ->color(fn (string $state): string => match ($state) {
                                'restricted' => 'danger',
                                'trusted' => 'success',
                                'standard' => 'info',
                                default => 'gray',
                            }),
                        TextEntry::make('deactivated_at')
                            ->label('Suspended at')
                            ->dateTime()
                            ->placeholder('Active'),
                        TextEntry::make('onboarded_at')->dateTime()->placeholder('-'),
                        TextEntry::make('last_active_at')->dateTime()->placeholder('Never'),
                        TextEntry::make('created_at')->label('Joined')->dateTime(),
                    ])->columns(3),

                Section::make('T&C consent')
                    ->icon('heroicon-o-document-check')
                    ->description('Schema only stores latest acceptance. Full history (with IP) requires the t_and_c_acceptances table - pending product decision.')
                    ->schema([
                        TextEntry::make('terms_accepted_at')->label('Accepted at')->dateTime()->placeholder('Not accepted'),
                        TextEntry::make('terms_accepted_version')->label('Version')->placeholder('-'),
                    ])->columns(2),
            ]);
    }

    /**
     * Deactivated (soft-deleted, inside the recovery window) outranks a suspension.
     */
    private static function accountStatus(User $record): string
    {
        return match (true) {
            $record->trashed() => 'Deactivated',
            $record->isSuspended() => 'Suspended',
            default => 'Active',
        };
    }

    private static function accountStatusColor(string $status): string
    {
        return match ($status) {
            'Deactivated' => 'danger',
            'Suspended' => 'warning',
            default => 'success',
        };
    }

    /**
     * @return array<class-string>
     */
    public static function getRelations(): array
    {
        return [
            RelationManagers\ClientOrdersRelationManager::class,
            RelationManagers\PaymentsRelationManager::class,
            RelationManagers\VerificationDocumentsRelationManager::class,
            RelationManagers\WalletAccountsRelationManager::class,
            RelationManagers\SessionsRelationManager::class,
            RelationManagers\NotificationConsentsRelationManager::class,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'view' => Pages\ViewUser::route('/{record}'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
