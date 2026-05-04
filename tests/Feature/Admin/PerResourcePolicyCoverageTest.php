<?php

declare(strict_types=1);

/**
 * QA-AD-PERM-004 — Lock-in posture: every Filament Resource has a matching
 * Policy file. If a future Resource lands without a Policy, this test fails
 * loudly so it can't ship without authorization gates.
 */

use Filament\Resources\Resource;

it('has a matching Policy for every Filament Resource', function (): void {
    $resourcePaths = glob(app_path('Filament/Resources/*.php'));
    expect($resourcePaths)->not->toBeEmpty();

    $missing = [];
    $checked = 0;

    foreach ($resourcePaths as $path) {
        $base = basename($path, '.php');
        $resourceClass = "App\\Filament\\Resources\\{$base}";

        if (! class_exists($resourceClass) || ! is_subclass_of($resourceClass, Resource::class)) {
            continue;
        }

        $modelClass = $resourceClass::getModel();
        if ($modelClass === null) {
            continue;
        }

        // Map App\Models\User -> UserPolicy; Spatie\Permission\Models\Role
        // -> RolePolicy. Take the short name only.
        $modelShort = class_basename($modelClass);
        $policyClass = "App\\Policies\\{$modelShort}Policy";
        $policyPath = app_path("Policies/{$modelShort}Policy.php");

        $checked++;

        if (! file_exists($policyPath) || ! class_exists($policyClass)) {
            $missing[$base] = $policyClass;
        }
    }

    expect($missing)
        ->toBe([], sprintf(
            'Resources without a matching Policy (checked %d): %s',
            $checked,
            json_encode($missing, JSON_PRETTY_PRINT)
        ));

    expect($checked)->toBeGreaterThanOrEqual(15); // sanity: catch a directory move
});
