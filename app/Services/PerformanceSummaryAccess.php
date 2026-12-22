<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Employee;
use App\Models\OrgUnit;
use Illuminate\Support\Collection;

class PerformanceSummaryAccess
{
    public function __construct(private readonly AccessRoleResolver $roles) {}

    /**
     * Resolve the organization units visible to a performance summary viewer.
     *
     * @return array{
     *     unit_ids: list<string>,
     *     region_ids: list<string>,
     *     office_ids: list<string>,
     *     is_admin: bool,
     *     scope_label: string,
     *     units: Collection<int, OrgUnit>
     * }
     */
    public function for(Employee $employee): array
    {
        abort_unless($employee->demo_only, 403, 'Ringkasan kinerja belum tersedia untuk identitas ini.');

        $assignment = $employee->activeAssignment()
            ->demoOnly()
            ->with(['position', 'orgUnit'])
            ->firstOrFail();
        $position = $assignment->position;
        $orgUnit = $assignment->orgUnit;
        $isAdmin = $this->roles->canManageKpi($employee, $assignment)
            || $this->roles->canViewMonitoring($employee, $assignment)
            || $this->roles->canManageAdjustments($employee, $assignment);
        $positionName = mb_strtolower($position->name);
        $isExecutive = in_array($position->access_role, ['DIREKSI', 'DEWAN_KOMISARIS'], true)
            || str_contains($positionName, 'direksi')
            || str_contains($positionName, 'direktur')
            || str_contains($positionName, 'dewan komisaris');
        $isPeGroup = mb_strtoupper(trim((string) $position->group_name)) === 'PE';

        abort_unless($isAdmin || $isPeGroup || $isExecutive, 403, 'Menu Ringkasan Kinerja hanya tersedia untuk level PE dan Admin.');

        $units = OrgUnit::query()
            ->where('demo_only', true)
            ->orderBy('name')
            ->get(['id', 'parent_id', 'type', 'name']);
        $unitsById = $units->keyBy('id');
        $ancestry = $this->ancestry($orgUnit->id, $unitsById);
        $isHeadOffice = $ancestry->contains(fn (OrgUnit $unit): bool => $unit->type === 'HEAD_OFFICE')
            || $ancestry->contains(fn (OrgUnit $unit): bool => str_contains(mb_strtolower($unit->name), 'kantor pusat'));
        $isSdmAndUmum = $isHeadOffice && $ancestry->contains(
            fn (OrgUnit $unit): bool => str_contains(mb_strtolower($unit->name), 'sdm dan umum'),
        );
        $exactUnitScope = false;

        if ($isAdmin || ($isHeadOffice && ($isExecutive || $isSdmAndUmum))) {
            $scopeRoots = $units->pluck('id');
            $scopeLabel = $isAdmin ? 'Seluruh unit' : ($isSdmAndUmum ? 'Seluruh unit · Divisi SDM dan Umum' : 'Seluruh unit · Pimpinan pusat');
        } elseif ($position->access_role === 'KORWIL') {
            $region = $this->regionFor($assignment, $ancestry, $unitsById);
            $scopeRoots = collect([$region?->id ?? $orgUnit->id]);
            $scopeLabel = $region ? $region->name : $orgUnit->name;
        } elseif (! $isHeadOffice && ($branch = $ancestry->first(fn (OrgUnit $unit): bool => $unit->type === 'BRANCH'))) {
            $scopeRoots = collect([$branch->id]);
            $scopeLabel = $branch->name;
        } elseif ($isHeadOffice) {
            $division = $ancestry->first(fn (OrgUnit $unit): bool => $unit->type === 'DIVISION'
                || str_starts_with(mb_strtolower(trim($unit->name)), 'divisi '));
            $scopeRoots = collect([$division?->id ?? $orgUnit->id]);
            $scopeLabel = $division?->name ?? $orgUnit->name;
            $exactUnitScope = $division === null;
        } else {
            $scopeRoots = collect([$orgUnit->id]);
            $scopeLabel = $orgUnit->name;
        }

        $unitIds = $exactUnitScope ? $scopeRoots->all() : $this->descendantIds($scopeRoots, $units);
        $officeIds = $this->officeIds($unitIds, $unitsById);
        $regionIds = $this->regionIds($officeIds, $unitsById);

        return [
            'unit_ids' => $unitIds,
            'region_ids' => $regionIds,
            'office_ids' => $officeIds,
            'is_admin' => $isAdmin,
            'scope_label' => $scopeLabel,
            'units' => $units,
        ];
    }

    /**
     * @param  Collection<string, OrgUnit>  $unitsById
     * @return Collection<int, OrgUnit>
     */
    private function ancestry(string $unitId, Collection $unitsById): Collection
    {
        $result = collect();
        $current = $unitsById->get($unitId);

        while ($current instanceof OrgUnit && ! $result->contains(fn (OrgUnit $unit): bool => $unit->id === $current->id)) {
            $result->push($current);
            $current = $current->parent_id ? $unitsById->get($current->parent_id) : null;
        }

        return $result;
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

    /**
     * @param  Collection<int, OrgUnit>  $ancestry
     * @param  Collection<string, OrgUnit>  $unitsById
     */
    private function regionFor(Assignment $assignment, Collection $ancestry, Collection $unitsById): ?OrgUnit
    {
        $assignedRegion = $assignment->korwil_unit_id ? $unitsById->get($assignment->korwil_unit_id) : null;
        if ($assignedRegion instanceof OrgUnit && $assignedRegion->type === 'REGION') {
            return $assignedRegion;
        }

        return $ancestry->first(fn (OrgUnit $unit): bool => $unit->type === 'REGION')
            ?? $ancestry->first(fn (OrgUnit $unit): bool => $unit->type === 'BRANCH');
    }

    /**
     * @param  list<string>  $unitIds
     * @param  Collection<string, OrgUnit>  $unitsById
     * @return list<string>
     */
    private function officeIds(array $unitIds, Collection $unitsById): array
    {
        $officeIds = collect();

        foreach ($unitIds as $unitId) {
            $ancestry = $this->ancestry($unitId, $unitsById);
            $office = $ancestry->first(fn (OrgUnit $unit): bool => in_array($unit->type, ['BRANCH', 'DIVISION', 'HEAD_OFFICE'], true)
                || str_starts_with(mb_strtolower(trim($unit->name)), 'divisi '))
                ?? $ancestry->first(fn (OrgUnit $unit): bool => $unit->type === 'REGION');

            if ($office) {
                $officeIds->push($office->id);
            }
        }

        return $officeIds->unique()->values()->all();
    }

    /**
     * @param  list<string>  $officeIds
     * @param  Collection<string, OrgUnit>  $unitsById
     * @return list<string>
     */
    private function regionIds(array $officeIds, Collection $unitsById): array
    {
        $regionIds = collect();

        foreach ($officeIds as $officeId) {
            $region = $this->ancestry($officeId, $unitsById)->first(
                fn (OrgUnit $unit): bool => $unit->type === 'REGION',
            );

            if ($region) {
                $regionIds->push($region->id);
            }
        }

        return $regionIds->unique()->values()->all();
    }
}
