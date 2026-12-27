<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_entry')]
#[Description('Change anything about one entry, including its type, e.g. when an expense was really a loan. Pass its id and only the fields to change. Without confirm it changes nothing and reads back the entry as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateEntry extends LedgerTool
{
    /** The one field besides the account that each type has. */
    private const NEEDS = [
        'income' => 'category',
        'expense' => 'category',
        'transfer' => 'to_account',
        'lent' => 'contact',
        'borrowed' => 'contact',
        'repayment_in' => 'contact',
        'repayment_out' => 'contact',
    ];

    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'type' => ['nullable', Rule::in(array_keys(self::NEEDS))],
            'amount' => ['nullable', ...$this->amountRules()],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'account' => ['nullable', 'string', 'max:255'],
            'to_account' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'contact' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $entry = $this->entry($user, $data['id']);
        $this->ensureOpen($entry);

        $current = Present::entry($entry);
        $changes = $this->changes($user, $entry, $data);
        $this->transactions->ensureBillStillFits($entry, $changes);
        $after = $this->after($entry, $changes);

        if ($after == $current) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the entry now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $saved = Present::entry($this->transactions->updateTransaction($entry, $changes, allowNegative: false));

        return $this->done("Entry {$entry->id} was changed.", ['entry' => $saved], $current, $saved);
    }

    private function changes(User $user, Transaction $entry, array $data): array
    {
        $type = $data['type'] ?? $entry->type;
        $needed = self::NEEDS[$type];
        $given = array_intersect(['category', 'to_account', 'contact'], array_keys(array_filter($data)));

        foreach (array_diff($given, [$needed]) as $useless) {
            throw new LedgerException("An entry of type {$type} has no {$useless}. If it should become something else, pass the new type too.");
        }

        // What the old type had is kept only if the new type means the same by it.
        $keeps = $needed === self::NEEDS[$entry->type] && ($needed !== 'category' || $type === $entry->type);

        if (! $given && ! $keeps) {
            throw new LedgerException('To make this '.$type.', also pass '.($needed === 'category' ? "an {$type} category." : "a {$needed}."));
        }

        $changes = array_filter([
            'type' => $data['type'] ?? null,
            'amount' => $data['amount'] ?? null,
            'transaction_date' => $data['date'] ?? null,
            'account_id' => isset($data['account']) ? $this->accountByName($user, $data['account'])->id : null,
        ]) + $this->texts($data, ['note' => 'title', 'description' => 'description', 'reference' => 'reference_number']);

        if ($given) {
            $changes[$needed.'_id'] = match ($needed) {
                'category' => $this->categoryByName($user, $data['category'], $type)->id,
                'to_account' => $this->accountByName($user, $data['to_account'])->id,
                'contact' => $this->contactByName($user, $data['contact'])->id,
            };
        }

        if ($type === 'transfer' && ($changes['to_account_id'] ?? $entry->to_account_id) === ($changes['account_id'] ?? $entry->account_id)) {
            throw new LedgerException('The two accounts of a transfer must be different.');
        }

        return $changes;
    }

    /**
     * How the entry would look, without saving it.
     */
    private function after(Transaction $entry, array $changes): array
    {
        $preview = $entry->replicate()->fill($changes);
        $preview->id = $entry->id;

        foreach (array_diff(['category', 'to_account', 'contact'], [self::NEEDS[$preview->type]]) as $unused) {
            $preview->{$unused.'_id'} = null;
        }

        return Present::entry($preview);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Entry id from find_entries')->required(),
            'type' => $schema->string()->enum(array_keys(self::NEEDS))->description('New type. income and expense need a category, transfer a to_account, the others a contact'),
            'amount' => $schema->number()->min(0.01)->max(config('mcp.max_amount'))->description('New amount in rupees'),
            'date' => $schema->string()->description('New date, YYYY-MM-DD'),
            'account' => $schema->string()->description('New account (for a transfer: where the money leaves)'),
            'to_account' => $schema->string()->description('Transfers only: new account the money goes to'),
            'category' => $schema->string()->description('Income and expenses only: new category'),
            'contact' => $schema->string()->description('Loans and repayments only: new contact'),
            'note' => $schema->string()->description('New note; an empty text removes it'),
            'description' => $schema->string()->description('New longer details; an empty text removes them'),
            'reference' => $schema->string()->description('New reference; an empty text removes it'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this change'),
        ];
    }
}
