<?php

namespace App\Mcp\Reports;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillService;
use App\Services\BudgetService;
use App\Support\UserDate;
use SQLite3;
use SQLite3Exception;

/**
 * A copy of one user's ledger in memory that any SQL question can be asked of.
 *
 * The questions never touch the real database. The copy holds only this
 * user's own records, can only be read, and is gone after the answer. So a
 * wrong or hostile query can neither see other users nor change anything.
 */
class LedgerCopy
{
    public const MAX_ROWS = 200;

    /** What the AI app is told about the tables. */
    public const TABLES = [
        'entries' => 'id INTEGER, type TEXT, amount REAL, date TEXT, account TEXT, to_account TEXT, category TEXT, main_category TEXT, contact TEXT, note TEXT, description TEXT, reference TEXT',
        'accounts' => 'id INTEGER, name TEXT, type TEXT, balance REAL, opening_balance REAL, opening_date TEXT, bank_name TEXT, notes TEXT, include_in_total INTEGER, archived INTEGER',
        'categories' => 'id INTEGER, name TEXT, main_category TEXT, type TEXT, description TEXT, archived INTEGER',
        'contacts' => 'id INTEGER, name TEXT, balance REAL, phone TEXT, email TEXT, notes TEXT, archived INTEGER',
        'budgets' => 'id INTEGER, category TEXT, amount REAL, period TEXT, recurring INTEGER, spent REAL, remaining REAL, period_start TEXT, period_end TEXT, resets_on TEXT, status TEXT, active INTEGER',
        'bills' => 'id INTEGER, name TEXT, category TEXT, unit TEXT, rate REAL, due REAL, notes TEXT, archived INTEGER',
        'bill_entries' => 'bill TEXT, date TEXT, quantity REAL, unit TEXT, rate REAL, amount REAL, note TEXT, paid_on TEXT',
        'info' => 'today TEXT, timezone TEXT',
    ];

    /** Everything else is refused: some functions can read files or use up all memory. */
    private const FUNCTIONS = [
        'abs', 'avg', 'ceil', 'ceiling', 'coalesce', 'count', 'cume_dist', 'date', 'datetime', 'dense_rank', 'first_value', 'floor',
        'group_concat', 'ifnull', 'iif', 'instr', 'julianday', 'lag', 'last_value', 'lead', 'length', 'like', 'lower', 'ltrim', 'max',
        'min', 'nth_value', 'ntile', 'nullif', 'percent_rank', 'rank', 'round', 'row_number', 'rtrim', 'sign', 'sqrt', 'strftime',
        'substr', 'substring', 'sum', 'time', 'total', 'trim', 'upper',
    ];

    private SQLite3 $copy;

    public function __construct(User $user)
    {
        $this->copy = new SQLite3(':memory:');
        $this->copy->enableExceptions(true);
        $this->fill($user);
        $this->copy->setAuthorizer($this->mayDo(...));
    }

    public static function isAvailable(): bool
    {
        return class_exists(SQLite3::class);
    }

