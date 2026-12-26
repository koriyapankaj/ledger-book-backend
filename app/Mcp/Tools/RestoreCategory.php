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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('restore_category')]
#[Description('Bring one archived category back so new entries can use it.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RestoreCategory extends LedgerTool
{
    public function __construct(private readonly CategoryService $categories) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $category = $this->categoryById($user, $request->validate(['id' => ['required', 'integer']])['id']);
        $current = Present::category($category);

        if ($category->is_active) {
            throw new LedgerException("{$category->path()} is not archived.");
        }

        $after = Present::category($this->categories->restore($category));

        return $this->done("{$category->path()} is back.", ['category' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Category id from list_categories with include_archived')->required(),
        ];
    }
}
