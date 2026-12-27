<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\BillService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete_bill_entry')]
#[Description('Delete one day of a monthly bill, e.g. when nothing came that day. Only while it is not settled. To undo it, add the day again. Without confirm it deletes nothing and reads the day back.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteBillEntry extends LedgerTool
{
    public function __construct(private readonly BillService $bills) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'bill' => ['required', 'string', 'max:255'],
            'date' => ['required', 'date_format:Y-m-d'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $bill = $this->billByName($user, $data['bill'], orArchived: true);
        $entry = $this->billEntry($bill, $data['date']);
        $this->bills->ensureUnpaid($entry);
        $current = Present::billEntry($entry);

        if (! $this->confirmed($request)) {
            return $this->askFirst("This day of {$bill->name} would be deleted.", ['entry' => $current]);
        }

        $this->countRemoval($user);
        $this->bills->deleteEntry($entry);
        $billNow = Present::bill($bill);

        return $this->done(
            "{$this->bills->day($data['date'])} is deleted. {$bill->name} now has ".Money::format($billNow['due']).' due.',
            ['entry' => $current, 'bill' => $billNow],
            before: $current,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bill' => $schema->string()->description('Exact name of the bill from list_bills')->required(),
            'date' => $schema->string()->description('The day to delete, YYYY-MM-DD')->required(),
            'confirm' => $schema->boolean()->description('true only after the user said yes to deleting exactly this day'),
        ];
    }
}
