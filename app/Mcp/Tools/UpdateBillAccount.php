<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Http\Requests\Bill\StoreBillAccountRequest;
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

#[Name('update_bill_account')]
#[Description('Change a monthly bill: its name, category, unit, notes or rate. A new rate counts from its day; older days and settled days keep the old one. Without confirm it changes nothing and reads back the bill as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateBillAccount extends LedgerTool
{
    public function __construct(private readonly BillService $bills) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'name' => ['nullable', 'string', 'min:2', 'max:100'],
            'category' => ['nullable', 'string', 'max:255'],
            'unit' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'rate' => ['nullable', ...array_slice(StoreBillAccountRequest::RATE, 1)],
            'rate_from' => ['nullable', $request->get('rate_from') === 'start' ? 'string' : 'date_format:Y-m-d'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $bill = $this->billById($user, $data['id']);
        $current = Present::bill($bill);

        if (isset($data['rate_from']) && ! isset($data['rate'])) {
            throw new LedgerException('Pass the new rate too.');
        }

        $changes = array_filter([
            'name' => $data['name'] ?? null,
            'category_id' => isset($data['category']) ? $this->categoryByName($user, $data['category'], 'expense')->id : null,
            'unit' => $data['unit'] ?? null,
        ]) + $this->texts($data, ['notes' => 'notes']);
        $from = $data['rate_from'] ?? $this->today($user);

        $change = function () use ($bill, $changes, $data, $from): array {
            $this->bills->update($bill, $changes);
            $days = isset($data['rate']) ? $this->bills->setRate($bill, $data['rate'], $from === 'start' ? null : $from) : 0;

            return [Present::bill($bill->fresh()), $days];
        };
        [$after, $days] = $this->tryOut($change);

        if ($after == $current) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the bill now and after the change.', [
                'current' => $current,
                'after' => $after,
            ] + (isset($data['rate']) ? ['rate_from' => $from, 'days_that_change' => $days, 'due_now' => $current['due'], 'due_after' => $after['due']] : []));
        }

        [$saved] = $change();

        return $this->done("{$saved['name']} was changed. The rate is ".Money::format($saved['rate'])." for each {$saved['unit']}, and ".Money::format($saved['due']).' is due.', ['bill' => $saved], $current, $saved);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Bill id from list_bills')->required(),
            'name' => $schema->string()->min(2)->max(100),
            'category' => $schema->string()->description('Another expense category'),
            'unit' => $schema->string()->max(20),
            'notes' => $schema->string()->description('New notes; an empty text removes them'),
            'rate' => $schema->number()->min(0.01)->description('New rupees for one unit'),
            'rate_from' => $schema->string()->description('First day of the new rate, YYYY-MM-DD, today if left out. "start" corrects a first rate that was wrong'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this'),
        ];
    }
}
