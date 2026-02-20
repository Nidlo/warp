<?php

declare(strict_types=1);

use App\Mcp\Servers\StitchHub;
use Laravel\Mcp\Facades\Mcp;

Mcp::local('stitchhub', StitchHub::class);
