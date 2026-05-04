<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\DesignerProfileResource\Pages;
use App\Models\DesignerProfile;
use Filament\Forms\Components\Section as FormSection;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * AD-NIDLO-DESIGNER-01..08 — Designer-side moderation surface. Mirrors the
 * UserResource pattern but adds: portfolio moderation actions (Hide /
 * Force-delete by JSONB index, since portfolio_images is an array column not
 * a HasMany), pricing-typo correction (the "GHS vs pesewas" scenario from
 * ROADMAP_ADMIN), and a hard-delete cascade that cancels every active order
 * via OrderService::cancelOrder before soft-deleting the DesignerProfile.
 * The user account itself is preserved per CLAUDE.md decision #9 (capability
 * model — they keep client capability).
 */
class DesignerProfileResource extends Resource
{
    protected static ?string $model = DesignerProfile::class;

    protected static ?string $navigationIcon = 'heroicon-o-scissors';

    protected static ?string $navigationGroup = 'People';

    protected static ?string $navigationLabel = 'Designers';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'display_name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class])
            ->with(['user', 'user.verificationDocuments']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                FormSection::make('Profile')
                    ->schema([
                        TextInput::make('display_name')->maxLength(100),
                        Textarea::make('bio')->maxLength(2000)->rows(4)->columnSpanFull(),
                    ])->columns(2),

                FormSection::make('Pricing')
                    ->description('Stored as pesewas integers. The "GHS X.XX" preview below the field updates as you type.')
                    ->schema([
                        TextInput::make('pricing_min')
                            ->label('Pricing min (pesewas)')
                            ->numeric()
                            ->minValue(0)
                            ->helperText(fn ($state): string => $state === null
                                ? '—'
                                : 'Preview: GHS '.number_format(((int) $state) / 100, 2)),
                        TextInput::make('pricing_max')
                            ->label('Pricing max (pesewas)')
                            ->numeric()
                            ->minValue(0)
                            ->helperText(fn ($state): string => $state === null
                                ? '—'
                                : 'Preview: GHS '.number_format(((int) $state) / 100, 2)),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('display_name')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('slug')
                    ->copyable()
                    ->placeholder('—')
                    ->limit(20)
                    ->toggleable(),
                TextColumn::make('user.full_name')
                    ->label('Account')
                    ->searchable(['users.first_name', 'users.last_name'])
                    ->placeholder('—'),
                TextColumn::make('user.country_code')
                    ->label('Country')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('specializations_count')
                    ->label('Specs')
                    ->state(fn (DesignerProfile $record): int => is_array($record->specializations) ? count($record->specializations) : 0)
                    ->toggleable(),
                TextColumn::make('pricing_range')
                    ->label('Pricing')
                    ->state(fn (DesignerProfile $record): string => self::formatPriceRange($record))
                    ->toggleable(),
                TextColumn::make('years_of_experience')
                    ->label('Yrs')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_accepting_orders')
                    ->label('Accepting')
                    ->boolean(),
                IconColumn::make('user.is_verified')
                    ->label('Verified')
                    ->boolean()
                    ->toggleable(),
                TextColumn::make('rating_avg')
                    ->label('Rating')
                    ->formatStateUsing(fn ($state): string => $state > 0 ? number_format((float) $state, 2).'★' : '—')
                    ->sortable(),
                TextColumn::make('total_reviews')
                    ->label('Reviews')
                    ->toggleable()
                    ->sortable(),
                TextColumn::make('profile_views_count')
                    ->label('Views')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Joined')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_accepting_orders')->label('Accepting orders'),
                TernaryFilter::make('user.is_verified')
                    ->label('Verified user')
                    ->queries(
                        true: fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('is_verified', true)),
                        false: fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('is_verified', false)),
                    ),
                SelectFilter::make('country_code')
                    ->label('Country')
                    ->options(fn (): array => \App\Models\User::query()
                        ->whereNotNull('country_code')
                        ->distinct()
                        ->pluck('country_code', 'country_code')
                        ->toArray())
                    ->query(fn (Builder $q, array $data): Builder => $q->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $code) => $q->whereHas('user', fn (Builder $u) => $u->where('country_code', $code)),
                    )),
                SelectFilter::make('specialization')
                    ->label('Specialization')
                    ->options(fn (): array => \App\Models\Specialization::query()
                        ->orderBy('name')
                        ->pluck('name', 'name')
                        ->toArray())
                    ->query(fn (Builder $q, array $data): Builder => $q->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $name) => $q->whereJsonContains('specializations', $name),
                    )),
                TrashedFilter::make(),
            ])
            ->bulkActions([]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make('Profile')
                    ->schema([
                        TextEntry::make('display_name')->placeholder('—'),
                        TextEntry::make('slug')->copyable()->placeholder('—'),
                        TextEntry::make('user.full_name')->label('Account')->placeholder('—'),
                        TextEntry::make('user.country_code')->badge()->label('Country'),
                        TextEntry::make('user.is_verified')
                            ->label('Verification')
                            ->badge()
                            ->color(fn ($state): string => $state ? 'success' : 'gray')
                            ->formatStateUsing(fn ($state): string => $state ? 'Verified' : 'Unverified'),
                        TextEntry::make('is_accepting_orders')
                            ->badge()
                            ->color(fn ($state): string => $state ? 'success' : 'warning')
                            ->formatStateUsing(fn ($state): string => $state ? 'Accepting' : 'Paused'),
                        TextEntry::make('bio')->columnSpanFull()->placeholder('—'),
                    ])->columns(3),

                Section::make('Pricing + experience')
                    ->schema([
                        TextEntry::make('pricing_min')
                            ->label('Pricing min')
                            ->formatStateUsing(fn (?int $state): string => $state === null ? '—' : 'GHS '.number_format($state / 100, 2)),
                        TextEntry::make('pricing_max')
                            ->label('Pricing max')
                            ->formatStateUsing(fn (?int $state): string => $state === null ? '—' : 'GHS '.number_format($state / 100, 2)),
                        TextEntry::make('years_of_experience')->placeholder('—'),
                    ])->columns(3),

                Section::make('Specializations')
                    ->schema([
                        TextEntry::make('specializations')
                            ->badge()
                            ->placeholder('No specializations set')
                            ->columnSpanFull(),
                    ]),

                Section::make('Stats')
                    ->schema([
                        TextEntry::make('rating_avg')->label('Rating')->formatStateUsing(fn ($state): string => number_format((float) $state, 2).' ★'),
                        TextEntry::make('total_reviews')->label('Reviews'),
                        TextEntry::make('orders_completed'),
                        TextEntry::make('on_time_rate')->label('On-time %')->formatStateUsing(fn ($state): string => number_format((float) $state, 1).'%'),
                        TextEntry::make('profile_views_count')->label('Views (all time)'),
                        TextEntry::make('profile_views_this_week')->label('Views (this week)'),
                        TextEntry::make('profile_completeness')->label('Profile completeness')->formatStateUsing(fn ($state): string => $state.'%'),
                    ])->columns(4),

                Section::make('Portfolio')
                    ->description('Use the header actions to Hide an image (sets is_hidden flag on the JSONB row; frontend filter is a follow-up) or Force-delete (removes from the row; ImageKit cleanup runs via the weekly orphan-cleanup cron).')
                    ->schema([
                        RepeatableEntry::make('portfolio_images')
                            ->label('')
                            ->columnSpanFull()
                            ->schema([
                                ImageEntry::make('url')->label('')->square()->size(160),
                                TextEntry::make('caption')->label('Caption')->placeholder('—'),
                                TextEntry::make('order')->label('Order'),
                                TextEntry::make('is_hidden')
                                    ->label('Hidden')
                                    ->badge()
                                    ->color(fn ($state): string => $state ? 'danger' : 'gray')
                                    ->formatStateUsing(fn ($state): string => $state ? 'Hidden' : 'Visible'),
                            ])->columns(4),
                    ]),
            ]);
    }

    private static function formatPriceRange(DesignerProfile $record): string
    {
        if ($record->pricing_min === null && $record->pricing_max === null) {
            return '—';
        }

        $min = $record->pricing_min !== null ? 'GHS '.number_format($record->pricing_min / 100, 2) : '—';
        $max = $record->pricing_max !== null ? 'GHS '.number_format($record->pricing_max / 100, 2) : '—';

        return $min.' – '.$max;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDesignerProfiles::route('/'),
            'view' => Pages\ViewDesignerProfile::route('/{record}'),
            'edit' => Pages\EditDesignerProfile::route('/{record}/edit'),
        ];
    }
}
