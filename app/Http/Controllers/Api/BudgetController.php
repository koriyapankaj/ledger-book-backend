<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Budget\StoreBudgetRequest;
use App\Http\Requests\Budget\UpdateBudgetRequest;
use App\Http\Resources\BudgetResource;
use App\Models\Budget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $budgets = Budget::query()
            ->when($request->boolean('active_only'), fn ($query) => $query->active())
            ->when($request->boolean('current_only'), fn ($query) => $query->current())
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['budgets' => BudgetResource::collection($budgets)]);
    }

    public function store(StoreBudgetRequest $request): JsonResponse
    {
        $budget = Budget::create($request->validated());

        return response()->json([
            'message' => 'Budget created successfully',
            'budget' => new BudgetResource($budget->refresh()),
        ], 201);
    }

    public function show(Budget $budget): JsonResponse
    {
        return response()->json(['budget' => new BudgetResource($budget)]);
    }

    public function update(UpdateBudgetRequest $request, Budget $budget): JsonResponse
    {
        $budget->update($request->validated());

        return response()->json([
            'message' => 'Budget updated successfully',
            'budget' => new BudgetResource($budget->refresh()),
        ]);
    }

    public function destroy(Budget $budget): JsonResponse
    {
        $budget->delete();

        return response()->json(['message' => 'Budget deleted successfully']);
    }
}
