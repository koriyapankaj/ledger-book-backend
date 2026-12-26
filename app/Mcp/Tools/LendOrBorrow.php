<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\ContactService;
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

#[Name('lend_or_borrow')]
#[Description('Record money the user lent to a contact, or borrowed from one. When it is paid back, use settle_contact.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class LendOrBorrow extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['lent', 'borrowed'])],
            'contact' => ['required', 'string', 'max:255'],
            'account' => ['required', 'string', 'max:255'],
            'amount' => ['required', ...$this->amountRules()],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'note' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'request_id' => ['required', 'uuid'],
        ]);
        $contact = $this->contactByName($user, $data['contact']);
        $account = $this->accountByName($user, $data['account']);

        $entry = $this->transactions->createTransaction([
            'type' => $data['type'],
            'amount' => $data['amount'],
            'account_id' => $account->id,
            'contact_id' => $contact->id,
            'transaction_date' => $data['date'] ?? $this->today($user),
            'request_id' => $data['request_id'],
        ] + $this->texts($data, ['note' => 'title', 'description' => 'description', 'reference' => 'reference_number']), allowNegative: false);

        $account->refresh();
        $contact->refresh();
        $saved = Present::entry($entry);

        return $this->done(
            ($entry->wasRecentlyCreated ? 'Saved. ' : 'This was already saved, so nothing was added again. ')
                .ucfirst(ContactService::standing($contact)).". {$account->name} now has ".Money::format($account->balance).'.',
            ['entry' => $saved, 'contact' => Present::contact($contact), 'account_balance' => (float) $account->balance],
            after: $saved,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(['lent', 'borrowed'])->description('lent: the user gave money. borrowed: the user received money')->required(),
            'contact' => $schema->string()->description('Exact contact name from list_contacts; add_contact first for a new person')->required(),
            'account' => $schema->string()->description('Exact account name the money left or came into')->required(),
            'amount' => $schema->number()->min(0.01)->max(config('mcp.max_amount'))->description('Rupees')->required(),
            'date' => $schema->string()->description('YYYY-MM-DD, today if left out'),
            'note' => $schema->string()->description('Short note, e.g. dinner money'),
            'description' => $schema->string()->description('Longer details, only if the user gives them'),
            'reference' => $schema->string()->description('Receipt or UPI reference, only if the user gives one'),
            'request_id' => $schema->string()->format('uuid')->description('A new UUID for every entry; repeat it only when retrying the same call')->required(),
        ];
    }
}
