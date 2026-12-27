<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\BillService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('archive_bill_account')]
#[Description('Archive one monthly bill, also when the user says "stop" or "delete": it is hidden for new days, its history stays, and it can be restored. Refused while money is due. Without confirm it changes nothing and reads the bill back.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class ArchiveBillAccount extends LedgerTool
{
    public function __construct(private readonly BillService $bills) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate(['id' => ['required', 'integer'], 'confirm' => ['nullable', 'boolean']]);
        $bill = $this->billById($user, $data['id']);
        $current = Present::bill($bill);

        if (! $bill->is_active) {
            throw new LedgerException("{$bill->name} is already archived.");
        }

        $this->bills->ensureNothingDue($bill);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This bill would be archived.', ['bill' => $current]);
        }

        $this->countRemoval($user);
        $after = Present::bill($this->bills->archive($bill));

        return $this->done("{$bill->name} is archived. restore_bill_account with id {$bill->id} brings it back.", ['bill' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Bill id from list_bills')->required(),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this'),
        ];
    }
}
