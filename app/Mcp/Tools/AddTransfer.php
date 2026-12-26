<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\TransactionService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('add_transfer')]
#[Description('Move money between two of the user\'s own accounts, for example an ATM withdrawal or a SIP instalment. This is not an expense.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddTransfer extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'from_account' => ['required', 'string', 'max:255'],
            'to_account' => ['required', 'string', 'max:255'],
            'amount' => ['required', ...$this->amountRules()],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'note' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'request_id' => ['required', 'uuid'],
        ]);
        $from = $this->accountByName($user, $data['from_account']);
        $to = $this->accountByName($user, $data['to_account']);

        if ($from->is($to)) {
            throw new LedgerException('The two accounts of a transfer must be different.');
        }

        $entry = $this->transactions->createTransaction([
            'type' => 'transfer',
            'amount' => $data['amount'],
            'account_id' => $from->id,
            'to_account_id' => $to->id,
            'transaction_date' => $data['date'] ?? $this->today($user),
            'request_id' => $data['request_id'],
        ] + $this->texts($data, ['note' => 'title', 'description' => 'description', 'reference' => 'reference_number']), allowNegative: false);

        $from->refresh();
        $to->refresh();
        $saved = Present::entry($entry);

        return $this->done(
            ($entry->wasRecentlyCreated ? 'Moved ' : 'This was already saved, so nothing was moved again: ')
                .Money::format($entry->amount)." from {$from->name} to {$to->name} on {$saved['date']}."
                ." {$from->name} now has ".Money::format($from->balance).", {$to->name} has ".Money::format($to->balance).'.',
            ['entry' => $saved, 'from_balance' => (float) $from->balance, 'to_balance' => (float) $to->balance],
            after: $saved,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from_account' => $schema->string()->description('Exact name of the account the money leaves')->required(),
            'to_account' => $schema->string()->description('Exact name of the account the money goes to')->required(),
            'amount' => $schema->number()->min(0.01)->max(config('mcp.max_amount'))->description('Rupees, e.g. 5000')->required(),
            'date' => $schema->string()->description('YYYY-MM-DD, today if left out'),
            'note' => $schema->string()->description('Short note, e.g. December SIP'),
            'description' => $schema->string()->description('Longer details, only if the user gives them'),
            'reference' => $schema->string()->description('Receipt or UPI reference, only if the user gives one'),
            'request_id' => $schema->string()->format('uuid')->description('A new UUID for every transfer; repeat it only when retrying the same call')->required(),
        ];
    }
}
