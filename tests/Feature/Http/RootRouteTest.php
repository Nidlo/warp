<?php

declare(strict_types=1);

it('serves nothing at the API root', function (): void {
    $this->get('/')
        ->assertNotFound()
        ->assertDontSee('Laravel');
});

it('keeps the health probe up', function (): void {
    $this->get('/up')->assertSuccessful();
});
