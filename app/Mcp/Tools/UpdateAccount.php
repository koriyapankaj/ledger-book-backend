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

#[Name('update_account')]
#[Description('Change the details of one account. A new opening balance moves the current balance by the same amount; to correct what is in the account today use set_account_balance. Without confirm it changes nothing and reads back the account as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateAccount extends LedgerTool
{
    public function __construct(private readonly AccountService $accounts) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'min:2', 'max:60'],
            'type' => ['nullable', Rule::in(array_keys(AddAccount::TYPES))],
            'opening_balance' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'opening_date' => ['nullable', ...$this->pastDateRules($user)],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'include_in_total' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $account = $this->accountById($user, $data['id']);
        $current = Present::account($account);

        if (isset($data['type']) && $account->type === 'liability') {
            throw new LedgerException("{$account->name} is a credit card or loan; its type can only be changed in the app.");
        }

        if (isset($data['name']) && $this->nameIsTaken($user, $account, $data['name'])) {
            throw new LedgerException("There is already another account named {$data['name']}.");
        }

        if (isset($data['opening_balance']) && ! $account->is_active) {
            throw new LedgerException("{$account->name} is archived. Restore it before changing its balance.");
        }

        $changes = array_filter([
            'name' => $data['name'] ?? null,
            'subtype' => $data['type'] ?? null,
            'icon' => isset($data['type']) ? AddAccount::TYPES[$data['type']] : null,
            'opening_balance' => $data['opening_balance'] ?? null,
            'opening_date' => $data['opening_date'] ?? null,
            'color' => $data['color'] ?? null,
            'include_in_total' => $data['include_in_total'] ?? null,
        ], fn (mixed $value): bool => $value !== null) + $this->texts($data, ['bank_name' => 'bank_name', 'account_number' => 'account_number', 'notes' => 'notes']);
        $after = $this->after($account, $changes);

        if ($after == $current) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the account now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $saved = Present::account($this->accounts->update($account, $changes));

        return $this->done("{$saved['name']} was changed. It now has ".Money::format($saved['balance']).'.', ['account' => $saved], $current, $saved);
    }

    /**
     * How the account would look, without saving it.
     */
    private function after(Account $account, array $changes): array
    {
        $preview = $account->replicate()->fill($changes);
        $preview->id = $account->id;

        if (isset($changes['opening_balance'])) {
            $moved = Money::toPaise($changes['opening_balance']) - Money::toPaise($account->opening_balance);
            $preview->balance = Money::fromPaise(Money::toPaise($account->balance) + $moved);
        }

        return Present::account($preview);
    }

    private function nameIsTaken(User $user, Account $account, string $name): bool
    {
        return $user->accounts()->whereKeyNot($account->id)->get()
            ->contains(fn (Account $other) => $this->sameName($other->name, $name));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Account id from list_accounts')->required(),
            'name' => $schema->string()->min(2)->max(60)->description('New name'),
            'type' => $schema->string()->enum(array_keys(AddAccount::TYPES))->description('New type'),
            'opening_balance' => $schema->number()->min(0)->description('Corrected opening balance in rupees'),
            'opening_date' => $schema->string()->description('Corrected opening date, YYYY-MM-DD'),
            'bank_name' => $schema->string()->description('Bank or company; an empty text removes it'),
            'account_number' => $schema->string()->description('The last digits are enough; an empty text removes it'),
            'color' => $schema->string()->description('Hex color in the app, e.g. #3B82F6'),
            'notes' => $schema->string()->description('Anything to remember about it; an empty text removes them'),
            'include_in_total' => $schema->boolean()->description('Count it in the total worth'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this change'),
        ];
    }
}
