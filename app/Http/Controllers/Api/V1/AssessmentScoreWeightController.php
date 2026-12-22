<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AssessmentScoreWeight;
use App\Models\Employee;
use App\Services\AccessRoleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssessmentScoreWeightController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->current()->only([
            'id',
            'kpi_percent',
            'attitude_percent',
            'updated_by_employee_id',
            'updated_at',
        ])]);
    }

    public function update(Request $request, AccessRoleResolver $roles): JsonResponse
    {
        /** @var Employee $employee */
        $employee = $request->user();
        abort_unless($roles->canManageKpi($employee), 403, 'Hanya Admin KPI / SDM yang dapat mengatur bobot penilaian.');

        $validated = $request->validate([
            'kpi_percent' => ['required', 'integer', 'between:0,100'],
            'attitude_percent' => ['required', 'integer', 'between:0,100'],
        ]);
        abort_unless(
            $validated['kpi_percent'] + $validated['attitude_percent'] === 100,
            422,
            'Total bobot KPI dan sikap harus 100%.',
        );

        $weights = $this->current();
        $weights->update([
            ...$validated,
            'updated_by_employee_id' => $employee->id,
        ]);

        return response()->json(['data' => $weights->fresh()->only([
            'id',
            'kpi_percent',
            'attitude_percent',
            'updated_by_employee_id',
            'updated_at',
        ])]);
    }

    private function current(): AssessmentScoreWeight
    {
        return AssessmentScoreWeight::query()->firstOrCreate(
            ['id' => 'GLOBAL'],
            ['kpi_percent' => 70, 'attitude_percent' => 30],
        );
    }
}
