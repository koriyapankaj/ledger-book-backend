<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_entry')]
#[Description('Change one entry. Pass its id and only the fields to change. Without confirm it changes nothing and reads back the entry as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateEntry extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'amount' => ['nullable', ...$this->amountRules()],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'account' => ['nullable', 'string', 'max:255'],
            'to_account' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:200'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $entry = $this->entry($user, $data['id']);
        $this->ensureAccountsOpen($entry);

        $current = Present::entry($entry);
        [$changes, $after] = $this->changes($user, $entry->type, $data);
        $after = array_filter(
            [...$current, ...$after],
            fn (mixed $value, string $field): bool => $value !== null || $field === 'note',
            ARRAY_FILTER_USE_BOTH,
        );

        if (($after['note'] ?? null) === null) {
            unset($after['note']);
        }

        if ($after == $current) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the entry now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $saved = Present::entry($this->transactions->updateTransaction($entry, $changes, allowNegative: false));

        return $this->done("Entry {$entry->id} was changed.", ['entry' => $saved], $current, $saved);
    }

    /**
     * The new values, for saving and for showing.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function changes(User $user, string $type, array $data): array
    {
        $save = $show = [];

        if (isset($data['amount'])) {
            $save['amount'] = $data['amount'];
            $show['amount'] = (float) $data['amount'];
        }

        if (isset($data['date'])) {
            $save['transaction_date'] = $show['date'] = $data['date'];
        }

        if (array_key_exists('note', $data)) {
            $save['title'] = $show['note'] = $data['note'] === '' ? null : $data['note'];
        }

        if (isset($data['account'])) {
            $account = $this->accountByName($user, $data['account']);
            [$save['account_id'], $show['account']] = [$account->id, $account->name];
        }

        if (isset($data['to_account'])) {
            if ($type !== 'transfer') {
                throw new LedgerException('Only a transfer has a to_account.');
            }

            $account = $this->accountByName($user, $data['to_account']);
            [$save['to_account_id'], $show['to_account']] = [$account->id, $account->name];
        }

        if (isset($data['category'])) {
            if (! in_array($type, ['income', 'expense'], true)) {
                throw new LedgerException('Only income and expenses have a category.');
            }

            $category = $this->categoryByName($user, $data['category'], $type);
            [$save['category_id'], $show['category']] = [$category->id, $category->path()];
        }

        return [$save, $show];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Entry id from find_entries')->required(),
            'amount' => $schema->number()->min(0.01)->max(config('mcp.max_amount'))->description('New amount in rupees'),
            'date' => $schema->string()->description('New date, YYYY-MM-DD'),
            'account' => $schema->string()->description('New account (for a transfer: where the money leaves)'),
            'to_account' => $schema->string()->description('Transfers only: new account the money goes to'),
            'category' => $schema->string()->description('Income and expenses only: new category'),
            'note' => $schema->string()->description('New note; an empty text removes it'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this change'),
        ];
    }
}
