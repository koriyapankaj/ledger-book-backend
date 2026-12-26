<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_contact')]
#[Description('Change the name, phone, email or notes of one contact. Without confirm it changes nothing and reads back the contact as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateContact extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'min:2', 'max:60'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $contact = $this->contactById($user, $data['id']);
        $current = Present::contact($contact);

        $contact->fill(array_filter(['name' => $data['name'] ?? null]) + $this->texts($data, ['phone' => 'phone', 'email' => 'email', 'notes' => 'notes']));

        if (! $contact->isDirty()) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        $taken = $user->contacts()->whereKeyNot($contact->id)->get()->contains(fn (Contact $other) => $this->sameName($other->name, $contact->name));

        if ($contact->isDirty('name') && $taken) {
            throw new LedgerException("There is already another contact named {$contact->name}.");
        }

        $after = Present::contact($contact);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the contact now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $contact->save();

        return $this->done("{$contact->name} was changed.", ['contact' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Contact id from list_contacts')->required(),
            'name' => $schema->string()->min(2)->max(60)->description('New name'),
            'phone' => $schema->string()->description('Phone number'.'; an empty text removes it'),
            'email' => $schema->string()->description('Email address'.'; an empty text removes it'),
            'notes' => $schema->string()->description('Anything to remember about them'.'; an empty text removes them'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this'),
        ];
    }
}
