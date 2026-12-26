<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\TransactionService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('add_transaction')]
#[Description('Record one expense or income. For money moved between the user\'s own accounts use add_transfer instead.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddTransaction extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['expense', 'income'])],
            'amount' => ['required', ...$this->amountRules()],
            'account' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:255'],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'note' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'request_id' => ['required', 'uuid'],
        ]);

        $entry = $this->transactions->createTransaction([
            'type' => $data['type'],
            'amount' => $data['amount'],
            'account_id' => $this->accountByName($user, $data['account'])->id,
            'category_id' => $this->categoryByName($user, $data['category'], $data['type'])->id,
            'transaction_date' => $data['date'] ?? $this->today($user),
            'request_id' => $data['request_id'],
        ] + $this->texts($data, ['note' => 'title', 'description' => 'description', 'reference' => 'reference_number']), allowNegative: false);

        $account = $entry->account()->first();
        $saved = Present::entry($entry);

        return $this->done(
            ($entry->wasRecentlyCreated ? 'Saved' : 'This was already saved, so nothing was added again')
                .': '.$data['type'].' of '.Money::format($entry->amount)." in {$saved['category']} ".($data['type'] === 'income' ? 'into' : 'from')." {$account->name} on {$saved['date']}."
                ." {$account->name} now has ".Money::format($account->balance).'.',
            ['entry' => $saved, 'account_balance' => (float) $account->balance],
            after: $saved,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(['expense', 'income'])->required(),
            'amount' => $schema->number()->min(0.01)->max(config('mcp.max_amount'))->description('Rupees, e.g. 249.50')->required(),
            'account' => $schema->string()->description('Exact account name from list_accounts')->required(),
            'category' => $schema->string()->description('Exact category name from list_categories')->required(),
            'date' => $schema->string()->description('YYYY-MM-DD, today if left out'),
            'note' => $schema->string()->description('Short note, e.g. lunch with team'),
            'description' => $schema->string()->description('Longer details, only if the user gives them'),
            'reference' => $schema->string()->description('Receipt or UPI reference, only if the user gives one'),
            'request_id' => $schema->string()->format('uuid')->description('A new UUID for every entry; repeat it only when retrying the same call')->required(),
        ];
    }
}
