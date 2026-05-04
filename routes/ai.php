<?php

declare(strict_types=1);

use App\Mcp\Servers\StitchHub;
use Laravel\Mcp\Facades\Mcp;

// MCP exposes RunArtisan + RunMigrations — development-only.
// Returning 404 (not 403) avoids fingerprinting in production.
abort_if(app()->isProduction(), 404);

Mcp::local('stitchhub', StitchHub::class);