    /**
     * @return array{columns: array<int, string>, rows: array<int, array<int, mixed>>, more: bool}
     */
    public function ask(string $sql): array
    {
        try {
            $result = $this->copy->prepare($sql)->execute();
            $columns = array_map($result->columnName(...), range(0, max($result->numColumns(), 1) - 1));
            $rows = [];

            while (count($rows) <= self::MAX_ROWS && ($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                // Adding up decimals leaves crumbs such as 150.29999999999998.
                $rows[] = array_map(fn (mixed $value) => is_float($value) ? round($value, 4) : $value, $row);
            }
        } catch (SQLite3Exception $e) {
            throw new LedgerException('This query does not work: '.$e->getMessage().'. Only one SELECT on the documented tables is possible.');
        }

        return ['columns' => $columns, 'rows' => array_slice($rows, 0, self::MAX_ROWS), 'more' => count($rows) > self::MAX_ROWS];
    }

    private function mayDo(int $action, ?string $first = null, ?string $second = null): int
    {
        $allowed = match ($action) {
            SQLite3::SELECT, SQLite3::READ => true,
            SQLite3::FUNCTION => in_array(strtolower((string) $second), self::FUNCTIONS, true),
            default => false,
        };

        return $allowed ? SQLite3::OK : SQLite3::DENY;
    }

    private function fill(User $user): void
    {
        foreach (self::TABLES as $table => $columns) {
            $this->copy->exec("CREATE TABLE {$table} ({$columns})");
        }

        $budgets = app(BudgetService::class);
        $main = fn (?Category $category): ?string => $category?->parent->name ?? $category?->name;
        $withDeleted = fn ($query) => $query->withTrashed();

        $this->insert('info', [[UserDate::today()->toDateString(), $user->timezone]]);

        $this->insert('accounts', $user->accounts()->get()->map(fn (Account $account) => [
            $account->id, $account->name, $account->subtype, (float) $account->balance, (float) $account->opening_balance,
            $account->opening_date?->toDateString(), $account->bank_name, $account->notes, $account->include_in_total, ! $account->is_active,
        ]));

        $this->insert('categories', $user->categories()->with('parent')->get()->map(fn (Category $category) => [
            $category->id, $category->path(), $main($category), $category->type, $category->description, ! $category->is_active,
        ]));

        $this->insert('contacts', $user->contacts()->get()->map(fn (Contact $contact) => [
            $contact->id, $contact->name, (float) $contact->balance, $contact->phone, $contact->email, $contact->notes, ! $contact->is_active,
        ]));

        $this->insert('entries', $user->transactions()
            ->with(['account' => $withDeleted, 'toAccount' => $withDeleted, 'contact' => $withDeleted, 'category' => fn ($query) => $query->withTrashed()->with('parent')])
            ->lazy()
            ->map(fn (Transaction $entry) => [
                $entry->id, $entry->type, (float) $entry->amount, $entry->transaction_date->toDateString(), $entry->account?->name,
                $entry->toAccount?->name, $entry->category?->path(), $main($entry->category), $entry->contact?->name,
                $entry->title, $entry->description, $entry->reference_number,
            ]));

        $this->insert('budgets', $user->budgets()->get()->map(function ($budget) use ($budgets) {
            $progress = $budgets->progress($budget);

            return [
                $budget->id, $budget->category()->withTrashed()->first()?->path(), (float) $budget->amount, $budget->period, $progress['is_recurring'],
                $progress['spent_amount'], $progress['remaining_amount'], $progress['current_period_start'], $progress['current_period_end'],
                $progress['resets_on'], $progress['status'], $budget->is_active,
            ];
        }));

        $bills = app(BillService::class);

        $this->insert('bills', $user->billAccounts()->with(['rates', 'unpaidEntries'])->get()->map(fn (BillAccount $bill) => [
            $bill->id, $bill->name, $bill->category()->withTrashed()->with('parent')->first()?->path(), $bill->unit,
            (float) $bills->rateOn($bill), $bills->due($bill)['due'], $bill->notes, ! $bill->is_active,
        ]));

        $this->insert('bill_entries', $user->billEntries()->with(['billAccount', 'transaction'])->lazy()->map(fn (BillEntry $entry) => [
            $entry->billAccount?->name, $entry->entry_date->toDateString(), (float) $entry->quantity, $entry->billAccount?->unit,
            (float) $entry->rate, (float) $entry->amount, $entry->note, $entry->transaction?->transaction_date->toDateString(),
        ]));
    }

    private function insert(string $table, iterable $rows): void
    {
        $places = implode(', ', array_fill(0, substr_count(self::TABLES[$table], ',') + 1, '?'));
        $insert = $this->copy->prepare("INSERT INTO {$table} VALUES ({$places})");
        $this->copy->exec('BEGIN');

        foreach ($rows as $row) {
            foreach ($row as $index => $value) {
                $insert->bindValue($index + 1, is_bool($value) ? (int) $value : $value);
            }

            $insert->execute();
            $insert->reset();
        }

        $this->copy->exec('COMMIT');
    }
}
