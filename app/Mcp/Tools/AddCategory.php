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

#[Name('add_category')]
#[Description('Add a category for income or expenses, optionally inside an existing one.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddCategory extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60', 'not_regex:/>/'],
            'type' => ['required', Rule::in(['income', 'expense'])],
            'parent' => ['nullable', 'string', 'max:255'],
        ]);
        $parent = isset($data['parent']) ? $this->categoryByName($user, $data['parent'], $data['type']) : null;

        if ($parent?->parent_id) {
            throw new LedgerException("{$parent->path()} is already a subcategory. Choose a main category as the parent.");
        }

        $this->ensureNewName($user, $data['name'], $data['type'], $parent?->id);

        $category = Category::create([
            'name' => $data['name'],
            'type' => $data['type'],
            'parent_id' => $parent?->id,
            'color' => $parent->color ?? '#6B7280',
            'icon' => 'tag',
        ])->refresh();
        $saved = Present::category($category);

        return $this->done("Added the {$category->type} category {$category->path()}.", ['category' => $saved], after: $saved);
    }

    private function ensureNewName(User $user, string $name, string $type, ?int $parentId): void
    {
        $same = $user->categories()->where('type', $type)->where('parent_id', $parentId)->get()
            ->first(fn (Category $category) => $this->sameName($category->name, $name));

        if ($same) {
            throw new LedgerException("There is already a category named {$same->name} there".($same->is_active ? '.' : ', but it is archived. Use restore_category with id '.$same->id.'.'));
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->min(2)->max(60)->required(),
            'type' => $schema->string()->enum(['income', 'expense'])->required(),
            'parent' => $schema->string()->description('Main category to put it in; leave out for a main category'),
        ];
    }
}
