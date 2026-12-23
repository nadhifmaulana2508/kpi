<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Employee;
use App\Models\PerformanceContract;
use Illuminate\Database\Eloquent\Builder;

class ReviewerChainResolver
{
    public function resolve(PerformanceContract $contract): array
    {
        $subject = $contract->employee;
        $asOf = $contract->cycle?->starts_at?->toDateString() ?? now()->toDateString();
        $assignment = $subject ? $this->assignmentAt($subject, $asOf) : null;
        $nextEmployeeId = $assignment?->supervisor_employee_id;
        $slots = ['P1' => null, 'P2' => null];
        $seen = $subject ? [$subject->id => true] : [];

        for ($depth = 0; $nextEmployeeId && $depth < 12; $depth++) {
            if (isset($seen[$nextEmployeeId])) {
                break;
            }
            $seen[$nextEmployeeId] = true;

            $reviewer = Employee::query()
                ->where('demo_only', $subject?->demo_only ?? true)
                ->find($nextEmployeeId);
            if (! $reviewer) {
                break;
            }

            $reviewerAssignment = $this->assignmentAt($reviewer, $asOf);
            if (! $reviewerAssignment) {
                break;
            }

            $role = $reviewer->active ? $reviewerAssignment->position?->access_role : null;
            if ($role && in_array($role, ['DIREKSI', 'KEPALA_DIVISI', 'KEPALA_BIDANG', 'KEPALA_SUB_BIDANG', 'KEPALA_CABANG', 'KORWIL'], true)) {
                if ($slots['P1'] === null) {
                    $slots['P1'] = $reviewer;
                } elseif ($slots['P2'] === null) {
                    $slots['P2'] = $reviewer;
                }
            }

            $nextEmployeeId = $reviewerAssignment->supervisor_employee_id;
            if ($slots['P1'] !== null && $slots['P2'] !== null) {
                break;
            }
        }

        return $slots;
    }

    public function positionNameAt(?Employee $employee, string $asOf): ?string
    {
        return $employee ? $this->assignmentAt($employee, $asOf)?->position?->name : null;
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
            ->with('position')
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }
}
