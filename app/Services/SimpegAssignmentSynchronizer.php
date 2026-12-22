<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Employee;
use App\Models\OrgUnit;
use App\Models\Position;
use Illuminate\Support\Collection;

class SimpegAssignmentSynchronizer
{
    /** @param array<string, array<string, mixed>> $hierarchiesByDate */
    public function synchronize(Employee $subject, array $hierarchiesByDate): void
    {
        $snapshots = $this->normalizeSnapshots($subject, $hierarchiesByDate);
        $allRows = collect($snapshots)
            ->flatMap(fn (array $snapshot): array => $snapshot['rows'])
            ->unique(fn (array $row): string => (string) $row['id_jab'])
            ->values();

        $positions = Position::query()
            ->whereIn('simpeg_code', $allRows->pluck('kode_jabatan')->unique())
            ->get()
            ->keyBy('simpeg_code');
        foreach ($allRows as $row) {
            if (! $positions->has((string) $row['kode_jabatan'])) {
                throw new SimpegApiException(502, 'SIMPEG_POSITION_MISSING', 'Jabatan penempatan belum tersedia pada master jabatan SIMPEG.');
            }
        }

        $offices = $allRows
            ->map(fn (array $row): array => $this->office($row))
            ->unique('kode_kantor_detail')
            ->values();
        $units = $this->synchronizeOffices($offices, $snapshots);
        $employeeIds = $allRows->pluck('id_peg')->unique()->values();
        $employees = $this->synchronizeEmployees($subject, $allRows);

        Assignment::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('demo_only', true)
            ->where('is_primary', true)
            ->where('id', 'not like', 'SIMPEG-ASG-%')
            ->update(['is_primary' => false]);

        foreach ($snapshots as $snapshot) {
            $regionalOfficeCode = collect($snapshot['rows'])
                ->first(fn (array $row): bool => strtoupper(trim((string) ($row['level_kantor'] ?? ''))) === 'KW');
            $regionalUnitId = $regionalOfficeCode
                ? ($units[(string) $this->office($regionalOfficeCode)['kode_kantor_detail']] ?? null)
                : null;

            foreach ($snapshot['rows'] as $index => $row) {
                $office = $this->office($row);
                $position = $positions->get((string) $row['kode_jabatan']);
                $employee = $employees->get((string) $row['id_peg']);
                $unitId = $units[$office['kode_kantor_detail']] ?? null;
                $nextRow = $snapshot['rows'][$index + 1] ?? null;
                $supervisorId = trim((string) ($row['atasan_id_peg'] ?? ''));
                if ($supervisorId === '' && is_array($nextRow)) {
                    $supervisorId = (string) $nextRow['id_peg'];
                }
                if (! $employees->has($supervisorId)) {
                    $supervisorId = '';
                }

                $assignment = Assignment::query()->firstOrNew([
                    'id' => $this->assignmentId((string) $row['id_jab']),
                ]);
                $assignment->fill([
                    'employee_id' => $employee->id,
                    'position_id' => $position->id,
                    'org_unit_id' => $unitId,
                    'supervisor_employee_id' => $supervisorId !== '' ? $supervisorId : null,
                    'korwil_unit_id' => $position->access_role === 'KORWIL'
                        ? $unitId
                        : (in_array(strtoupper(trim((string) ($row['level_kantor'] ?? ''))), ['KC', 'KK'], true) ? $regionalUnitId : null),
                    'starts_at' => $row['tmt_jabatan'],
                    'ends_at' => $this->endDate($row['sampai_tgl'] ?? null),
                    'is_primary' => true,
                    'demo_only' => true,
                ])->save();
            }
        }
    }

    /** @param array<string, array<string, mixed>> $hierarchiesByDate @return array<int, array{as_of: string, rows: array<int, array<string, mixed>>}> */
    private function normalizeSnapshots(Employee $subject, array $hierarchiesByDate): array
    {
        if ($hierarchiesByDate === []) {
            throw new SimpegApiException(502, 'SIMPEG_HIERARCHY_EMPTY', 'Hirarki SIMPEG belum tersedia untuk periode KPI.');
        }

        $snapshots = [];
        foreach ($hierarchiesByDate as $asOf => $hierarchy) {
            $placement = data_get($hierarchy, 'pegawai.penempatan_efektif');
            $managers = $hierarchy['rantai_atasan'] ?? null;
            if (! is_array($placement) || ! is_array($managers) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $asOf)) {
                throw new SimpegApiException(502, 'SIMPEG_HIERARCHY_INVALID', 'Data penempatan SIMPEG belum lengkap untuk periode KPI.');
            }

            $rows = [$placement, ...$managers];
            foreach ($rows as $row) {
                if (
                    ! is_array($row)
                    || trim((string) ($row['id_peg'] ?? '')) === ''
                    || trim((string) ($row['id_jab'] ?? '')) === ''
                    || trim((string) ($row['kode_jabatan'] ?? '')) === ''
                    || trim((string) ($row['tmt_jabatan'] ?? '')) === ''
                    || trim((string) ($row['kode_kantor_detail'] ?? $row['kode_unit'] ?? '')) === ''
                ) {
                    throw new SimpegApiException(502, 'SIMPEG_ASSIGNMENT_INVALID', 'Data penempatan atau hirarki SIMPEG belum lengkap.');
                }
            }

            if ((string) $placement['id_peg'] !== $subject->id) {
                throw new SimpegApiException(502, 'SIMPEG_SUBJECT_MISMATCH', 'Penempatan SIMPEG tidak cocok dengan pegawai yang sedang login.');
            }

            $snapshots[] = ['as_of' => (string) $asOf, 'rows' => $rows];
        }

