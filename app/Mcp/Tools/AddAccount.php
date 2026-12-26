<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Account;
use App\Models\User;
use App\Services\AccountService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('add_account')]
#[Description('Add a bank account, cash or wallet with its opening balance.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddAccount extends LedgerTool
{
    /** Account types an AI app may add, with the icon the Vue app shows. */
    public const TYPES = ['cash' => 'wallet', 'bank_account' => 'bank', 'digital_wallet' => 'smartphone'];

    public function __construct(private readonly AccountService $accounts) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'type' => ['required', Rule::in(array_keys(self::TYPES))],
            'opening_balance' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'opening_date' => ['nullable', ...$this->pastDateRules($user)],
        ]);

        $same = $user->accounts()->get()->first(fn (Account $account) => $this->sameName($account->name, $data['name']));

        if ($same) {
            throw new LedgerException("There is already an account named {$same->name}".($same->is_active ? '.' : ', but it is archived. Use restore_account with id '.$same->id.'.'));
        }

        $account = $this->accounts->create([
            'name' => $data['name'],
            'type' => 'asset',
            'subtype' => $data['type'],
            'icon' => self::TYPES[$data['type']],
            'opening_balance' => $data['opening_balance'] ?? 0,
            'opening_date' => $data['opening_date'] ?? $this->today($user),
        ]);
        $saved = Present::account($account);

        return $this->done("Added {$account->name} with ".Money::format($account->balance).'.', ['account' => $saved], after: $saved);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->min(2)->max(60)->required(),
            'type' => $schema->string()->enum(array_keys(self::TYPES))->required(),
            'opening_balance' => $schema->number()->min(0)->description('Rupees in it on the opening date, 0 if left out'),
            'opening_date' => $schema->string()->description('YYYY-MM-DD, today if left out'),
        ];
    }
}
