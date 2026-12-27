<?php

namespace App\Mcp\Tools;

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

#[Name('add_bill_account')]
#[Description('Add a monthly bill for one vendor: something taken daily and paid together later, like milk, a newspaper, ironing or water cans. It has one rate for each unit; a vendor with several prices needs one bill for each price.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddBillAccount extends LedgerTool
{
    public function __construct(private readonly BillService $bills) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'category' => ['required', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:20'],
            'rate' => StoreBillAccountRequest::RATE,
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $saved = Present::bill($this->bills->create([
            'name' => $data['name'],
            'category_id' => $this->categoryByName($user, $data['category'], 'expense')->id,
            'unit' => $data['unit'],
            'rate' => $data['rate'],
            'notes' => $data['notes'] ?? null,
        ]));

        return $this->done("Added the bill {$saved['name']}: ".Money::format($saved['rate'])." for each {$saved['unit']}, paid from the category {$saved['category']}.", ['bill' => $saved], after: $saved);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->min(2)->max(100)->description('Vendor or thing, e.g. Ramesh Milk')->required(),
            'category' => $schema->string()->description('Exact expense category from list_categories; the payment counts there')->required(),
            'unit' => $schema->string()->max(20)->description('One of what is counted, e.g. litre, copy, piece, can')->required(),
            'rate' => $schema->number()->min(0.01)->description('Rupees for one unit')->required(),
            'notes' => $schema->string()->description('Only if the user gives them'),
        ];
    }
}
