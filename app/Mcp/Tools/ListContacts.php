<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Contact;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_contacts')]
#[Description('Who owes whom: every contact with the open amount, and the totals. A positive balance means the contact owes the user, a negative one means the user owes the contact.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListContacts extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $request->validate(['only_open' => ['nullable', 'boolean'], 'include_archived' => ['nullable', 'boolean']]);

        $contacts = $user->contacts()
            ->when(! $request->boolean('include_archived'), fn ($query) => $query->active())
            ->orderBy('name')
            ->get();
        $owedToYou = $contacts->sum(fn (Contact $contact) => max(0, Money::toPaise($contact->balance)));
        $youOwe = $contacts->sum(fn (Contact $contact) => max(0, -Money::toPaise($contact->balance)));

        return $this->answer([
            'contacts' => $contacts
                ->when($request->boolean('only_open'), fn ($all) => $all->reject->isSettled())
                ->sortByDesc(fn (Contact $contact) => abs((float) $contact->balance))
                ->map(Present::contact(...))->values()->all(),
            'owed_to_you' => $owedToYou / 100,
            'you_owe' => $youOwe / 100,
            'net' => ($owedToYou - $youOwe) / 100,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'only_open' => $schema->boolean()->description('Leave out contacts that are settled'),
            'include_archived' => $schema->boolean()->description('Also show archived contacts'),
        ];
    }
}
