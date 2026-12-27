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
#[Description('Change one category: its name, parent, look, order or description. Old entries follow along. Without confirm it changes nothing and reads back the category as it is and as it would become.')]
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
            'parent' => ['nullable', 'string', 'max:255'],
            'icon' => ['nullable', Rule::in(AddCategory::ICONS)],
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'description' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $category = $this->categoryById($user, $data['id']);
        $current = Present::category($category);

        $category->fill(array_filter([
            'name' => $data['name'] ?? null,
            'type' => $data['type'] ?? null,
            'icon' => $data['icon'] ?? null,
            'color' => $data['color'] ?? null,
            'order' => $data['order'] ?? null,
        ], fn (mixed $value): bool => $value !== null) + $this->texts($data, ['description' => 'description']));

        if (isset($data['parent'])) {
            $this->move($user, $category, trim($data['parent']));
        }

        if (! $category->isDirty()) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        if ($category->isDirty('type') && $this->isInUse($category)) {
            throw new LedgerException('The type can only change while the category has no entries, budgets, bill accounts, parent or subcategories.');
        }

        $this->ensureFreeName($user, $category);
        $after = Present::category($category);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the category now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $category->save();

        return $this->done("The category is now {$category->path()} ({$category->type}).", ['category' => $after], $current, $after);
    }

    /**
     * Put it inside another main category, or make it a main category itself.
     */
    private function move(User $user, Category $category, string $parent): void
    {
        $new = $parent === '' ? null : $this->categoryByName($user, $parent, $category->type);

        if ($new && $category->children()->exists()) {
            throw new LedgerException("{$category->name} has subcategories, so it cannot go inside another category.");
        }

        if ($new && ($new->parent_id || $new->is($category))) {
            throw new LedgerException('Choose another main category as the parent.');
        }

        $category->parent_id = $new?->id;
        $category->setRelation('parent', $new);
    }

    private function isInUse(Category $category): bool
    {
        return $category->parent_id !== null
            || $category->children()->exists()
            || $category->budgets()->exists()
            || $category->billAccounts()->exists()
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
            'parent' => $schema->string()->description('Main category to move it into; an empty text makes it a main category'),
            'icon' => $schema->string()->enum(AddCategory::ICONS)->description('Icon in the app'),
            'color' => $schema->string()->description('Hex color in the app, e.g. #EF4444'),
            'order' => $schema->integer()->min(0)->description('Place in the list, 0 is first'),
            'description' => $schema->string()->description('What belongs in it; an empty text removes it'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this change'),
        ];
    }
}
