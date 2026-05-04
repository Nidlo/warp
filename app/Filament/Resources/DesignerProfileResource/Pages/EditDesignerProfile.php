<?php

declare(strict_types=1);

namespace App\Filament\Resources\DesignerProfileResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\DesignerProfileResource;
use App\Models\DesignerProfile;
use Filament\Resources\Pages\EditRecord;

class EditDesignerProfile extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = DesignerProfileResource::class;

    /** @var array<string, mixed> */
    private array $originalSnapshot = [];

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function beforeSave(): void
    {
        /** @var DesignerProfile $record */
        $record = $this->record;

        // Snapshot pre-save state before Filament's update fires; getOriginal()
        // is refreshed to current values inside afterSave so it can't be used
        // for before/after diffs.
        $this->originalSnapshot = [
            'pricing_min' => $record->pricing_min,
            'pricing_max' => $record->pricing_max,
        ];
    }

    protected function afterSave(): void
    {
        /** @var DesignerProfile $record */
        $record = $this->record;

        $changes = $record->getChanges();
        $changedKeys = array_keys($changes);

        // Distinct audit key for pricing edits with before/after values so
        // finance + ops can spot the GHS-vs-pesewas typo pattern on review
        // (designer typed 100 thinking GHS, stored as 100 pesewas = GHS 1.00).
        if (in_array('pricing_min', $changedKeys, true) || in_array('pricing_max', $changedKeys, true)) {
            $this->logAdminAction('designer.pricing_updated', $record, [
                'before' => $this->originalSnapshot,
                'after' => [
                    'pricing_min' => $record->pricing_min,
                    'pricing_max' => $record->pricing_max,
                ],
            ]);
        }

        $this->logAdminAction('designer.profile_updated', $record, [
            'changed' => $changedKeys,
        ]);
    }
}
