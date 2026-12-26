<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Any app can register itself, but only ones that send the user back to
    | these addresses are accepted. "http://localhost" covers localhost and
    | 127.0.0.1 on any port (Claude Code and the MCP Inspector).
    |
    | Add "https://chatgpt.com" here when ChatGPT is going to be connected.
    |
    */

    'redirect_domains' => [
        'https://claude.ai',
        'http://localhost',
    ],

    'custom_schemes' => [],

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | Null means this application itself: url('/').
    |
    */

    'authorization_server' => null,

    /*
    |--------------------------------------------------------------------------
    | Limits for the tools
    |--------------------------------------------------------------------------
    |
    | max_amount: the largest single entry an AI app may record, in rupees.
    | removals_per_hour: how many entries, accounts and categories together
    | it may delete or archive in one hour.
    |
    */

    'max_amount' => (float) env('MCP_MAX_AMOUNT', 200000),

    'removals_per_hour' => (int) env('MCP_REMOVALS_PER_HOUR', 10),

    'clients' => [],

];
