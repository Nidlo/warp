<?php

declare(strict_types=1);

use App\Mcp\Servers\StitchHub;
use Laravel\Mcp\Facades\Mcp;

// MCP exposes RunArtisan + RunMigrations — development-only. We gate
// registration instead of aborting at file-load time, otherwise
// `package:discover` (which boots the app without an .env, defaulting to
// production) blows up before any request is ever served.
if (! app()->isProduction()) {
    Mcp::local('stitchhub', StitchHub::class);
}
