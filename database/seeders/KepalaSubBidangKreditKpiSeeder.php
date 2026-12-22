<?php

namespace Database\Seeders;

use App\Models\CyclePositionKpiVersion;
use App\Models\KpiCycle;
use App\Models\KpiDefinition;
use App\Models\PerformanceContract;
use App\Models\Position;
use App\Models\PositionKpiVersion;
use App\Models\PositionKpiVersionItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class KepalaSubBidangKreditKpiSeeder extends Seeder
{
    private const POSITION_ID = 'SIMPEG-JAB-90';

    private const SIMPEG_CODE = '90';

    private const VERSION_PREFIX = 'DEMO-POSITION-KPI-VERSION-SIMPEG-JAB-90-BISNIS-V';

    public function run(): void
    {
        $allowedEnvironment = app()->environment('local')
            || (app()->environment('staging') && (bool) config('demo.data_allowed'));

        if (! $allowedEnvironment) {
            throw new RuntimeException('Paket KPI uji coba Kepala Sub Bidang Kredit hanya boleh dibuat pada local atau UAT terisolasi.');
        }

        $indicators = $this->indicators();
        $weightTotal = array_sum(array_column($indicators, 'weight_percent'));

        if (count($indicators) !== 8 || abs($weightTotal - 100) >= 0.011) {
            throw new RuntimeException('Paket KPI Kepala Sub Bidang Kredit harus memiliki delapan indikator dengan total bobot 100%.');
        }

        DB::transaction(function () use ($indicators, $weightTotal): void {
            $position = Position::query()->firstOrCreate(
                ['simpeg_code' => self::SIMPEG_CODE],
                [
                    'id' => self::POSITION_ID,
                    'name' => 'Kepala Sub Bidang Kredit',
                    'group_name' => 'PS',
                    'access_role' => 'KEPALA_SUB_BIDANG',
                    'demo_only' => true,
                ],
            );

            if (! $position->demo_only) {
                throw new RuntimeException('Paket uji coba tidak boleh mengubah jabatan produksi.');
            }

            $existingBusinessVersion = PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->where('id', 'like', self::VERSION_PREFIX.'%')
                ->orderByDesc('version')
                ->first();

            if ($existingBusinessVersion) {
                if ($existingBusinessVersion->status === 'ACTIVE') {
                    $this->snapshotOpenCycles($position, $existingBusinessVersion);
                }

                return;
            }

            $definitions = [];
            foreach ($indicators as $index => $indicator) {
                $itemNumber = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                $definition = KpiDefinition::query()->updateOrCreate(
                    ['id' => 'DEMO-KPI-SIMPEG-JAB-90-BISNIS-'.$itemNumber.'-V1'],
                    [
                        'position_id' => $position->id,
                        'code' => $indicator['code'],
                        'version' => 1,
                        'name' => $indicator['name'],
                        'score_type' => $indicator['score_type'],
                        'definition' => $indicator['definition'],
                        'unit' => $indicator['unit'],
                        'example_target' => $indicator['target'],
                        'weight' => round($indicator['weight_percent'] / $weightTotal, 4),
                        'source_note' => $indicator['source_note'],
                        'is_quality' => $indicator['score_type'] === 'Q',
                        'application_note' => $indicator['application_note'],
                        'demo_only' => true,
                        'published' => true,
                    ],
                );

                $definitions[] = $definition;
            }

            $versionNumber = (int) PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->max('version') + 1;

            PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->where('status', 'ACTIVE')
                ->update(['status' => 'ARCHIVED']);

            $version = PositionKpiVersion::query()->create([
                'id' => self::VERSION_PREFIX.$versionNumber,
                'position_id' => $position->id,
                'version' => $versionNumber,
                'status' => 'ACTIVE',
                'created_by_employee_id' => null,
            ]);

            $assignedWeight = 0.0;
            foreach ($definitions as $index => $definition) {
                $indicator = $indicators[$index];
                $weight = $index === count($definitions) - 1
                    ? round(1.0 - $assignedWeight, 4)
                    : round($indicator['weight_percent'] / $weightTotal, 4);
                $assignedWeight += $weight;
                $itemNumber = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);

                PositionKpiVersionItem::query()->create([
                    'id' => 'DEMO-POSITION-KPI-ITEM-SIMPEG-JAB-90-BISNIS-'.$itemNumber.'-V'.$versionNumber,
                    'position_kpi_version_id' => $version->id,
                    'kpi_definition_id' => $definition->id,
                    'target' => $indicator['target'],
                    'weight' => $weight,
                    'sort_order' => $index,
                ]);
            }

            $position->kpiDefinitions()
                ->where('demo_only', true)
                ->whereNotIn('id', array_map(fn (KpiDefinition $definition): string => $definition->id, $definitions))
                ->update(['published' => false]);

            $this->snapshotOpenCycles($position, $version);
        });

        $this->command?->info('Paket KPI bisnis Kepala Sub Bidang Kredit aktif dengan delapan indikator dan bobot 100%.');
    }

    private function snapshotOpenCycles(Position $position, PositionKpiVersion $version): void
    {
        KpiCycle::query()
            ->where('demo_only', true)
            ->where('status', 'OPEN')
            ->orderBy('starts_at')
            ->get()
            ->each(function (KpiCycle $cycle) use ($position, $version): void {
                $hasContract = PerformanceContract::query()
                    ->where('cycle_id', $cycle->id)
                    ->where('position_id', $position->id)
                    ->exists();

                if ($hasContract) {
                    return;
                }

                $cycleVersion = CyclePositionKpiVersion::query()
                    ->where('cycle_id', $cycle->id)
                    ->where('position_id', $position->id)
                    ->first();

                if ($cycleVersion) {
                    $cycleVersion->update(['position_kpi_version_id' => $version->id]);

                    return;
                }

                CyclePositionKpiVersion::query()->create([
                    'id' => 'DEMO-CYCLE-POSITION-KPI-'.Str::uuid(),
                    'cycle_id' => $cycle->id,
                    'position_id' => $position->id,
                    'position_kpi_version_id' => $version->id,
                ]);
            });
    }

    /** @return array<int, array{code: string, name: string, score_type: string, unit: string, target: float, weight_percent: float, definition: string, source_note: string, application_note: string}> */
    private function indicators(): array
    {
        return [
            [
                'code' => 'KSBK-KRD-01',
                'name' => 'Pencapaian Target Kredit Tim AO (Konsolidasi)',
                'score_type' => 'A',
                'unit' => 'Rp',
                'target' => 4_950_000_000,
                'weight_percent' => 35,
                'definition' => 'Akumulasi realisasi target kredit seluruh Account Officer dalam konsolidasi Sub Bidang Kredit selama periode penilaian.',
                'source_note' => 'Rekap target dan realisasi kredit konsolidasi tim Account Officer.',
                'application_note' => 'Area kinerja: Kuantitas Target Bisnis Tim (bobot area 45%). Input realisasi dalam rupiah.',
            ],
            [
                'code' => 'KSBK-KRD-02',
                'name' => 'Total Akuisisi Debitur Baru Tim AO (NOA)',
                'score_type' => 'A',
                'unit' => 'NOA',
                'target' => 45,
                'weight_percent' => 10,
                'definition' => 'Jumlah debitur baru yang diakuisisi seluruh Account Officer pada Sub Bidang Kredit selama periode penilaian.',
                'source_note' => 'Rekap akuisisi debitur baru tim Account Officer.',
                'application_note' => 'Area kinerja: Kuantitas Target Bisnis Tim (bobot area 45%). Hitung debitur baru unik sesuai rekap uji coba.',
            ],
            [
                'code' => 'KSBK-KRD-03',
                'name' => 'Rasio Repayment Rate (RR) Konsolidasi Tim',
                'score_type' => 'Q',
                'unit' => '%',
                'target' => 80,
                'weight_percent' => 15,
                'definition' => 'Rasio Repayment Rate konsolidasi untuk portofolio kredit yang dikelola tim Account Officer.',
                'source_note' => 'Rekap Repayment Rate konsolidasi portofolio tim Account Officer.',
                'application_note' => 'Area kinerja: Kualitas Portofolio Tim (bobot area 35%). Ketentuan penalti usulan: realisasi di bawah 60% mendapat skor 0; aturan khusus menunggu API perhitungan.',
            ],
            [
                'code' => 'KSBK-KRD-04',
                'name' => 'Rasio MOB 6 Konsolidasi Tim AO',
                'score_type' => 'L',
                'unit' => '%',
                'target' => 3,
                'weight_percent' => 10,
                'definition' => 'Rasio MOB 6 konsolidasi pada portofolio kredit yang dikelola tim Account Officer.',
                'source_note' => 'Rekap rasio MOB 6 konsolidasi tim Account Officer.',
                'application_note' => 'Area kinerja: Kualitas Portofolio Tim (bobot area 35%). Ketentuan penalti usulan: realisasi di atas 3% mendapat skor 0; aturan khusus menunggu API perhitungan.',
            ],
            [
                'code' => 'KSBK-KRD-05',
                'name' => 'Rasio NPL Konsolidasi Unit Kredit',
                'score_type' => 'L',
                'unit' => '%',
                'target' => 5,
                'weight_percent' => 10,
                'definition' => 'Rasio NPL konsolidasi untuk portofolio Unit Kredit pada periode penilaian.',
                'source_note' => 'Rekap NPL konsolidasi Unit Kredit.',
                'application_note' => 'Area kinerja: Kualitas Portofolio Tim (bobot area 35%). Ketentuan penalti usulan: realisasi di atas 5% mendapat skor 0; aturan khusus menunggu API perhitungan.',
            ],
            [
                'code' => 'KSBK-KRD-06',
                'name' => 'Rasio Produktivitas Tim (% AO Capai Target)',
                'score_type' => 'Q',
                'unit' => '%',
                'target' => 80,
                'weight_percent' => 10,
                'definition' => 'Persentase Account Officer dalam tim yang mencapai target KPI periode penilaian.',
                'source_note' => 'Rekap pencapaian KPI masing-masing Account Officer.',
                'application_note' => 'Area kinerja: Pembinaan Tim & Supervisi (bobot area 20%).',
            ],
            [
                'code' => 'KSBK-KRD-07',
                'name' => 'Ketepatan SLA Review & Komite Kredit',
                'score_type' => 'Q',
                'unit' => '%',
                'target' => 90,
                'weight_percent' => 5,
                'definition' => 'Persentase review dan proses Komite Kredit yang diselesaikan sesuai SLA pada periode penilaian.',
                'source_note' => 'Rekap waktu proses review dan Komite Kredit.',
                'application_note' => 'Area kinerja: Pembinaan Tim & Supervisi (bobot area 20%).',
            ],
            [
                'code' => 'KSBK-KRD-08',
                'name' => 'Kepatuhan Supervisi, OTS & Monitoring Tim',
                'score_type' => 'Q',
                'unit' => '%',
                'target' => 95,
                'weight_percent' => 5,
                'definition' => 'Persentase kewajiban supervisi, OTS, dan monitoring tim yang dilaksanakan serta tercatat selama periode penilaian.',
                'source_note' => 'Checklist supervisi, OTS, dan monitoring tim Account Officer.',
                'application_note' => 'Area kinerja: Pembinaan Tim & Supervisi (bobot area 20%).',
            ],
        ];
    }
}
