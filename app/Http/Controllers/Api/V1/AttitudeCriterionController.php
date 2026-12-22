<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttitudeCriterion;
use Illuminate\Http\JsonResponse;

class AttitudeCriterionController extends Controller
{
    public function index(): JsonResponse
    {
        $criteria = AttitudeCriterion::query()
            ->active()
            ->with('rubrics')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $criteria->map(fn (AttitudeCriterion $criterion): array => [
                'id' => $criterion->id,
                'code' => $criterion->code,
                'legacy_key' => $criterion->legacy_key,
                'name' => $criterion->name,
                'definition' => $criterion->definition,
                'sort_order' => $criterion->sort_order,
                'rubrics' => $criterion->rubrics->map(fn ($rubric): array => [
                    'score' => $rubric->score,
                    'label' => $rubric->label,
                    'description' => $rubric->description,
                ])->values(),
            ])->values(),
        ]);
    }
}
