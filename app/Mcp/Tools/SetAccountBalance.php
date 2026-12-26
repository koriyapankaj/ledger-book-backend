<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\AccountService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('set_account_balance')]
#[Description('Make the balance of one account exactly the amount the user says, e.g. "set my cash to 90". It adds an adjustment entry for the difference, so the history stays correct. Without confirm it changes nothing and says what it would do.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class SetAccountBalance extends LedgerTool
{
    public function __construct(private readonly AccountService $accounts) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'account' => ['required', 'string', 'max:255'],
            'balance' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:200'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $account = $this->accountByName($user, $data['account']);
        $now = (float) $account->balance;
        $difference = Money::toPaise($data['balance']) - Money::toPaise($now);

        if ($difference === 0) {
            return $this->done("{$account->name} already has exactly ".Money::format($now).', so nothing was added.', ['balance' => $now]);
        }

        if (! $this->confirmed($request)) {
            return $this->askFirst("{$account->name} would go from ".Money::format($now).' to '.Money::format($data['balance']).'.', [
                'account' => $account->name,
                'balance_now' => $now,
                'balance_after' => (float) $data['balance'],
                'adjustment' => ['type' => $difference > 0 ? 'income' : 'expense', 'amount' => abs($difference) / 100, 'category' => AccountService::ADJUSTMENT],
            ]);
        }

        $entry = Present::entry($this->accounts->setBalance($account, $data['balance'], $data['note'] ?? null));
        $balance = (float) $account->refresh()->balance;

        return $this->done(
            "{$account->name} now has exactly ".Money::format($balance).'. The difference was saved as entry '.$entry['id'].'; delete that entry to undo this.',
            ['balance' => $balance, 'entry' => $entry],
            ['balance' => $now],
            ['balance' => $balance],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'account' => $schema->string()->description('Exact account name from list_accounts')->required(),
            'balance' => $schema->number()->min(0)->description('What the account really holds, in rupees')->required(),
            'note' => $schema->string()->description('Why, e.g. counted my wallet'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this'),
        ];
    }
}
