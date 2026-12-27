<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\BillRate;
use App\Models\Transaction;
use App\Support\LedgerTransaction;
use App\Support\Money;
use App\Support\UserDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The only place that changes bill accounts, their rates and their days.
 * Used by the API and by the MCP tools.
 *
 * A day is only a record. Money moves when a bill is settled, and then
 * through TransactionService like every other expense.
 */
class BillService
{
    public function __construct(private readonly TransactionService $transactions) {}

    // --- Bill accounts

    public function create(array $data): BillAccount
    {
        return LedgerTransaction::run(function () use ($data) {
            $this->ensureFreeName($data['name']);

            $bill = BillAccount::create($data)->refresh();
            $bill->rates()->create(['rate' => $data['rate']]);

            return $bill;
        });
    }

    public function update(BillAccount $bill, array $data): BillAccount
    {
        return LedgerTransaction::run(function () use ($bill, $data) {
            $current = BillAccount::lockForUpdate()->findOrFail($bill->id);
            $current->fill($data);

            if ($current->isDirty('name')) {
                $this->ensureFreeName($current->name, $current->id);
            }

            if ($current->isDirty('is_active') && ! $current->is_active) {
                $this->ensureNothingDue($current);
            }

            $current->save();

            return $bill->refresh();
        });
    }

    /**
     * Archived bill accounts are hidden for new days but keep their history.
     */
    public function archive(BillAccount $bill): BillAccount
    {
        return $this->update($bill, ['is_active' => false]);
    }

    public function restore(BillAccount $bill): BillAccount
    {
        return $this->update($bill, ['is_active' => true]);
    }

    public function delete(BillAccount $bill): void
    {
        LedgerTransaction::run(function () use ($bill) {
            if ($bill->entries()->exists()) {
                throw new LedgerException("{$bill->name} has daily entries, so it cannot be deleted. Archive it instead.");
            }

            $bill->delete();
        });
    }

    public function ensureNothingDue(BillAccount $bill): void
    {
        $due = $this->total($bill->unpaidEntries()->get());

        if ($due['days'] > 0) {
            throw new LedgerException("{$bill->name} still has ".Money::format($due['amount']).' due. Settle it first, then archive it.');
        }
    }

    // --- What is due

