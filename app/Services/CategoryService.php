<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\Category;

class CategoryService
{
    /**
     * Archived categories are hidden for new entries; old entries keep them.
     */
    public function archive(Category $category): Category
    {
        $active = $category->children()->active()->pluck('name');

        if ($active->isNotEmpty()) {
            throw new LedgerException("{$category->name} still has active subcategories: {$active->implode(', ')}. Archive those first.");
        }

        $this->ensureNoBills($category);

        $category->update(['is_active' => false]);

        return $category;
    }

    public function restore(Category $category): Category
    {
        $parent = $category->parent()->first();

        if ($parent && ! $parent->is_active) {
            throw new LedgerException("Restore the parent category {$parent->name} first.");
        }

        $category->update(['is_active' => true]);

        return $category;
    }

    public function delete(Category $category): void
    {
        if ($category->transactions()->exists()) {
            throw new LedgerException('Cannot delete category with existing transactions. Please deactivate instead.');
        }

        if ($category->hasChildren()) {
            throw new LedgerException('Cannot delete category with subcategories. Please delete subcategories first.');
        }

        $this->ensureNoBills($category);

        $category->delete();
    }

    /**
     * Paying a bill needs its category.
     */
    public function ensureNoBills(Category $category): void
    {
        $bills = $category->billAccounts()->active()->pluck('name');

        if ($bills->isNotEmpty()) {
            throw new LedgerException("{$category->name} is used by the bill account {$bills->implode(', ')}. Choose another category there first.");
        }
    }
}
