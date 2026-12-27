<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Bill\SaveBillEntryRequest;
use App\Http\Resources\BillEntryResource;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Services\BillService;
use App\Support\UserDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillEntryController extends Controller
{
    public function __construct(private readonly BillService $bills) {}

    /**
     * The days of one month, newest first.
     */
    public function index(Request $request, BillAccount $billAccount): JsonResponse
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? UserDate::today()->format('Y-m');
        $entries = $this->bills->entriesOf($billAccount, $month);

        return response()->json([
            'month' => $month,
            'entries' => BillEntryResource::collection($entries),
            'total' => $this->bills->total($entries),
        ]);
    }

    public function store(SaveBillEntryRequest $request, BillAccount $billAccount): JsonResponse
    {
        return response()->json([
            'message' => 'Entry added successfully',
            'entry' => new BillEntryResource($this->bills->addEntry($billAccount, $request->validated())),
        ], 201);
    }

    public function update(SaveBillEntryRequest $request, BillEntry $billEntry): JsonResponse
    {
        return response()->json([
            'message' => 'Entry updated successfully',
            'entry' => new BillEntryResource($this->bills->updateEntry($billEntry, $request->validated())),
        ]);
    }

    public function destroy(BillEntry $billEntry): JsonResponse
    {
        $this->bills->deleteEntry($billEntry);

        return response()->json(['message' => 'Entry deleted successfully']);
    }
}
