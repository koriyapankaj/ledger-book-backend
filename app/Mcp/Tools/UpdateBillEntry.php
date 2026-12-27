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

#[Name('update_bill_entry')]
#[Description('Correct one day of a monthly bill, also an older one, as long as it is not settled. Without confirm it changes nothing and reads back the day as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateBillEntry extends LedgerTool
{
    public function __construct(private readonly BillService $bills) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'bill' => ['required', 'string', 'max:255'],
            'date' => ['required', 'date_format:Y-m-d'],
            'quantity' => ['nullable', ...SaveBillEntryRequest::QUANTITY],
            'new_date' => ['nullable', ...$this->pastDateRules($user)],
            'note' => ['nullable', 'string', 'max:200'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $bill = $this->billByName($user, $data['bill'], orArchived: true);
        $entry = $this->billEntry($bill, $data['date']);
        $current = Present::billEntry($entry);
        $change = fn (): array => Present::billEntry($this->bills->updateEntry($entry, array_filter([
            'quantity' => $data['quantity'] ?? null,
            'entry_date' => $data['new_date'] ?? null,
        ]) + $this->texts($data, ['note' => 'note'])));
        $after = $this->tryOut($change);

        if ($after == $current) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the day now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $saved = $change();
        $billNow = Present::bill($bill);

        return $this->done(
            "{$this->bills->day($saved['date'])} is now {$this->bills->quantity($saved['quantity'], $bill)}, ".Money::format($saved['amount']).". {$bill->name} has ".Money::format($billNow['due']).' due.',
            ['entry' => $saved, 'bill' => $billNow],
            $current,
            $saved,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bill' => $schema->string()->description('Exact name of the bill from list_bills')->required(),
            'date' => $schema->string()->description('The day to correct, YYYY-MM-DD')->required(),
            'quantity' => $schema->number()->min(0.001)->description('The right total of that day, in the unit of the bill'),
            'new_date' => $schema->string()->description('Only if it was another day, YYYY-MM-DD'),
            'note' => $schema->string()->description('New note; an empty text removes it'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this change'),
        ];
    }
}