    /**
     * The unpaid days, in all and for each month.
     *
     * @return array{due: float, due_days: int, due_months: array<int, array{month: string, days: int, quantity: float, amount: float}>}
     */
    public function due(BillAccount $bill): array
    {
        $unpaid = $bill->unpaidEntries;
        $total = $this->total($unpaid);

        return [
            'due' => $total['amount'],
            'due_days' => $total['days'],
            'due_months' => $unpaid
                ->groupBy(fn (BillEntry $entry) => $entry->entry_date->format('Y-m'))
                ->map(fn (Collection $entries, string $month) => ['month' => $month] + $this->total($entries))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, BillEntry>  $entries
     * @return array{days: int, quantity: float, amount: float}
     */
    public function total(Collection $entries): array
    {
        return [
            'days' => $entries->count(),
            'quantity' => $entries->sum(fn (BillEntry $entry) => $this->thousandths($entry->quantity)) / 1000.0,
            'amount' => $entries->sum(fn (BillEntry $entry) => Money::toPaise($entry->amount)) / 100.0,
        ];
    }

    // --- Rates

    /**
     * The rate that counts on a day, today if none is given.
     */
    public function rateOn(BillAccount $bill, ?string $date = null): string
    {
        return $this->pickRate($this->rates($bill), $date ?? UserDate::today()->toDateString());
    }

    /**
     * Unpaid days from this day on get the new rate, up to the day a later rate
     * begins. Older days and paid days stay as they are. Returns the number of
     * days that changed.
     */
    public function setRate(BillAccount $bill, string|float|int $rate, ?string $from): int
    {
        return LedgerTransaction::run(function () use ($bill, $rate, $from) {
            $changed = $this->daysThatChange($bill->unsetRelation('rates'), $rate, $from);

            $record = $bill->rates->first(fn (BillRate $record) => $this->startOf($record) === (string) $from)
                ?? $bill->rates()->make(['effective_from' => $from]);
            $record->fill(['rate' => $rate])->save();
            $bill->unsetRelation('rates')->unsetRelation('unpaidEntries');

            $changed->each->save();

            return $changed->count();
        });
    }

    /**
     * The unpaid days that this rate changes, with their new amounts, not saved yet.
     *
     * @return Collection<int, BillEntry>
     */
    private function daysThatChange(BillAccount $bill, string|float|int $rate, ?string $from): Collection
    {
        $rates = [(string) $from => Money::fromPaise(Money::toPaise($rate))] + $this->rates($bill);
        ksort($rates);

        return $bill->unpaidEntries()->get()
            ->each(fn (BillEntry $entry) => $this->price($entry, $rates))
            ->filter(fn (BillEntry $entry) => $entry->isDirty())
            ->values();
    }

    /**
     * Every rate by its first day; '' is the one from the start.
     *
     * @return array<string, string>
     */
    private function rates(BillAccount $bill): array
    {
        return $bill->rates
            ->mapWithKeys(fn (BillRate $record) => [$this->startOf($record) => $record->rate])
            ->sortKeys()
            ->all();
    }

    private function startOf(BillRate $record): string
    {
        return $record->effective_from?->toDateString() ?? '';
    }

    /**
     * @param  array<string, string>  $rates  in order of their first day
     */
    private function pickRate(array $rates, string $date): string
    {
        return collect($rates)->filter(fn (string $rate, string $from) => $from <= $date)->last();
    }

    /**
     * @param  array<string, string>  $rates
     */
    private function price(BillEntry $entry, array $rates): void
    {
        $entry->rate = $this->pickRate($rates, $entry->entry_date->toDateString());
        $entry->amount = Money::fromPaise((int) round($this->thousandths($entry->quantity) * Money::toPaise($entry->rate) / 1000));
    }

    /** Quantities have three decimals; counted in whole thousandths nothing is lost. */
    private function thousandths(string|float|int $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }

    // --- Days

    /**
     * What was taken on one day, also a day in the past that was forgotten.
     */
    public function addEntry(BillAccount $bill, array $data): BillEntry
    {
        return LedgerTransaction::run(function () use ($bill, $data) {
            $current = BillAccount::lockForUpdate()->findOrFail($bill->id);

            if (! $current->is_active) {
                throw new LedgerException("{$current->name} is archived. Restore it first.");
            }

            return $this->saveEntry($current, $current->entries()->make($data));
        });
    }

    public function updateEntry(BillEntry $entry, array $data): BillEntry
    {
        return LedgerTransaction::run(function () use ($entry, $data) {
            $current = BillEntry::lockForUpdate()->findOrFail($entry->id);
            $this->ensureUnpaid($current);

            return $this->saveEntry($current->billAccount, $current->fill($data));
        });
    }

    public function deleteEntry(BillEntry $entry): void
    {
        LedgerTransaction::run(function () use ($entry) {
            $current = BillEntry::lockForUpdate()->findOrFail($entry->id);
            $this->ensureUnpaid($current);
            $current->delete();
        });
    }

    /**
     * Paid days are part of a payment, so they stay as they are.
     */
    public function ensureUnpaid(BillEntry $entry): void
    {
        if ($entry->isPaid()) {
            throw new LedgerException("{$this->day($entry->entry_date)} is already settled, so it cannot change. To correct it, delete the payment in Transactions, correct the day and settle again.");
        }
    }

    /**
     * The entry of one day, if there is one.
     */
    public function entryOn(BillAccount $bill, string $date): ?BillEntry
    {
        return $bill->entries()->whereDate('entry_date', $date)->first();
    }

    /**
     * The days of one month (YYYY-MM), newest first.
     *
     * @return Collection<int, BillEntry>
     */
    public function entriesOf(BillAccount $bill, string $month): Collection
    {
        $first = CarbonImmutable::parse("{$month}-01");

        return $bill->entries()
            ->with('transaction')
            ->whereDate('entry_date', '>=', $first->toDateString())
            ->whereDate('entry_date', '<=', $first->endOfMonth()->toDateString())
            ->orderByDesc('entry_date')
            ->get();
    }

    private function saveEntry(BillAccount $bill, BillEntry $entry): BillEntry
    {
        $same = $this->entryOn($bill, $entry->entry_date->toDateString());

        if ($same && ! $same->is($entry)) {
            throw new LedgerException("{$bill->name} already has {$this->quantity($same->quantity, $bill)} on {$this->day($same->entry_date)}. ".($same->isPaid()
                ? 'That day is already settled.'
                : 'There is one entry for each day, so change that one to the total of the day.'));
        }

        $this->price($entry, $this->rates($bill));
        $entry->save();

        return $entry->refresh();
    }

    private function ensureFreeName(string $name, ?int $exceptId = null): void
    {
        $plain = fn (string $text): string => Str::lower(Str::squish($text));
        $same = BillAccount::whereKeyNot($exceptId)->get()->first(fn (BillAccount $bill) => $plain($bill->name) === $plain($name));

        if ($same) {
            throw new LedgerException("There is already a bill account named {$same->name}".($same->is_active ? '.' : ', but it is archived. Restore that one or choose another name.'));
        }
    }

    // --- Settling

    /**
     * What would be paid: every unpaid day until this one. Without a day the
     * bill runs until the end of last month, because a month is normally paid
     * after it ends; if nothing is open there, until today.
     *
     * @return array{up_to: string, from: ?string, to: ?string, days: int, quantity: float, amount: float, rates: array<int, array{rate: float, days: int, quantity: float, amount: float}>}
     */
    public function settlement(BillAccount $bill, ?string $upTo = null): array
    {
        $unpaid = $bill->unpaidEntries()->get();
        $until = fn (string $day): Collection => $unpaid->filter(fn (BillEntry $entry) => $entry->entry_date->toDateString() <= $day)->values();
        $upTo ??= $until($lastMonth = UserDate::today()->startOfMonth()->subDay()->toDateString())->isNotEmpty()
            ? $lastMonth
            : UserDate::today()->toDateString();
        $entries = $until($upTo);

        return [
            'up_to' => $upTo,
            'from' => $entries->first()?->entry_date->toDateString(),
            'to' => $entries->last()?->entry_date->toDateString(),
            ...$this->total($entries),
            'rates' => $entries
                ->groupBy(fn (BillEntry $entry) => $entry->rate)
                ->map(fn (Collection $days, string $rate) => ['rate' => (float) $rate] + $this->total($days))
                ->values()
                ->all(),
        ];
    }

    /**
     * Pay every unpaid day until up_to with one expense, and lock those days.
     * The expected amount is the total the user agreed to.
     *
     * @param  array{account_id: int, up_to: string, payment_date: string, expected_amount: string|float|int, request_id?: string}  $data
     */
    public function settle(BillAccount $bill, array $data): Transaction
    {
        return LedgerTransaction::run(function () use ($bill, $data) {
            $current = BillAccount::lockForUpdate()->findOrFail($bill->id);
            $settlement = $this->settlement($current, $data['up_to']);

            if ($settlement['days'] === 0) {
                throw new LedgerException("Nothing is due for {$current->name} until {$this->day($data['up_to'])}.");
            }

            if (Money::toPaise($settlement['amount']) !== Money::toPaise($data['expected_amount'])) {
                throw new LedgerException('The total is now '.Money::format($settlement['amount']).', not '.Money::format($data['expected_amount']).'. Check the days and settle again.');
            }

            $this->ensureUsableCategory($current);

            $payment = $this->transactions->createTransaction([
                'type' => 'expense',
                'amount' => Money::fromPaise(Money::toPaise($settlement['amount'])),
                'account_id' => $data['account_id'],
                'category_id' => $current->category_id,
                'bill_account_id' => $current->id,
                'transaction_date' => $data['payment_date'],
                'title' => $this->title($current, $settlement),
                'description' => $this->breakdown($current, $settlement),
                'request_id' => $data['request_id'] ?? null,
            ], allowNegative: false);

            $current->unpaidEntries()->whereDate('entry_date', '<=', $data['up_to'])->update(['transaction_id' => $payment->id]);

            return $payment;
        });
    }

    public function ensureUsableCategory(BillAccount $bill): void
    {
        $category = $bill->category()->first();

        if (! $category?->is_active || $category->type !== 'expense') {
            throw new LedgerException("The category of {$bill->name} is ".($category?->is_active ? 'not for expenses' : 'archived').'. Choose another one for this bill account first.');
        }
    }

    // --- Words

    /** "Ramesh Milk: 1 Dec 2026 to 31 Dec 2026" */
    private function title(BillAccount $bill, array $settlement): string
    {
        $days = array_unique([$this->day($settlement['from']), $this->day($settlement['to'])]);

        return "{$bill->name}: ".implode(' to ', $days);
    }

    /** "22 days, 15.5 litre at ₹70.00", or each rate if there were several. */
    public function breakdown(BillAccount $bill, array $settlement): string
    {
        $rates = array_map(fn (array $part): string => $this->quantity($part['quantity'], $bill).' at '.Money::format($part['rate']), $settlement['rates']);
        $days = $settlement['days'].($settlement['days'] === 1 ? ' day, ' : ' days, ');

        return $days.(count($rates) > 1 ? $this->quantity($settlement['quantity'], $bill).': ' : '').implode(', ', $rates);
    }

    /** "1.5 litre" */
    public function quantity(string|float|int $quantity, BillAccount $bill): string
    {
        return ((float) $quantity).' '.$bill->unit;
    }

    /** "2 Jan 2027" */
    public function day(\DateTimeInterface|string $date): string
    {
        return CarbonImmutable::parse($date)->format('j M Y');
    }
}
