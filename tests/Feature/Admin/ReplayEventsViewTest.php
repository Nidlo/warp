<?php

declare(strict_types=1);

it('lists applied webhook events in order with numbered badges and the escalation note', function (): void {
    $html = view('filament.admin.replay-events', ['events' => ['evt_first_111', 'evt_second_222']])->render();

    expect($html)
        ->toContain('evt_first_111')
        ->toContain('evt_second_222')
        ->toContain('webhook-replay attack')
        ->and(strpos($html, 'evt_first_111'))->toBeLessThan(strpos($html, 'evt_second_222'));
});
