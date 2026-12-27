<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Bill\SettleBillRequest;
use App\Http\Requests\Bill\StoreBillAccountRequest;
use App\Http\Requests\Bill\UpdateBillAccountRequest;
use App\Http\Resources\BillAccountResource;
use App\Http\Resources\TransactionResource;
use App\Models\BillAccount;
use App\Services\BillService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillAccountController extends Controller
{
    public function __construct(private readonly BillService $bills) {}

    public function index(Request $request): JsonResponse
    {
        $accounts = BillAccount::with(['rates', 'unpaidEntries'])
            ->when($request->boolean('active_only'), fn ($query) => $query->active())
            ->orderBy('name')
            ->get();

        return response()->json([
            'bill_accounts' => BillAccountResource::collection($accounts),
            'total_due' => $accounts->sum(fn (BillAccount $bill) => Money::toPaise($this->bills->due($bill)['due'])) / 100,
        ]);
    }

    public function store(StoreBillAccountRequest $request): JsonResponse
    {
        return $this->answer('Bill account created successfully', $this->bills->create($request->validated()), status: 201);
    }

    public function show(BillAccount $billAccount): JsonResponse
    {
        return response()->json(['bill_account' => new BillAccountResource($billAccount)]);
    }

    public function update(UpdateBillAccountRequest $request, BillAccount $billAccount): JsonResponse
    {
        return $this->answer('Bill account updated successfully', $this->bills->update($billAccount, $request->validated()));
    }

    public function destroy(BillAccount $billAccount): JsonResponse
    {
        $this->bills->delete($billAccount);

        return response()->json(['message' => 'Bill account deleted successfully']);
    }

    /**
     * A new rate from a day on. Without a day it corrects the rate from the start.
     */
    public function setRate(Request $request, BillAccount $billAccount): JsonResponse
    {
        $data = $request->validate(['rate' => StoreBillAccountRequest::RATE, 'effective_from' => ['nullable', 'date_format:Y-m-d']]);
        $changed = $this->bills->setRate($billAccount, $data['rate'], $data['effective_from'] ?? null);

        return $this->answer('Rate saved successfully', $billAccount, ['changed_days' => $changed]);
    }

    /**
     * What settling would pay, before anything is saved.
     */
    public function settlement(Request $request, BillAccount $billAccount): JsonResponse
    {
        $upTo = $request->validate(['up_to' => ['nullable', 'date_format:Y-m-d']])['up_to'] ?? null;

        return response()->json(['settlement' => $this->bills->settlement($billAccount, $upTo)]);
    }

    public function settle(SettleBillRequest $request, BillAccount $billAccount): JsonResponse
    {
        $payment = $this->bills->settle($billAccount, $request->validated());

        return $this->answer('Bill settled successfully', $billAccount->refresh(), ['transaction' => new TransactionResource($payment)], 201);
    }

    private function answer(string $message, BillAccount $bill, array $more = [], int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'bill_account' => new BillAccountResource($bill)] + $more, $status);
    }
}
