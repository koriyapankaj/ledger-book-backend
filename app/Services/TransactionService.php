<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only place that adds, changes, deletes or restores transactions.
 * Used by the API and by the MCP tools, so balances always agree.
 */
class TransactionService
{
    private const RELATIONS = ['account', 'toAccount', 'category', 'contact'];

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
        $requestId = $data['request_id'] ?? null;

        if ($requestId !== null && ($existing = $this->findByRequestId($requestId, $data))) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($data, $allowNegative) {
                $transaction = new Transaction($data);
                $this->normalise($transaction);
                $transaction->save();

                $this->moveBalances($this->effects($transaction), $allowNegative);

                return $transaction->load(self::RELATIONS);
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same request arrived twice at the same moment.
            return ($requestId !== null ? $this->findByRequestId($requestId, $data, justSaved: true) : null) ?? throw $e;
        }
    }

    public function updateTransaction(Transaction $transaction, array $data, bool $allowNegative = true): Transaction
    {
        return DB::transaction(function () use ($transaction, $data, $allowNegative) {
            $current = Transaction::lockForUpdate()->findOrFail($transaction->id);
            $before = $this->effects($current);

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
        return DB::transaction(function () use ($transaction) {
            $current = Transaction::lockForUpdate()->findOrFail($transaction->id);

            $this->moveBalances($this->reverse($this->effects($current)));

            return (bool) $current->delete();
        });
    }

    public function restoreTransaction(Transaction $transaction): Transaction
    {
        return DB::transaction(function () use ($transaction) {
            $current = Transaction::onlyTrashed()->lockForUpdate()->findOrFail($transaction->id);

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
     * Get transaction statistics for a user
     */
    public function getStatistics(string $period = 'month'): array
    {
        $query = Transaction::query();

        // Apply date filter based on period
        switch ($period) {
            case 'today':
                $query->whereDate('transaction_date', today());
                break;
            case 'week':
                $query->whereBetween('transaction_date', [now()->startOfWeek(), now()->endOfWeek()]);
                break;
            case 'month':
                $query->thisMonth();
                break;
            case 'year':
                $query->thisYear();
                break;
        }

        $totalIncome = (clone $query)->where('type', 'income')->sum('amount');
        $totalExpense = (clone $query)->where('type', 'expense')->sum('amount');
        $totalTransfers = (clone $query)->where('type', 'transfer')->sum('amount');

        return [
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'net_savings' => $totalIncome - $totalExpense,
            'total_transfers' => $totalTransfers,
            'period' => $period,
        ];
    }

    /**
     * Get spending by category
     */
    public function getSpendingByCategory(string $period = 'month'): array
    {
        $query = Transaction::with('category')
            ->where('type', 'expense');

        // Apply date filter
        switch ($period) {
            case 'month':
                $query->thisMonth();
                break;
            case 'year':
                $query->thisYear();
                break;
        }

        return $query->get()
            ->groupBy('category_id')
            ->map(function ($transactions) {
                return [
                    'category' => $transactions->first()->category?->name ?? 'Uncategorized',
                    'total' => $transactions->sum('amount'),
                    'count' => $transactions->count(),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->toArray();
    }

    /**
     * Income, spending and transfers of one calendar month (YYYY-MM).
     */
    public function monthlySummary(string $month): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $entries = Transaction::with(['category' => fn ($query) => $query->withTrashed()->with('parent')])
            ->whereBetween('transaction_date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->whereIn('type', ['income', 'expense', 'transfer'])
            ->get();

        $total = fn (string $type): int => $entries->where('type', $type)->sum(fn (Transaction $entry) => Money::toPaise($entry->amount));
        $income = $total('income');
        $expense = $total('expense');

        return [
            'month' => $month,
            'income' => $income / 100.0,
            'expense' => $expense / 100.0,
            'net' => ($income - $expense) / 100.0,
            'transfers' => $total('transfer') / 100.0,
            'spending_by_category' => $entries->where('type', 'expense')
                ->groupBy('category_id')
                ->map(fn ($group) => [
                    'category' => $group->first()->category?->path() ?? 'Uncategorized',
                    'total' => $group->sum(fn (Transaction $entry) => Money::toPaise($entry->amount)) / 100.0,
                    'entries' => $group->count(),
                ])
                ->sortByDesc('total')
                ->values()
                ->all(),
        ];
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
     * Apply changes with the rows locked, always in the same order, so two
     * requests at once can neither lose an update nor block each other.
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

    private function findByRequestId(string $requestId, array $data, bool $justSaved = false): ?Transaction
    {
        // A locking read also sees a row that another request committed a moment ago.
        $existing = Transaction::withTrashed()->with(self::RELATIONS)
            ->when($justSaved, fn ($query) => $query->lockForUpdate())
            ->firstWhere('request_id', $requestId);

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
