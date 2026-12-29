<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Employee;
use App\Models\PerformanceContract;
use Illuminate\Database\Eloquent\Builder;

class ReviewerChainResolver
{
    /**
     * @return array{P1: ?Employee, P2: ?Employee}
     */
    public function resolve(PerformanceContract $contract): array
    {
        $subject = $contract->employee;
        $asOf = $contract->cycle?->starts_at?->toDateString() ?? now()->toDateString();
        $assignment = $subject ? $this->assignmentAt($subject, $asOf) : null;
        $slots = ['P1' => null, 'P2' => null];

        if (! $subject || ! $assignment) {
            return $slots;
        }

        $chain = $this->supervisorChain($subject, $assignment, $asOf);
        $subjectRole = $assignment->position?->access_role;
        $isExecutiveGroup = mb_strtoupper(trim((string) $assignment->position?->group_name)) === 'PE';
        $organizationScope = $this->organizationScope($assignment, $chain);

        if ($isExecutiveGroup && $subjectRole === 'KEPALA_CABANG') {
            $slots['P1'] = $this->firstReviewerWithRole($chain, 'KORWIL');
            $slots['P2'] = $this->firstMainDirector($chain);

            return $slots;
        }

        if ($isExecutiveGroup && in_array($subjectRole, ['KEPALA_DIVISI', 'KORWIL'], true)) {
            $slots['P1'] = $this->firstMainDirector($chain);

            return $slots;
        }

        if ($subjectRole === 'KEPALA_BIDANG') {
            $reviewerRole = match ($organizationScope) {
                'BRANCH' => 'KEPALA_CABANG',
                'REGION' => 'KORWIL',
                default => 'KEPALA_DIVISI',
            };
            $slots['P1'] = $this->firstReviewerWithRole($chain, $reviewerRole);

            return $slots;
        }

        if (! in_array($subjectRole, ['PEGAWAI', 'KEPALA_SUB_BIDANG'], true)) {
            return $slots;
        }

        if ($organizationScope === 'REGION') {
            $slots['P1'] = $this->firstReviewerWithRole($chain, 'KORWIL');

            return $slots;
        }

        if ($organizationScope === 'BRANCH') {
            $slots['P1'] = $this->firstReviewerWithRole($chain, 'KEPALA_BIDANG');
            $slots['P2'] = $this->firstReviewerWithRole($chain, 'KEPALA_CABANG');

            return $slots;
        }

        if ($organizationScope === 'HEAD_OFFICE') {
            $slots['P1'] = $this->firstReviewerWithRole($chain, 'KEPALA_BIDANG');
            $slots['P2'] = $this->firstReviewerWithRole($chain, 'KEPALA_DIVISI');
        }

        return $slots;
    }

    public function positionNameAt(?Employee $employee, string $asOf): ?string
    {
        return $employee ? $this->assignmentAt($employee, $asOf)?->position?->name : null;
    }

    /**
     * @param  array{employee: Employee, role: ?string, position_name: string}[]  $chain
     */
    private function organizationScope(Assignment $assignment, array $chain): ?string
    {
        $unit = $assignment->orgUnit;

        for ($depth = 0; $unit && $depth < 8; $depth++) {
            $type = strtoupper(trim((string) $unit->type));

            if (in_array($type, ['BRANCH', 'CASH_OFFICE'], true)) {
                return 'BRANCH';
            }

            if ($type === 'REGION') {
                return 'REGION';
            }

            if (in_array($type, ['HEAD_OFFICE', 'HEADQUARTERS'], true)) {
                return 'HEAD_OFFICE';
            }

            $unit = $unit->parent;
        }

        $chainRoles = array_column($chain, 'role');

        if (in_array('KEPALA_CABANG', $chainRoles, true)) {
            return 'BRANCH';
        }

        if (in_array('KORWIL', $chainRoles, true)) {
            return 'REGION';
        }

        if (in_array('KEPALA_DIVISI', $chainRoles, true)) {
            return 'HEAD_OFFICE';
        }

        return null;
    }

    /**
     * @return array{employee: Employee, role: ?string, position_name: string}[]
     */
    private function supervisorChain(Employee $subject, Assignment $subjectAssignment, string $asOf): array
    {
        $nextEmployeeId = $subjectAssignment->supervisor_employee_id;
        $chain = [];
        $seen = [$subject->id => true];

        for ($depth = 0; $nextEmployeeId && $depth < 12; $depth++) {
            if (isset($seen[$nextEmployeeId])) {
                break;
            }

            $seen[$nextEmployeeId] = true;
            $reviewer = Employee::query()
                ->where('demo_only', $subject->demo_only)
                ->find($nextEmployeeId);

            if (! $reviewer) {
                break;
            }

            $reviewerAssignment = $this->assignmentAt($reviewer, $asOf);
            if (! $reviewerAssignment) {
                break;
            }

            $chain[] = [
                'employee' => $reviewer,
                'role' => $reviewer->active ? $reviewerAssignment->position?->access_role : null,
                'position_name' => (string) ($reviewerAssignment->position?->name ?? ''),
            ];
            $nextEmployeeId = $reviewerAssignment->supervisor_employee_id;
        }

        return $chain;
    }

    /** @param array{employee: Employee, role: ?string, position_name: string}[] $chain */
    private function firstReviewerWithRole(array $chain, string $role): ?Employee
    {
        foreach ($chain as $candidate) {
            if ($candidate['role'] === $role) {
                return $candidate['employee'];
            }
        }

        return null;
    }

    /** @param array{employee: Employee, role: ?string, position_name: string}[] $chain */
    private function firstMainDirector(array $chain): ?Employee
    {
        foreach ($chain as $candidate) {
            if ($candidate['role'] !== 'DIREKSI') {
                continue;
            }

            $positionName = mb_strtolower(trim($candidate['position_name']));
            if (str_contains($positionName, 'direktur utama') || str_contains($positionName, 'direksi utama')) {
                return $candidate['employee'];
            }
        }

        return null;
    }

    private function assignmentAt(Employee $employee, string $asOf): ?Assignment
    {
        return $employee->assignments()
            ->demoOnly()
            ->where('is_primary', true)
            ->whereDate('starts_at', '<=', $asOf)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('ends_at')
                ->orWhereDate('ends_at', '>=', $asOf))
            ->with(['position', 'orgUnit'])
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }
}
