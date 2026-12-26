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

#[Name('add_contact')]
#[Description('Add a person or shop to lend to or borrow from.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddContact extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $same = $user->contacts()->get()->first(fn (Contact $contact) => $this->sameName($contact->name, $data['name']));

        if ($same) {
            throw new LedgerException("There is already a contact named {$same->name}".($same->is_active ? '.' : ', but archived. Use restore_contact with id '.$same->id.'.'));
        }

        $contact = Contact::create(['name' => $data['name']] + $this->texts($data, ['phone' => 'phone', 'email' => 'email', 'notes' => 'notes']))->refresh();
        $saved = Present::contact($contact);

        return $this->done("Added {$contact->name}.", ['contact' => $saved], after: $saved);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->min(2)->max(60)->required(),
            'phone' => $schema->string()->description('Phone number'),
            'email' => $schema->string()->description('Email address'),
            'notes' => $schema->string()->description('Anything to remember about them'),
        ];
    }
}
