<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Concerns\LogsAdminActions;
use App\Enums\FeatureKey;
use App\Models\Organization;
use App\Models\User;
use App\Services\FeatureSwitches;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Turns each feature on for everyone, for chosen users or for chosen
 * ateliers. Every change is audit-logged with the before and after state.
 *
 * @property Form $form
 */
class FeatureSwitchesPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Feature switches';

    protected static ?int $navigationSort = 24;

    protected static string $view = 'filament.pages.system.feature-switches';

    protected static ?string $slug = 'system/feature-switches';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super-admin') === true;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Every feature is off until it is turned on here, for everyone, for chosen users or for chosen ateliers.';
    }

    public function mount(): void
    {
        $switches = app(FeatureSwitches::class);
        $state = [];
        foreach (FeatureKey::cases() as $feature) {
            $state[$feature->value] = $switches->state($feature);
        }

        $this->form->fill($state);
    }

    public function form(Form $form): Form
    {
        $sections = [];
        foreach (FeatureKey::cases() as $feature) {
            $sections[] = Section::make($feature->label())
                ->description($feature->value)
                ->schema([
                    Toggle::make("{$feature->value}.everyone")
                        ->label('On for everyone'),
                    Select::make("{$feature->value}.users")
                        ->label('On for these users')
                        ->multiple()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => $this->searchUsers($search))
                        ->getOptionLabelsUsing(fn (array $values): array => $this->userLabels(User::query()->whereKey($values))),
                    Select::make("{$feature->value}.organizations")
                        ->label('On for these ateliers')
                        ->multiple()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => Organization::query()
                            ->where('name', 'ilike', "%{$search}%")
                            ->limit(20)
                            ->pluck('name', 'id')
                            ->all())
                        ->getOptionLabelsUsing(fn (array $values): array => Organization::query()
                            ->whereKey($values)
                            ->pluck('name', 'id')
                            ->all()),
                ])
                ->columns(3)
                ->collapsible();
        }

        return $form->schema($sections)->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $switches = app(FeatureSwitches::class);

        $changes = DB::transaction(function () use ($state, $switches): array {
            $changes = [];

            foreach (FeatureKey::cases() as $feature) {
                $before = $switches->state($feature);
                $everyone = (bool) ($state[$feature->value]['everyone'] ?? false);
                $users = array_values($state[$feature->value]['users'] ?? []);
                $organizations = array_values($state[$feature->value]['organizations'] ?? []);

                if ($before['everyone'] === $everyone && $this->sameIds($before['users'], $users) && $this->sameIds($before['organizations'], $organizations)) {
                    continue;
                }

                $switches->update($feature, $everyone, $users, $organizations);
                $changes[$feature->value] = ['before' => $before, 'after' => $switches->state($feature)];
            }

            if ($changes !== []) {
                $this->logAdminAction('system.feature_switches_updated', null, ['changes' => $changes]);
            }

            return $changes;
        });

        Notification::make()
            ->title($changes === [] ? 'No changes' : 'Feature switches saved')
            ->success()
            ->send();
    }

    /**
     * @return array<string, string>
     */
    private function searchUsers(string $search): array
    {
        return $this->userLabels(User::query()
            ->where(function (Builder $query) use ($search): void {
                $query->where('phone', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%")
                    ->orWhere('first_name', 'ilike', "%{$search}%")
                    ->orWhere('last_name', 'ilike', "%{$search}%");
            })
            ->limit(20));
    }

    /**
     * @param  Builder<User>  $query
     * @return array<string, string>
     */
    private function userLabels(Builder $query): array
    {
        return $query->get()
            ->mapWithKeys(fn (User $user): array => [
                $user->id => sprintf('%s - %s', $user->getFilamentName(), $user->phone ?? $user->email ?? '(no contact)'),
            ])
            ->all();
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function sameIds(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return array_map('strval', $a) === array_map('strval', $b);
    }
}
