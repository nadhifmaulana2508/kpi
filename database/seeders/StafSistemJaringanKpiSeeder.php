<?php

namespace Database\Seeders;

use App\Models\KpiDefinition;
use App\Models\Position;
use App\Models\PositionKpiVersion;
use App\Models\PositionKpiVersionItem;
use App\Services\StafSistemJaringanKpiCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class StafSistemJaringanKpiSeeder extends Seeder
{
    public function run(): void
    {
        $allowedEnvironment = app()->environment('local')
            || (app()->environment('staging') && (bool) config('demo.data_allowed'));

        if (! $allowedEnvironment) {
            throw new RuntimeException('Paket KPI uji coba Staf Sistem dan Jaringan TI hanya boleh dibuat pada local atau UAT terisolasi.');
        }

        $indicators = app(StafSistemJaringanKpiCatalog::class)->indicators();
        $weightTotal = array_sum(array_column($indicators, 'weight'));

        if (count($indicators) !== 6 || abs($weightTotal - 1.0) >= 0.0001) {
            throw new RuntimeException('Paket KPI Staf Sistem dan Jaringan TI harus memiliki enam indikator dengan total bobot 100%.');
        }

        DB::transaction(function () use ($indicators, $weightTotal): void {
            $position = Position::query()
                ->where('simpeg_code', '34')
                ->where('demo_only', true)
                ->first();

            if (! $position) {
                $position = Position::query()->create([
                    'id' => 'SIMPEG-JAB-34',
                    'simpeg_code' => '34',
                    'name' => 'Staf Sistem dan Jaringan TI',
                    'group_name' => 'Staf',
                    'access_role' => 'PEGAWAI',
                    'demo_only' => true,
                ]);
            }

            $activeVersion = PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->where('status', 'ACTIVE')
                ->orderByDesc('version')
                ->first();

            if ($activeVersion) {
                return;
            }

            $positionKey = Str::upper(Str::slug($position->id));
            $definitions = [];

            foreach ($indicators as $index => $indicator) {
                $number = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                $definition = KpiDefinition::query()->updateOrCreate(
                    ['id' => 'DEMO-KPI-POSITION-'.$positionKey.'-'.$number.'-V1'],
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

                if ($definition->position_id !== $position->id) {
                    throw new RuntimeException('Definisi KPI Staf Sistem dan Jaringan TI terhubung ke jabatan yang berbeda.');
                }

                $definitions[] = $definition;
            }

            $proposalPrefix = 'DEMO-POSITION-KPI-PROPOSAL-'.$positionKey.'-V';
            $proposalVersion = PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->where('status', 'DRAFT')
                ->where('id', 'like', $proposalPrefix.'%')
                ->orderByDesc('version')
                ->first();
            $versionNumber = $proposalVersion?->version
                ?? ((int) PositionKpiVersion::query()->where('position_id', $position->id)->max('version') + 1);
            $version = $proposalVersion ?? PositionKpiVersion::query()->create([
                'id' => 'DEMO-POSITION-KPI-VERSION-'.$positionKey.'-V'.$versionNumber,
                'position_id' => $position->id,
                'version' => $versionNumber,
                'status' => 'ACTIVE',
                'created_by_employee_id' => null,
            ]);
            $version->items()->delete();
            $version->update(['status' => 'ACTIVE', 'created_by_employee_id' => null]);

            $assignedWeight = 0.0;
            foreach ($definitions as $index => $definition) {
                $number = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                $weight = $index === count($definitions) - 1
                    ? round(1.0 - $assignedWeight, 4)
                    : round((float) $indicators[$index]['weight'] / $weightTotal, 4);
                $assignedWeight += $weight;

                PositionKpiVersionItem::query()->create([
                    'id' => 'DEMO-POSITION-KPI-ITEM-'.$positionKey.'-'.$number.'-V'.$versionNumber,
                    'position_kpi_version_id' => $version->id,
                    'kpi_definition_id' => $definition->id,
                    'target' => $indicators[$index]['target'],
                    'weight' => $weight,
                    'sort_order' => $index,
                ]);
            }

            KpiDefinition::query()
                ->where('position_id', $position->id)
                ->whereNotIn('id', collect($definitions)->pluck('id'))
                ->update(['published' => false]);
        });

        $this->command?->info('Paket KPI uji coba Staf Sistem dan Jaringan TI V1 aktif dengan bobot 100%.');
    }
}
