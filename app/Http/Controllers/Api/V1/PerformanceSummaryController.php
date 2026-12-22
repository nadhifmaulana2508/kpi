<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\KpiCycle;
use App\Models\OrgUnit;
use App\Models\PerformanceContract;
use App\Models\Position;
use App\Services\DemoScoreCalculator;
use App\Services\PerformanceSummaryAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class PerformanceSummaryController extends Controller
{
    /**
     * Return final-score analytics restricted to the employee's organizational scope.
     */
    public function __invoke(
        Request $request,
        PerformanceSummaryAccess $access,
        DemoScoreCalculator $scores,
    ): JsonResponse {
        /** @var Employee $employee */
        $employee = $request->user();
        $scope = $access->for($employee);
        $validated = $request->validate([
            'cycle_id' => ['nullable', 'string', 'max:100'],
            'region_id' => ['nullable', 'string', 'max:100'],
            'office_id' => ['nullable', 'string', 'max:100'],
            'position_id' => ['nullable', 'string', 'max:100'],
        ]);

        $units = $scope['units'];
        $unitsById = $units->keyBy('id');
        $regionIds = $scope['region_ids'];
        $officeIds = $scope['office_ids'];
        $regionId = $validated['region_id'] ?? null;
        $officeId = $validated['office_id'] ?? null;
        $positionId = $validated['position_id'] ?? null;

        abort_if($regionId && ! in_array($regionId, $regionIds, true), 422, 'Wilayah tidak tersedia dalam cakupan akses Anda.');
        abort_if($officeId && ! in_array($officeId, $officeIds, true), 422, 'Kantor tidak tersedia dalam cakupan akses Anda.');

        $visibleUnitIds = $scope['unit_ids'];
        if ($regionId) {
            $visibleUnitIds = array_values(array_intersect(
                $visibleUnitIds,
                $this->descendantIds(collect([$regionId]), $units),
            ));
        }
        if ($officeId) {
            $visibleUnitIds = array_values(array_intersect(
                $visibleUnitIds,
                $this->descendantIds(collect([$officeId]), $units),
            ));
        }

        $visibleCycles = KpiCycle::query()
            ->where('demo_only', true)
            ->whereHas('contracts', fn (Builder $query): Builder => $query
                ->demoOnly()
                ->whereIn('org_unit_id', $scope['unit_ids']))
            ->orderByDesc('starts_at')
            ->orderByDesc('created_at')
            ->get();
        $selectedCycleId = $validated['cycle_id'] ?? $visibleCycles->first()?->id;
        $cycle = $visibleCycles->firstWhere('id', $selectedCycleId);

        abort_if($selectedCycleId && ! $cycle, 422, 'Periode tidak tersedia dalam cakupan akses Anda.');

        $positionIds = $this->contractsInUnits($scope['unit_ids'])
            ->whereNotNull('position_id')
            ->distinct()
            ->pluck('position_id')
            ->all();
        $positions = Position::query()
            ->where('demo_only', true)
            ->whereIn('id', $positionIds)
            ->orderBy('name')
            ->get(['id', 'name']);

        abort_if($positionId && ! $positions->contains('id', $positionId), 422, 'Jabatan tidak tersedia dalam cakupan akses Anda.');

        $currentContracts = collect();
        $scoredFinals = collect();
        $trend = collect();
        $finalStatusCount = 0;

        if ($cycle) {
            $cycleQuery = $this->contractsInUnits($visibleUnitIds)->where('cycle_id', $cycle->id);
            if ($positionId) {
                $cycleQuery->where('position_id', $positionId);
            }
            $currentContracts = $cycleQuery->get(['id', 'cycle_id', 'org_unit_id', 'position_id', 'status']);
            $finalStatusCount = $currentContracts->where('status', 'FINAL')->count();
            $scoredFinals = $this->scoredFinals(
                (clone $cycleQuery)->where('status', 'FINAL')->with(['items', 'cycle', 'position'])->get(),
                $scores,
            );

            $trendQuery = $this->contractsInUnits($visibleUnitIds)->where('status', 'FINAL');
            if ($positionId) {
                $trendQuery->where('position_id', $positionId);
            }
            $trendContracts = $trendQuery->with(['items', 'cycle'])->get();
            $trend = $this->trendRows($trendContracts, $scores);
        }

        $gradeCounts = collect(['A', 'B', 'C', 'D', 'E'])->mapWithKeys(fn (string $grade): array => [$grade => 0]);
        foreach ($scoredFinals as $entry) {
            $gradeCounts[$entry['score']['rating']]++;
        }

        $totalCount = $currentContracts->count();
        $scoredCount = $scoredFinals->count();
        $averageScore = $scoredCount > 0
            ? round($scoredFinals->avg(fn (array $entry): float => (float) $entry['score']['final_score']), 2)
            : null;
        $standardCount = $gradeCounts['A'] + $gradeCounts['B'];

        return response()->json([
            'data' => [
                'scope_label' => $scope['scope_label'],
                'summary' => [
                    'cycle' => $cycle ? $this->cycleData($cycle) : null,
                    'average_final_score' => $averageScore,
                    'final_count' => $scoredCount,
                    'final_status_count' => $finalStatusCount,
                    'unscored_final_count' => max(0, $finalStatusCount - $scoredCount),
                    'total_count' => $totalCount,
                    'in_progress_count' => max(0, $totalCount - $finalStatusCount),
                    'standard_percent' => $scoredCount > 0 ? round($standardCount / $scoredCount * 100, 2) : null,
                ],
                'filters' => [
                    'cycles' => $visibleCycles->map(fn (KpiCycle $item): array => $this->cycleData($item))->values(),
                    'regions' => $units->whereIn('id', $regionIds)->map(fn (OrgUnit $unit): array => [
                        'id' => $unit->id,
                        'name' => $unit->name,
                    ])->values(),
                    'offices' => $units->whereIn('id', $officeIds)->map(fn (OrgUnit $unit): array => [
                        'id' => $unit->id,
                        'name' => $unit->name,
                    ])->values(),
                    'positions' => $positions->map(fn (Position $position): array => [
                        'id' => $position->id,
                        'name' => $position->name,
                    ])->values(),
                    'selected' => [
                        'cycle_id' => $cycle?->id,
                        'region_id' => $regionId,
                        'office_id' => $officeId,
                        'position_id' => $positionId,
                    ],
                ],
                'trend' => $trend,
                'grades' => collect(['A', 'B', 'C', 'D', 'E'])->map(fn (string $grade): array => [
                    'grade' => $grade,
                    'label' => $this->gradeLabel($grade),
                    'count' => $gradeCounts[$grade],
                ])->values(),
                'offices' => $this->officeRows($currentContracts, $scoredFinals, $officeIds, $unitsById),
                'under_target' => $this->underTargetRows($scoredFinals),
            ],
        ]);
    }

    /** @param list<string> $unitIds */
    private function contractsInUnits(array $unitIds): Builder
    {
        return PerformanceContract::query()
            ->demoOnly()
            ->whereIn('org_unit_id', $unitIds);
    }

    /**
     * @param  Collection<int, PerformanceContract>  $contracts
     * @return Collection<string, array{contract: PerformanceContract, score: array<string, mixed>}>
     */
    private function scoredFinals(Collection $contracts, DemoScoreCalculator $scores): Collection
    {
        return $contracts->mapWithKeys(function (PerformanceContract $contract) use ($scores): array {
            $score = $scores->calculate($contract);
            if ($score['final_score'] === null || $score['rating'] === null) {
                return [];
            }

            return [$contract->id => ['contract' => $contract, 'score' => $score]];
        });
    }

    /**
     * @param  Collection<int, PerformanceContract>  $contracts
     * @return list<array{cycle_id: string, period_name: string, starts_at: string, average_final_score: float, final_count: int, standard_percent: float}>
     */
    private function trendRows(Collection $contracts, DemoScoreCalculator $scores): array
    {
        $byCycle = $contracts->groupBy('cycle_id');
        $rows = [];

        foreach ($byCycle as $cycleId => $cycleContracts) {
            $scored = $this->scoredFinals($cycleContracts, $scores);
            if ($scored->isEmpty()) {
                continue;
            }

            $cycle = $cycleContracts->first()->cycle;
            $grades = $scored->countBy(fn (array $entry): string => $entry['score']['rating']);
            $rows[] = [
                'cycle_id' => (string) $cycleId,
                'period_name' => $cycle?->name ?? 'Periode',
                'starts_at' => $cycle?->starts_at?->toDateString() ?? '',
                'average_final_score' => round($scored->avg(fn (array $entry): float => (float) $entry['score']['final_score']), 2),
                'final_count' => $scored->count(),
                'standard_percent' => round((($grades->get('A', 0) + $grades->get('B', 0)) / $scored->count()) * 100, 2),
            ];
        }

        usort($rows, fn (array $left, array $right): int => strcmp($left['starts_at'], $right['starts_at']));

        return $rows;
    }

    /**
     * @param  Collection<int, PerformanceContract>  $contracts
     * @param  Collection<string, array{contract: PerformanceContract, score: array<string, mixed>}>  $scoredFinals
     * @param  list<string>  $officeIds
     * @param  Collection<string, OrgUnit>  $unitsById
     * @return list<array{id: string, name: string, final_count: int, total_count: int, average_final_score: float|null}>
     */
    private function officeRows(Collection $contracts, Collection $scoredFinals, array $officeIds, Collection $unitsById): array
    {
        $stats = collect($officeIds)->mapWithKeys(fn (string $id): array => [$id => [
            'id' => $id,
            'name' => $unitsById->get($id)?->name ?? $id,
            'final_count' => 0,
            'total_count' => 0,
            'scores' => [],
        ]])->all();

        foreach ($contracts as $contract) {
            $office = $this->officeForUnit((string) $contract->org_unit_id, $unitsById);
            if (! $office || ! array_key_exists($office->id, $stats)) {
                continue;
            }

            $stats[$office->id]['total_count']++;
            $score = $scoredFinals->get($contract->id)['score']['final_score'] ?? null;
            if ($score !== null) {
                $stats[$office->id]['final_count']++;
                $stats[$office->id]['scores'][] = (float) $score;
            }
        }

        return collect($stats)
            ->filter(fn (array $row): bool => $row['total_count'] > 0)
            ->map(fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'final_count' => $row['final_count'],
                'total_count' => $row['total_count'],
                'average_final_score' => count($row['scores']) > 0 ? round(array_sum($row['scores']) / count($row['scores']), 2) : null,
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<string, array{contract: PerformanceContract, score: array<string, mixed>}>  $scoredFinals
     * @return list<array{code: string, name: string, position_name: string, below_count: int, total_count: int, below_percent: float, penalty_count: int}>
     */
    private function underTargetRows(Collection $scoredFinals): array
    {
        $stats = [];

        foreach ($scoredFinals as $entry) {
            /** @var PerformanceContract $contract */
            $contract = $entry['contract'];
            foreach ($contract->items as $item) {
                $itemScore = $entry['score']['item_scores'][$item->id] ?? null;
                if ($itemScore === null) {
                    continue;
                }

                $key = $contract->position_id.'|'.($item->kpi_definition_id ?? $item->code);
                $stats[$key] ??= [
                    'code' => $item->code,
                    'name' => $item->name,
                    'position_name' => $contract->position?->name ?? 'Jabatan tidak diketahui',
                    'below_count' => 0,
                    'total_count' => 0,
                    'penalty_count' => 0,
                ];
                $stats[$key]['total_count']++;
                if ((float) $itemScore < 100.0) {
                    $stats[$key]['below_count']++;
                }
                if ($item->score_type === 'Z' && (float) $item->actual > 0.0) {
                    $stats[$key]['penalty_count']++;
                }
            }
        }

        return collect($stats)
            ->filter(fn (array $row): bool => $row['below_count'] > 0 || $row['penalty_count'] > 0)
            ->map(fn (array $row): array => $row + [
                'below_percent' => $row['total_count'] > 0 ? round($row['below_count'] / $row['total_count'] * 100, 2) : 0,
            ])
            ->sort(fn (array $left, array $right): int => ($right['penalty_count'] <=> $left['penalty_count'])
                ?: ($right['below_percent'] <=> $left['below_percent'])
                ?: ($right['below_count'] <=> $left['below_count']))
            ->take(5)
            ->values()
            ->all();
    }

    /** @param Collection<string, OrgUnit> $unitsById */
    private function officeForUnit(string $unitId, Collection $unitsById): ?OrgUnit
    {
        $current = $unitsById->get($unitId);
        $seen = [];
        $region = null;

        while ($current instanceof OrgUnit && ! in_array($current->id, $seen, true)) {
            $seen[] = $current->id;
            if (in_array($current->type, ['BRANCH', 'DIVISION', 'HEAD_OFFICE'], true)
                || str_starts_with(mb_strtolower(trim($current->name)), 'divisi ')) {
                return $current;
            }
            if ($region === null && $current->type === 'REGION') {
                $region = $current;
            }
            $current = $current->parent_id ? $unitsById->get($current->parent_id) : null;
        }

        return $region;
    }

    /**
     * @param  Collection<int, string>  $rootIds
     * @param  Collection<int, OrgUnit>  $units
     * @return list<string>
     */
    private function descendantIds(Collection $rootIds, Collection $units): array
    {
        $unitIds = $units->keyBy('id');
        $seen = $rootIds->filter(fn (string $id): bool => $unitIds->has($id))->unique()->values();
        $frontier = $seen;

        while ($frontier->isNotEmpty()) {
            $children = $units
                ->filter(fn (OrgUnit $unit): bool => $frontier->contains($unit->parent_id))
                ->pluck('id')
                ->diff($seen)
                ->values();
            $seen = $seen->merge($children)->unique()->values();
            $frontier = $children;
        }

        return $seen->all();
    }

    private function cycleData(KpiCycle $cycle): array
    {
        return [
            'id' => $cycle->id,
            'name' => $cycle->name,
            'cadence' => $cycle->cadence,
            'starts_at' => $cycle->starts_at?->toDateString(),
            'ends_at' => $cycle->ends_at?->toDateString(),
        ];
    }

    private function gradeLabel(string $grade): string
    {
        return match ($grade) {
            'A' => 'Memuaskan',
            'B' => 'Baik',
            'C' => 'Cukup',
            'D' => 'Kurang',
            default => 'Sangat Kurang',
        };
    }
}
