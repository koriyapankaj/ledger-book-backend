<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Transaction;
use App\Support\DateRange;
use App\Support\LedgerTransaction;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The only place that adds, changes, deletes or restores transactions.
 * Used by the API and by the MCP tools, so balances always agree.
 */
class TransactionService
{
    private const RELATIONS = ['account', 'toAccount', 'category', 'contact', 'billAccount'];

    /** How each type moves the balances: +1 adds the amount, -1 takes it away. */
    private const EFFECTS = [
        'income' => ['account_id' => 1],
        'expense' => ['account_id' => -1],
        'transfer' => ['account_id' => -1, 'to_account_id' => 1],
        'lent' => ['account_id' => -1, 'contact_id' => 1],          // They owe you
        'borrowed' => ['account_id' => 1, 'contact_id' => -1],      // You owe them
        'repayment_in' => ['account_id' => 1, 'contact_id' => -1],  // They owe you less
        'repayment_out' => ['account_id' => -1, 'contact_id' => 1], // You owe them less
    ];

    /** The one extra field each type needs. The others are cleared. */
    private const NEEDS = [
        'income' => 'category_id',
        'expense' => 'category_id',
        'transfer' => 'to_account_id',
        'lent' => 'contact_id',
        'borrowed' => 'contact_id',
        'repayment_in' => 'contact_id',
        'repayment_out' => 'contact_id',
    ];

    /**
     * With a request_id, repeating the call returns the first entry
     * (wasRecentlyCreated is then false) instead of saving it again.
     */
    public function createTransaction(array $data, bool $allowNegative = true): Transaction
    {
        return LedgerTransaction::run(function () use ($data, $allowNegative) {
            if (isset($data['request_id']) && ($existing = $this->findByRequestId($data['request_id'], $data))) {
                return $existing;
            }

            $transaction = new Transaction($data);
            $this->normalise($transaction);
            $transaction->save();

            $this->moveBalances($this->effects($transaction), $allowNegative);

            return $transaction->load(self::RELATIONS);
        });
    }

