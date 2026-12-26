<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Mcp\LedgerServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Discovery and app registration are public by design, so they are rate limited.
Route::middleware('throttle:oauth')->group(fn () => Mcp::oauthRoutes());

Mcp::web('/mcp', LedgerServer::class)->middleware(['auth:api', EnsureUserIsActive::class, 'throttle:mcp']);
