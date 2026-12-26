<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\ContactService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('restore_contact')]
#[Description('Bring one archived contact back.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RestoreContact extends LedgerTool
{
    public function __construct(private readonly ContactService $contacts) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $contact = $this->contactById($user, $request->validate(['id' => ['required', 'integer']])['id']);
        $current = Present::contact($contact);

        if ($contact->is_active) {
            throw new LedgerException("{$contact->name} is not archived.");
        }

        $after = Present::contact($this->contacts->restore($contact));

        return $this->done("{$contact->name} is back.", ['contact' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Contact id from list_contacts with include_archived')->required(),
        ];
    }
}
