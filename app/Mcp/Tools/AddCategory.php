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
    /** The icons the app can show. */
    public const ICONS = ['tag', 'utensils', 'coffee', 'car', 'shopping-bag', 'film', 'file-text', 'heart', 'book-open', 'home', 'user', 'plane', 'shield', 'trending-up', 'briefcase', 'laptop', 'store', 'dollar-sign', 'zap', 'smartphone', 'wifi', 'droplet', 'flame', 'more-horizontal'];

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60', 'not_regex:/>/'],
            'type' => ['required', Rule::in(['income', 'expense'])],
            'parent' => ['nullable', 'string', 'max:255'],
            'icon' => ['nullable', Rule::in(self::ICONS)],
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'description' => ['nullable', 'string', 'max:1000'],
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
            'color' => $data['color'] ?? $parent->color ?? '#6B7280',
            'icon' => $data['icon'] ?? 'tag',
            'order' => $data['order'] ?? 0,
            'description' => $data['description'] ?? null,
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
            'icon' => $schema->string()->enum(self::ICONS)->description('Icon in the app'),
            'color' => $schema->string()->description('Hex color in the app, e.g. #EF4444'),
            'order' => $schema->integer()->min(0)->description('Place in the list, 0 is first'),
            'description' => $schema->string()->description('What belongs in it'),
        ];
    }
}
