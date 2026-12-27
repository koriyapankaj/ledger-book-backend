<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\User;
use App\Services\BillService;
use App\Support\UserDate;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_bill')]
#[Description('The days of one monthly bill in one month: what was taken, the total, which days are paid, and the days without an entry, which may be forgotten or days when nothing came.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetBill extends LedgerTool
{
    public function __construct(private readonly BillService $bills) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'bill' => ['required', 'string', 'max:255'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $bill = $this->billByName($user, $data['bill'], orArchived: true);
        $month = $data['month'] ?? UserDate::today()->format('Y-m');
        $entries = $this->bills->entriesOf($bill, $month)->reverse()->values();

        return $this->answer([
            'bill' => Present::bill($bill),
            'month' => $month,
            'total' => $this->bills->total($entries),
            'entries' => $entries->map(Present::billEntry(...))->all(),
            'days_without_entry' => $this->daysWithoutEntry($bill, $month, $entries),
        ]);
    }

    /**
     * From the first day ever recorded until today.
     *
     * @param  Collection<int, BillEntry>  $entries
     * @return array<int, string>
     */
    private function daysWithoutEntry(BillAccount $bill, string $month, Collection $entries): array
    {
        $first = $bill->entries()->min('entry_date');
        $from = CarbonImmutable::parse("{$month}-01");
        $to = $from->endOfMonth()->startOfDay()->min(UserDate::today());

        if ($first === null) {
            return [];
        }

        $taken = $entries->map(fn (BillEntry $entry) => $entry->entry_date->toDateString());

        return collect($from->max(CarbonImmutable::parse($first))->daysUntil($to))
            ->map(fn ($day) => $day->toDateString())
            ->diff($taken)
            ->values()
            ->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bill' => $schema->string()->description('Exact name of the bill from list_bills')->required(),
            'month' => $schema->string()->description('YYYY-MM, this month if left out'),
        ];
    }
}
