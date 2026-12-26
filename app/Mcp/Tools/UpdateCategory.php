<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Category;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_category')]
#[Description('Rename one category or change its type. Old entries show the new name. Without confirm it changes nothing and reads back the category as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateCategory extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'min:2', 'max:60', 'not_regex:/>/'],
            'type' => ['nullable', Rule::in(['income', 'expense'])],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $category = $this->categoryById($user, $data['id']);
        $current = Present::category($category);

        $category->fill(array_filter(['name' => $data['name'] ?? null, 'type' => $data['type'] ?? null]));

        if (! $category->isDirty()) {
            throw new LedgerException('Nothing to change: pass a new name or type.');
        }

        if ($category->isDirty('type') && $this->isInUse($category)) {
            throw new LedgerException('The type can only change while the category has no entries, budgets, parent or subcategories.');
        }

        $this->ensureFreeName($user, $category);
        $after = Present::category($category);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the category now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $category->save();

        return $this->done("The category is now {$category->path()} ({$category->type}).", ['category' => $after], $current, $after);
    }

    private function isInUse(Category $category): bool
    {
        return $category->parent_id !== null
            || $category->children()->exists()
            || $category->budgets()->exists()
            || $category->transactions()->withTrashed()->exists();
    }

    private function ensureFreeName(User $user, Category $category): void
    {
        $taken = $user->categories()->whereKeyNot($category->id)->where('type', $category->type)->where('parent_id', $category->parent_id)->get()
            ->contains(fn (Category $other) => $this->sameName($other->name, $category->name));

        if ($taken) {
            throw new LedgerException("There is already a category named {$category->name} there.");
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Category id from list_categories')->required(),
            'name' => $schema->string()->min(2)->max(60)->description('New name, without the parent'),
            'type' => $schema->string()->enum(['income', 'expense'])->description('New type; only for an unused category'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this change'),
        ];
    }
}
