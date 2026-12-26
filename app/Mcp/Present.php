<?php

namespace App\Mcp;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;

/**
 * How records look to an AI app.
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
        ]);

        return array_filter([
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
            'in_trash' => $entry->trashed(),
        ], fn (mixed $value): bool => $value !== null);
    }

    public static function account(Account $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'type' => $account->subtype,
            'balance' => (float) $account->balance,
            'opening_balance' => (float) $account->opening_balance,
            'opening_date' => $account->opening_date?->toDateString(),
            'archived' => ! $account->is_active,
        ];
    }

    public static function category(Category $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->path(),
            'type' => $category->type,
            'archived' => ! $category->is_active,
        ];
    }
}
