<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('list_accounts')]
class ListAccounts extends Tool
{
    public function handle(Request $request): Response
    {
        return Response::json(['accounts' => $request->user()->accounts()->pluck('name')]);
    }
}
