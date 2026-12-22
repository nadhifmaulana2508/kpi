<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\EmployeeRoleGrant;
use App\Models\KpiDefinition;
use App\Models\OrgUnit;
use App\Models\Position;
use App\Services\AccessRoleResolver;
use App\Services\StafSistemJaringanKpiCatalog;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoRoleGrantSeeder extends Seeder
{
    public function run(): void
    {
        $allowedEnvironment = app()->environment('local')
            || (app()->environment('staging') && (bool) config('demo.data_allowed'));

        if (! $allowedEnvironment) {
            throw new RuntimeException('Role demo hanya boleh diatur pada local atau UAT terisolasi.');
        }

        $admin = Employee::query()
            ->whereKey('DEMO-SDM-001')
            ->where('demo_only', true)
            ->where('active', true)
            ->firstOrFail();
        $adminAssignment = $admin->activeAssignment()->demoOnly()->firstOrFail();
        $adminPosition = Position::query()->updateOrCreate(
            ['id' => 'DEMO-POS-ADMIN-KPI'],
            [
                'name' => 'Admin - SDM',
                'group_name' => 'Admin KPI',
                'access_role' => 'ADMIN_KPI',
                'demo_only' => true,
            ],
        );
        $admin->display_name = 'Admin - SDM';
        $admin->save();
        $adminAssignment->position_id = $adminPosition->id;
        $adminAssignment->save();
        EmployeeRoleGrant::query()->updateOrCreate(
            ['employee_id' => $admin->id, 'access_role' => AccessRoleResolver::ROLE_ADMIN_MONITORING],
            [
                'id' => 'DEMO-ROLE-GRANT-SDM-001-MONITORING',
                'active' => true,
                'demo_only' => true,
                'starts_at' => now()->startOfYear()->toDateString(),
                'ends_at' => null,
                'reason' => 'Akses Monitoring Penilaian diberikan khusus melalui RBAC demo.',
                'granted_by_employee_id' => $admin->id,
            ],
        );
        Position::query()
            ->whereKey('DEMO-POS-SDM')
            ->where('demo_only', true)
            ->whereDoesntHave('assignments')
            ->delete();

        $employee = Employee::query()
            ->whereKey('DEMO-STAF-PUSAT-001')
            ->where('demo_only', true)
            ->where('active', true)
            ->firstOrFail();
        $assignment = $employee->activeAssignment()->demoOnly()->with('position')->firstOrFail();

        if ($assignment->position->access_role !== 'PEGAWAI') {
            throw new RuntimeException('Identitas demo pusat harus tetap memiliki role utama Staf/PEGAWAI.');
        }

        $position = Position::query()->updateOrCreate(
            ['id' => 'DEMO-POS-STAF-PUSAT-OPS'],
            [
                'name' => 'Staf Sistem dan Jaringan TI',
                'group_name' => 'Pusat',
                'access_role' => 'PEGAWAI',
                'demo_only' => true,
            ],
        );

        $division = OrgUnit::query()
            ->whereKey('DEMO-ORG-DIV-01')
            ->where('demo_only', true)
            ->where('type', 'DIVISION')
            ->firstOrFail();
        $division->name = 'Divisi Operasional';
        $division->save();

        $employee->display_name = 'Staf Sistem dan Jaringan TI Demo 001';
        $employee->save();

        OrgUnit::query()->whereKey('DEMO-ORG-BID-01')->update(['name' => 'Bidang Operasional Demo']);
        OrgUnit::query()->whereKey('DEMO-ORG-SUB-01')->update(['name' => 'Sub Bidang Operasional Demo']);

        $assignment->position_id = $position->id;
        $assignment->org_unit_id = $division->id;
        $assignment->supervisor_employee_id = 'DEMO-KADIV-001';
        $assignment->save();

        foreach (app(StafSistemJaringanKpiCatalog::class)->indicators() as $index => $indicator) {
            $number = $index + 1;
            $code = sprintf('DEMO-KPI-STAF-PUSAT-OPS-%02d', $number);
            KpiDefinition::query()->updateOrCreate(
                ['id' => $code],
                [
                    'position_id' => $position->id,
                    'code' => $indicator['code'],
                    'version' => 1,
                    'name' => $indicator['name'],
                    'score_type' => $indicator['score_type'],
                    'definition' => $indicator['definition'],
                    'unit' => $indicator['unit'],
                    'example_target' => $indicator['target'],
                    'weight' => $indicator['weight'],
                    'source_note' => $indicator['source_note'],
                    'is_quality' => $indicator['quality_flag'],
                    'application_note' => $indicator['application_note'],
                    'demo_only' => true,
                    'published' => true,
                ],
            );
        }

        EmployeeRoleGrant::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'access_role' => 'ADMIN_KPI'],
            [
                'id' => 'DEMO-ROLE-GRANT-STAF-PUSAT-001-ADMIN',
                'active' => true,
                'demo_only' => true,
                'starts_at' => now()->startOfYear()->toDateString(),
                'ends_at' => null,
                'reason' => 'Akses Admin KPI tambahan untuk simulasi dual role Staf Pusat Operasional.',
                'granted_by_employee_id' => $admin->id,
            ],
        );
    }
}
