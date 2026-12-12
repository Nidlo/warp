<?php

namespace Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * The admin panel authenticates on its own `admin` guard. A test that
     * signs in without naming a guard is signed in on that guard as well,
     * so Filament page tests see the user the way the panel would.
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        if ($guard === null) {
            $this->app['auth']->guard('admin')->setUser($user);
        }

        return parent::actingAs($user, $guard);
    }
}
