<?php

declare(strict_types=1);

use App\Concerns\LogsAdminActions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Sentry\Breadcrumb;
use Sentry\State\Scope;

use function Sentry\configureScope;

uses(RefreshDatabase::class);

it('adds a Sentry breadcrumb every time logAdminAction writes', function (): void {
    $actor = User::factory()->create();
    $subject = User::factory()->create();
    // logAdminAction() reads Auth::id() for actor_id, which is NOT NULL on
    // the audit_logs table — gate the test through actingAs so the insert
    // succeeds and the breadcrumb fires after.
    $this->actingAs($actor);

    $consumer = new class
    {
        use LogsAdminActions;

        public function fire(User $subject): void
        {
            $this->logAdminAction('test.action', $subject, ['hint' => 'breadcrumb-canary']);
        }
    };

    $consumer->fire($subject);

    /** @var Breadcrumb[] $breadcrumbs */
    $breadcrumbs = [];
    // Sentry's Scope keeps $breadcrumbs private and exposes no read API
    // (it's typically read via applyToEvent at flush time). Use reflection
    // to peek at the in-memory list — this test is a wiring assertion, not
    // a transport-level integration test.
    configureScope(function (Scope $scope) use (&$breadcrumbs): void {
        $reflection = new ReflectionProperty($scope, 'breadcrumbs');
        $reflection->setAccessible(true);
        $breadcrumbs = $reflection->getValue($scope);
    });

    $matching = collect($breadcrumbs)->filter(fn (Breadcrumb $b) => $b->getCategory() === 'admin.action');
    expect($matching)->toHaveCount(1);

    /** @var Breadcrumb $crumb */
    $crumb = $matching->first();
    expect($crumb->getMessage())->toBe('test.action');
    expect($crumb->getLevel())->toBe(Breadcrumb::LEVEL_INFO);

    $metadata = $crumb->getMetadata();
    expect($metadata['subject_type'])->toBe($subject->getMorphClass());
    expect($metadata['subject_id'])->toBe($subject->id);
    expect($metadata['actor_id'])->toBe($actor->id);
    expect($metadata['hint'])->toBe('breadcrumb-canary');
});
