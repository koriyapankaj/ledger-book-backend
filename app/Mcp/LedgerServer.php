<?php

namespace App\Mcp;

use App\Mcp\Tools\ListAccounts;
use Laravel\Mcp\Server;

class LedgerServer extends Server
{
    protected array $tools = [ListAccounts::class];
}
