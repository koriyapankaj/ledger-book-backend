<?php

namespace App\Mcp;

use App\Models\Account;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\BillRate;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Transaction;
use App\Services\BillService;
use App\Services\BudgetService;

/**
 * How records look to an AI app. Empty fields are left out.
 */
final class Present
{
    public static function entry(Transaction $entry): array
    {
        $withDeleted = fn ($query) => $query->withTrashed();
        $entry->load([
            'account' => $withDeleted,
            'toAccount' => $withDeleted,
            'category' => fn ($query) => $query->withTrashed()->with('parent'),
            'contact' => $withDeleted,
            'billAccount',
        ]);

        return self::filled([
            'id' => $entry->id,
            'type' => $entry->type,
            'amount' => (float) $entry->amount,
            'date' => $entry->transaction_date->toDateString(),
            'account' => $entry->account?->name,
            'to_account' => $entry->toAccount?->name,
            'category' => $entry->category?->path(),
            'contact' => $entry->contact?->name,
            'note' => $entry->title,
            'description' => $entry->description,
            'reference' => $entry->reference_number,
            'pays_bill' => $entry->billAccount?->name,
            'in_trash' => $entry->trashed(),
        ]);
    }

    public static function account(Account $account): array
    {
        return self::filled([
            'id' => $account->id,
            'name' => $account->name,
            'type' => $account->subtype,
            'balance' => (float) $account->balance,
            'opening_balance' => (float) $account->opening_balance,
            'opening_date' => $account->opening_date?->toDateString(),
            'bank_name' => $account->bank_name,
            'account_number' => $account->account_number,
            'color' => $account->color,
            'notes' => $account->notes,
            'include_in_total' => $account->include_in_total,
            'archived' => ! $account->is_active,
        ]);
    }

    public static function category(Category $category): array
    {
        return self::filled([
            'id' => $category->id,
            'name' => $category->path(),
            'type' => $category->type,
            'icon' => $category->icon,
            'color' => $category->color,
            'order' => $category->order,
            'description' => $category->description,
            'archived' => ! $category->is_active,
        ]);
    }

    public static function contact(Contact $contact): array
    {
        return self::filled([
            'id' => $contact->id,
            'name' => $contact->name,
            'balance' => (float) $contact->balance,
            'status' => ['owes_you' => 'owes you', 'you_owe' => 'you owe', 'settled' => 'settled'][$contact->getBalanceStatus()],
            'phone' => $contact->phone,
            'email' => $contact->email,
            'notes' => $contact->notes,
            'archived' => ! $contact->is_active,
        ]);
    }

    public static function budget(Budget $budget): array
    {
        $progress = app(BudgetService::class)->progress($budget);

        return self::filled([
            'id' => $budget->id,
            'category' => $budget->category()->withTrashed()->with('parent')->first()?->path(),
            'amount' => (float) $budget->amount,
            'repeats' => $progress['is_recurring'] ? $budget->period : 'no, runs once',
            'spent' => $progress['spent_amount'],
            'left' => $progress['remaining_amount'],
            'percent_used' => $progress['percentage_used'],
            'over_budget' => $progress['is_over_budget'],
            'from' => $progress['current_period_start'],
            'to' => $progress['current_period_end'],
            'resets_on' => $progress['resets_on'],
            'status' => $progress['status'],
            'includes_subcategories' => $budget->include_subcategories,
            'active' => $budget->is_active,
        ]);
    }

    public static function bill(BillAccount $bill): array
    {
        $bills = app(BillService::class);
        $rates = $bill->rates->sortBy('effective_from')->values();

        return self::filled([
            'id' => $bill->id,
            'name' => $bill->name,
            'category' => $bill->category()->withTrashed()->with('parent')->first()?->path(),
            'unit' => $bill->unit,
            'rate' => (float) $bills->rateOn($bill),
            'rates' => $rates->count() > 1 ? $rates->map(fn (BillRate $rate) => [
                'rate' => (float) $rate->rate,
                'from' => $rate->effective_from?->toDateString() ?? 'start',
            ])->all() : null,
            ...$bills->due($bill),
            'notes' => $bill->notes,
            'archived' => ! $bill->is_active,
        ]);
    }

    public static function billEntry(BillEntry $entry): array
    {
        return self::filled([
            'date' => $entry->entry_date->toDateString(),
            'quantity' => (float) $entry->quantity,
            'unit' => $entry->billAccount->unit,
            'rate' => (float) $entry->rate,
            'amount' => (float) $entry->amount,
            'note' => $entry->note,
            'paid_on' => $entry->transaction?->transaction_date->toDateString(),
        ]);
    }

    private static function filled(array $fields): array
    {
        return array_filter($fields, fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
