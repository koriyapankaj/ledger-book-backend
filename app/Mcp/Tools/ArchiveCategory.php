<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\CategoryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('archive_category')]
#[Description('Archive one category, also when the user says "delete": it is hidden for new entries, old entries keep it, and it can be restored. Without confirm it changes nothing and reads the category back.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class ArchiveCategory extends LedgerTool
{
    public function __construct(private readonly CategoryService $categories) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $category = $this->categoryById($user, $data['id']);
        $current = Present::category($category);

        if (! $category->is_active) {
            throw new LedgerException("{$category->path()} is already archived.");
        }

        if (! $this->confirmed($request)) {
            return $this->askFirst('This category would be archived.', [
                'category' => $current,
                'entries_that_keep_it' => $category->transactions()->count(),
            ]);
        }

        $this->countRemoval($user);
        $after = Present::category($this->categories->archive($category));

        return $this->done("{$category->path()} is archived. restore_category with id {$category->id} brings it back.", ['category' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Category id from list_categories')->required(),
            'confirm' => $schema->boolean()->description('true only after the user said yes to archiving exactly this category'),
        ];
    }
}