        return $snapshots;
    }

    /** @param Collection<int, array<string, mixed>> $rows @return Collection<string, Employee> */
    private function synchronizeEmployees(Employee $subject, Collection $rows): Collection
    {
        $employees = collect();
        foreach ($rows->unique('id_peg') as $row) {
            $employeeId = trim((string) $row['id_peg']);
            $status = trim((string) ($row['status_aktif_saat_ini'] ?? ''));
            $employee = $employeeId === $subject->id
                ? $subject
                : Employee::query()->firstOrCreate(
                    ['id' => $employeeId],
                    [
                        'display_name' => trim((string) ($row['nama'] ?? '')) ?: $employeeId,
                        'demo_only' => true,
                        'active' => $status === '' || $status === '1',
                    ],
                );

            if ($employee->exists && ! $employee->demo_only) {
                throw new SimpegApiException(409, 'SIMPEG_EMPLOYEE_SCOPE_CONFLICT', 'Identitas pegawai SIMPEG bertabrakan dengan data pegawai non-demo di Tera.');
            }

            if ($employeeId !== $subject->id) {
                $employee->display_name = trim((string) ($row['nama'] ?? '')) ?: $employee->display_name;
            }

            if ($status !== '') {
                $employee->active = $status === '1';
            }
            $employee->save();
            $employees->put($employeeId, $employee);
        }

        return $employees;
    }

    /** @param Collection<int, array<string, string>> $offices @param array<int, array{as_of: string, rows: array<int, array<string, mixed>>}> $snapshots @return array<string, string> */
    private function synchronizeOffices(Collection $offices, array $snapshots): array
    {
        $unitIds = [];
        foreach ($offices as $office) {
            $unitCode = $this->officeUnitCode($office['kode_kantor_detail']);
            $attributes = [
                'name' => $office['nama_kantor'],
                'type' => $this->officeType($office['level_kantor']),
                'parent_id' => null,
                'demo_only' => true,
            ];
            $unit = OrgUnit::query()->firstOrCreate(
                ['code' => $unitCode],
                ['id' => $unitCode, ...$attributes],
            );
            $unit->fill($attributes)->save();
            $unitIds[$office['kode_kantor_detail']] = $unit->id;
        }

        $parentCodes = [];
        foreach ($snapshots as $snapshot) {
            $officeRows = collect($snapshot['rows'])
                ->map(fn (array $row): array => $this->office($row));
            $headquartersCode = $officeRows->first(fn (array $office): bool => $office['level_kantor'] === 'KP')['kode_kantor_detail'] ?? null;
            $regionalCode = $officeRows->first(fn (array $office): bool => $office['level_kantor'] === 'KW')['kode_kantor_detail'] ?? null;
            $branchCode = $officeRows->first(fn (array $office): bool => $office['level_kantor'] === 'KC')['kode_kantor_detail'] ?? null;

            foreach ($officeRows as $office) {
                $level = $office['level_kantor'];
                $parentCode = match ($level) {
                    'KW' => $headquartersCode,
                    'KC' => $regionalCode,
                    'KK' => $branchCode,
                    default => null,
                };
                if ($parentCode !== null) {
                    $parentCodes[$office['kode_kantor_detail']] = $parentCode;
                }
            }
        }

        foreach ($parentCodes as $officeCode => $parentCode) {
            $unit = OrgUnit::query()->whereKey($unitIds[$officeCode])->first();
            $parentId = $unitIds[$parentCode] ?? null;
            if ($unit && $unit->parent_id !== $parentId) {
                $unit->parent_id = $parentId;
                $unit->save();
            }
        }

        return $unitIds;
    }

    /** @param array<string, mixed> $row @return array<string, string> */
    private function office(array $row): array
    {
        $officeCode = trim((string) ($row['kode_kantor_detail'] ?? $row['kode_unit'] ?? ''));
        $level = strtoupper(trim((string) ($row['level_kantor'] ?? '')));

        return [
            'kode_kantor_detail' => $officeCode,
            'nama_kantor' => trim((string) ($row['nama_kantor'] ?? $row['nama_unit'] ?? '')) ?: $officeCode,
            'level_kantor' => $level,
        ];
    }

    private function officeUnitCode(string $officeCode): string
    {
        return 'SIMPEG-UNIT-'.$officeCode;
    }

    private function officeType(string $level): string
    {
        return match (strtoupper($level)) {
            'KP' => 'HEADQUARTERS',
            'KW' => 'REGION',
            'KC' => 'BRANCH',
            'KK' => 'CASH_OFFICE',
            default => 'UNIT',
        };
    }

    private function assignmentId(string $assignmentId): string
    {
        return 'SIMPEG-ASG-'.hash('sha256', $assignmentId);
    }

    private function endDate(mixed $endDate): ?string
    {
        $date = trim((string) ($endDate ?? ''));

        return $date === '' || $date === '0000-00-00' ? null : $date;
    }
}