    public function updateTransaction(Transaction $transaction, array $data, bool $allowNegative = true): Transaction
    {
        return LedgerTransaction::run(function () use ($transaction, $data, $allowNegative) {
            $current = Transaction::lockForUpdate()->findOrFail($transaction->id);
            $before = $this->effects($current);

            $this->ensureBillStillFits($current, $data);
            $current->fill($data);
            $this->normalise($current);
            $current->save();

            $this->moveBalances($this->combine($this->reverse($before), $this->effects($current)), $allowNegative);

            return $current->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * Soft delete: the entry goes to the trash and its effect is undone.
     */
    public function deleteTransaction(Transaction $transaction): bool
    {
        return LedgerTransaction::run(function () use ($transaction) {
            $current = Transaction::lockForUpdate()->findOrFail($transaction->id);

            if ($current->paysBill()) {
                $this->reopenBill($current);
            }

            $this->moveBalances($this->reverse($this->effects($current)));

            return (bool) $current->delete();
        });
    }

    public function restoreTransaction(Transaction $transaction): Transaction
    {
        return LedgerTransaction::run(function () use ($transaction) {
            $current = Transaction::onlyTrashed()->lockForUpdate()->findOrFail($transaction->id);

            if ($current->paysBill()) {
                throw new LedgerException("This paid {$current->billAccount?->name}, and its days are due again. Settle the bill again instead of restoring this.");
            }

            foreach (array_keys(self::EFFECTS[$current->type]) as $field) {
                $model = $field === 'contact_id' ? Contact::class : Account::class;

                if (! $model::whereKey($current->{$field})->exists()) {
                    throw new LedgerException('This entry cannot be restored because its account or contact no longer exists.');
                }
            }

            $current->restore();
            $this->moveBalances($this->effects($current));

            return $current->load(self::RELATIONS);
        });
    }

    /**
     * The payment of a bill is the total of its days, so its amount and type stay.
     */
    public function ensureBillStillFits(Transaction $transaction, array $data): void
    {
        if (! $transaction->paysBill()) {
            return;
        }

        $same = ($data['type'] ?? $transaction->type) === $transaction->type
            && Money::toPaise($data['amount'] ?? $transaction->amount) === Money::toPaise($transaction->amount);

        if (! $same) {
            throw new LedgerException("This pays {$transaction->billAccount?->name}, and its amount is the total of the days. To change it, delete this payment, correct the days and settle again.");
        }
    }

    /**
     * Without its payment the days of a bill are due again.
     */
    private function reopenBill(Transaction $payment): void
    {
        if ($payment->billAccount && ! $payment->billAccount->is_active) {
            throw new LedgerException("This paid {$payment->billAccount->name}, which is archived. Restore that bill account first.");
        }

        $payment->billEntries()->update(['transaction_id' => null]);
    }

    /**
     * Totals for the app's transactions page.
     */
    public function getStatistics(DateRange $range, string $period): array
    {
        $totals = Transaction::within($range)->toBase()
            ->selectRaw('type, sum(amount) as total')->groupBy('type')->pluck('total', 'type')
            ->map(Money::toPaise(...));

        return [
            'total_income' => $totals->get('income', 0) / 100.0,
            'total_expense' => $totals->get('expense', 0) / 100.0,
            'net_savings' => ($totals->get('income', 0) - $totals->get('expense', 0)) / 100.0,
            'total_transfers' => $totals->get('transfer', 0) / 100.0,
            'period' => $period,
        ];
    }

    public function getSpendingByCategory(DateRange $range): array
    {
        return Transaction::with('category')->expense()->within($range)->get()
            ->groupBy('category_id')
            ->map(fn ($entries) => [
                'category' => $entries->first()->category?->name ?? 'Uncategorized',
                'total' => $this->total($entries),
                'count' => $entries->count(),
            ])
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    /**
     * Income, spending and transfers between two dates.
     */
    public function summary(DateRange $range): array
    {
        $entries = Transaction::with(['category' => fn ($query) => $query->withTrashed()->with('parent')])
            ->within($range)
            ->whereIn('type', ['income', 'expense', 'transfer'])
            ->get()
            ->groupBy('type');
        $of = fn (string $type): Collection => $entries->get($type, collect());
        $income = $this->total($of('income'));
        $expense = $this->total($of('expense'));

        return [
            'income' => $income,
            'expense' => $expense,
            'net' => round($income - $expense, 2),
            'transfers' => $this->total($of('transfer')),
            'spending_by_category' => $of('expense')
                ->groupBy('category_id')
                ->map(fn (Collection $group) => [
                    'category' => $group->first()->category?->path() ?? 'Uncategorized',
                    'total' => $this->total($group),
                    'entries' => $group->count(),
                ])
                ->sortByDesc('total')
                ->values()
                ->all(),
        ];
    }

    private function total(Collection $entries): float
    {
        return $entries->sum(fn (Transaction $entry) => Money::toPaise($entry->amount)) / 100.0;
    }

    /**
     * Refuse incomplete entries and drop the fields this type does not use.
     */
    private function normalise(Transaction $transaction): void
    {
        $needed = self::NEEDS[$transaction->type];

        if (! $transaction->{$needed}) {
            throw ValidationException::withMessages([$needed => match ($needed) {
                'to_account_id' => 'Destination account is required for transfers',
                'contact_id' => 'Contact is required for debt transactions',
                default => 'Category is required for income and expense transactions',
            }]);
        }

        if ($needed === 'to_account_id' && (int) $transaction->to_account_id === (int) $transaction->account_id) {
            throw ValidationException::withMessages(['to_account_id' => 'Source and destination accounts must be different']);
        }

        foreach (array_diff(['category_id', 'to_account_id', 'contact_id'], [$needed]) as $unused) {
            $transaction->{$unused} = null;
        }
    }

    /**
     * What an entry does to each balance, in paise: "account:5" => -10000.
     *
     * @return array<string, int>
     */
    private function effects(Transaction $transaction): array
    {
        $effects = [];

        foreach (self::EFFECTS[$transaction->type] as $field => $sign) {
            if ($transaction->{$field}) {
                $key = ($field === 'contact_id' ? 'contact:' : 'account:').$transaction->{$field};
                $effects[$key] = $sign * Money::toPaise($transaction->amount);
            }
        }

        return $effects;
    }

    private function reverse(array $effects): array
    {
        return array_map(fn (int $paise): int => -$paise, $effects);
    }

    private function combine(array $first, array $second): array
    {
        foreach ($second as $key => $paise) {
            $first[$key] = ($first[$key] ?? 0) + $paise;
        }

        return $first;
    }

    /**
     * Apply the changes, always in the same order and with the rows locked.
     */
    private function moveBalances(array $changes, bool $allowNegative = true): void
    {
        ksort($changes);

        foreach (array_filter($changes) as $key => $paise) {
            [$kind, $id] = explode(':', $key);
            $holder = ($kind === 'contact' ? Contact::query() : Account::query())
                ->withTrashed()
                ->lockForUpdate()
                ->findOrFail($id);

            $balance = Money::toPaise($holder->balance);

            if (! $allowNegative && $kind === 'account' && $paise < 0 && $balance + $paise < 0) {
                throw new LedgerException("{$holder->name} has only ".Money::format($holder->balance).', which is not enough for this.');
            }

            $holder->balance = Money::fromPaise($balance + $paise);
            $holder->save();
        }
    }

    /**
     * An entry saved earlier with this request_id, also when it is in the trash.
     */
    public function findRequest(string $requestId): ?Transaction
    {
        return Transaction::withTrashed()->with(self::RELATIONS)->firstWhere('request_id', $requestId);
    }

    private function findByRequestId(string $requestId, array $data): ?Transaction
    {
        $existing = $this->findRequest($requestId);

        if ($existing === null) {
            return null;
        }

        $same = $existing->type === $data['type']
            && Money::toPaise($existing->amount) === Money::toPaise($data['amount'])
            && (int) $existing->account_id === (int) $data['account_id'];

        if (! $same) {
            throw new LedgerException('This request_id was already used for a different entry. Use a new one for a new entry.');
        }

        return $existing;
    }
}
