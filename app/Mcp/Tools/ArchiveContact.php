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
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('archive_contact')]
#[Description('Archive one settled contact, also when the user says "delete": it is hidden for new entries, its history stays, and it can be restored. Refused while money is open. Without confirm it changes nothing and reads the contact back.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class ArchiveContact extends LedgerTool
{
    public function __construct(private readonly ContactService $contacts) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate(['id' => ['required', 'integer'], 'confirm' => ['nullable', 'boolean']]);
        $contact = $this->contactById($user, $data['id']);
        $current = Present::contact($contact);

        if (! $contact->is_active) {
            throw new LedgerException("{$contact->name} is already archived.");
        }

        $this->contacts->ensureSettled($contact);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This contact would be archived.', ['contact' => $current]);
        }

        $this->countRemoval($user);
        $after = Present::contact($this->contacts->archive($contact));

        return $this->done("{$contact->name} is archived. restore_contact with id {$contact->id} brings the contact back.", ['contact' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Contact id from list_contacts')->required(),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this'),
        ];
    }
}
