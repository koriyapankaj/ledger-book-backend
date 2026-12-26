<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Contact;
use App\Models\User;
use App\Services\ContactService;
use App\Services\TransactionService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('settle_contact')]
#[Description('Record that a contact paid the user back, or that the user paid a contact back, in full or in part. It works out the direction from who owes whom.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class SettleContact extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'contact' => ['required', 'string', 'max:255'],
            'account' => ['required', 'string', 'max:255'],
            'amount' => ['nullable', ...$this->amountRules()],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'note' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'request_id' => ['required', 'uuid'],
        ]);
        $contact = $this->contactByName($user, $data['contact']);
        $account = $this->accountByName($user, $data['account']);
        $entry = $this->transactions->findRequest($data['request_id']);

        if ($entry && ! ($entry->contact_id === $contact->id && in_array($entry->type, ['repayment_in', 'repayment_out'], true))) {
            throw new LedgerException('This request_id was already used for a different entry. Use a new one for a new entry.');
        }

        $entry ??= $this->transactions->createTransaction([
            'type' => (float) $contact->balance > 0 ? 'repayment_in' : 'repayment_out',
            'amount' => $this->amount($contact, $data['amount'] ?? null),
            'account_id' => $account->id,
            'contact_id' => $contact->id,
            'transaction_date' => $data['date'] ?? $this->today($user),
            'request_id' => $data['request_id'],
        ] + $this->texts($data, ['note' => 'title', 'description' => 'description', 'reference' => 'reference_number']), allowNegative: false);

        $account->refresh();
        $contact->refresh();
        $saved = Present::entry($entry);

        return $this->done(
            ($entry->wasRecentlyCreated ? 'Saved '.Money::format($entry->amount).'. Now ' : 'This was already saved, so nothing was added again. ')
                .ContactService::standing($contact).". {$account->name} now has ".Money::format($account->balance).'.',
            ['entry' => $saved, 'contact' => Present::contact($contact), 'account_balance' => (float) $account->balance],
            after: $saved,
        );
    }

    /**
     * Everything that is open unless a part was given, and never more than that.
     */
    private function amount(Contact $contact, string|float|int|null $amount): string
    {
        $open = abs(Money::toPaise($contact->balance));

        if ($open === 0) {
            throw new LedgerException("There is nothing to settle: you and {$contact->name} are even.");
        }

        if ($amount !== null && Money::toPaise($amount) > $open) {
            throw new LedgerException('That is too much: '.ContactService::standing($contact).', so only '.Money::format($open / 100).' can be settled. Record anything on top with lend_or_borrow.');
        }

        return $amount === null ? Money::fromPaise($open) : (string) $amount;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact' => $schema->string()->description('Exact contact name from list_contacts')->required(),
            'account' => $schema->string()->description('Exact account name the money came into or left')->required(),
            'amount' => $schema->number()->min(0.01)->description('Rupees; leave out to settle everything'),
            'date' => $schema->string()->description('YYYY-MM-DD, today if left out'),
            'note' => $schema->string()->description('Short note'),
            'description' => $schema->string()->description('Longer details, only if the user gives them'),
            'reference' => $schema->string()->description('Receipt or UPI reference, only if the user gives one'),
            'request_id' => $schema->string()->format('uuid')->description('A new UUID for every entry; repeat it only when retrying the same call')->required(),
        ];
    }
}
