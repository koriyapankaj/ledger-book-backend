<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Http\Requests\Bill\SaveBillEntryRequest;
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

#[Name('add_bill_entry')]
#[Description('Record what was taken on one day for a monthly bill, e.g. half a litre of milk. Also for a day in the past that was forgotten. It is only a record: no expense, no balance changes. Each day has one entry with its total.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddBillEntry extends LedgerTool
{
    public function __construct(private readonly BillService $bills) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'bill' => ['required', 'string', 'max:255'],
            'quantity' => ['required', ...SaveBillEntryRequest::QUANTITY],
            'date' => ['nullable', ...$this->pastDateRules($user)],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $bill = $this->billByName($user, $data['bill']);
        $date = $data['date'] ?? $this->today($user);
        $same = $this->bills->entryOn($bill, $date);

        if ($same && ! $same->isPaid()) {
            throw new LedgerException("{$bill->name} already has {$this->bills->quantity($same->quantity, $bill)} on {$this->bills->day($date)}, so nothing was added. If more was taken that day, use update_bill_entry with the total of the day.");
        }

        $entry = $this->bills->addEntry($bill, ['entry_date' => $date, 'quantity' => $data['quantity'], 'note' => $data['note'] ?? null]);
        [$saved, $after] = [Present::billEntry($entry), Present::bill($bill)];

        return $this->done(
            "Saved {$this->bills->quantity($entry->quantity, $bill)} for {$this->bills->day($date)}, ".Money::format($entry->amount).". {$bill->name} now has ".Money::format($after['due']).' due.',
            ['entry' => $saved, 'bill' => $after],
            after: $saved,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bill' => $schema->string()->description('Exact name of the bill from list_bills')->required(),
            'quantity' => $schema->number()->min(0.001)->description('How much on that day in all, in the unit of the bill, e.g. 0.5')->required(),
            'date' => $schema->string()->description('YYYY-MM-DD, today if left out; any day in the past is fine'),
            'note' => $schema->string()->description('Only if the user gives one'),
        ];
    }
}
