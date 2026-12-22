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

class AOKreditKpiSeeder extends Seeder
{
    private const POSITION_ID = 'SIMPEG-JAB-91';

    private const SIMPEG_CODE = '91';

    private const VERSION_PREFIX = 'DEMO-POSITION-KPI-VERSION-SIMPEG-JAB-91-AO-KREDIT-V';

    public function run(): void
    {
        $allowedEnvironment = app()->environment('local')
            || (app()->environment('staging') && (bool) config('demo.data_allowed'));

        if (! $allowedEnvironment) {
            throw new RuntimeException('Paket KPI uji coba AO Kredit hanya boleh dibuat pada local atau UAT terisolasi.');
        }

        $indicators = $this->indicators();
        $weightTotal = array_sum(array_column($indicators, 'weight_percent'));

        if (count($indicators) !== 7 || abs($weightTotal - 100) >= 0.011) {
            throw new RuntimeException('Paket KPI AO Kredit harus memiliki tujuh indikator dengan total bobot 100%.');
        }

        DB::transaction(function () use ($indicators, $weightTotal): void {
            $position = Position::query()->firstOrCreate(
                ['simpeg_code' => self::SIMPEG_CODE],
                [
                    'id' => self::POSITION_ID,
                    'name' => 'AO Kredit',
                    'group_name' => 'Staf',
                    'access_role' => 'PEGAWAI',
                    'demo_only' => true,
                ],
            );

            if (! $position->demo_only) {
                throw new RuntimeException('Paket uji coba tidak boleh mengubah jabatan produksi.');
            }

            $businessVersion = PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->where('id', 'like', self::VERSION_PREFIX.'%')
                ->orderByDesc('version')
                ->first();

            if ($businessVersion) {
                if ($businessVersion->status === 'ACTIVE') {
                    $this->snapshotOpenCycles($position, $businessVersion);
                }

                return;
            }

            $existingVersion = PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->whereIn('status', ['ACTIVE', 'DRAFT'])
                ->orderByDesc('version')
                ->first();

            if ($existingVersion) {
                return;
            }

            $definitions = [];
            foreach ($indicators as $index => $indicator) {
                $itemNumber = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                $definitions[] = KpiDefinition::query()->updateOrCreate(
                    ['id' => 'DEMO-KPI-SIMPEG-JAB-91-AO-KREDIT-'.$itemNumber.'-V1'],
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
            }

            $versionNumber = (int) PositionKpiVersion::query()
                ->where('position_id', $position->id)
                ->max('version') + 1;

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

                PositionKpiVersionItem::query()->create([
                    'id' => 'DEMO-POSITION-KPI-ITEM-SIMPEG-JAB-91-AO-KREDIT-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT).'-V'.$versionNumber,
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

        $this->command?->info('Paket KPI AO Kredit aktif dengan tujuh indikator dan bobot 100%.');
    }

    private function snapshotOpenCycles(Position $position, PositionKpiVersion $version): void
    {
        KpiCycle::query()
            ->where('demo_only', true)
            ->where('status', 'OPEN')
            ->orderBy('starts_at')
            ->get()
            ->each(function (KpiCycle $cycle) use ($position, $version): void {
                if (PerformanceContract::query()
                    ->where('cycle_id', $cycle->id)
                    ->where('position_id', $position->id)
                    ->exists()) {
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
                'code' => 'AO-KRD-01',
                'name' => 'Pencapaian Target Kredit',
                'score_type' => 'A',
                'unit' => 'Rp',
                'target' => 1_050_000_000,
                'weight_percent' => 40,
                'definition' => 'Definisi target: Target pencairan Rp 350 jt/bln | Rp 1,05 M/TW | Rp 4,2 M/thn'.PHP_EOL.'Cara mengukur & formula: Total pencapaian target realisasi kredit sesuai periode terpilih. Plafon maks 120% x bobot.',
                'source_note' => '',
                'application_note' => 'Area kinerja: Kuantitas Target Bisnis (bobot area 50%).',
            ],
            [
                'code' => 'AO-KRD-02',
                'name' => 'Jumlah Debitur Baru (New Customer Acquired)',
                'score_type' => 'A',
                'unit' => 'NOA',
                'target' => 9,
                'weight_percent' => 10,
                'definition' => 'Definisi target: Minimal debitur baru 3 NOA/bln | 9 NOA/TW | 36 NOA/thn'.PHP_EOL.'Cara mengukur & formula: Akumulasi CIF baru yang berhasil mencairkan kredit sesuai periode terpilih.',
                'source_note' => '',
                'application_note' => 'Area kinerja: Kuantitas Target Bisnis (bobot area 50%).',
            ],
            [
                'code' => 'AO-KRD-03',
                'name' => 'Rasio Repayment Rate (RR)',
                'score_type' => 'Q',
                'unit' => '%',
                'target' => 80,
                'weight_percent' => 20,
                'definition' => 'Definisi target: Repayment Rate (RR) minimal 80%; risk appetite minimal 60%'.PHP_EOL.'Cara mengukur & formula: (Total nominal kredit lancar AO ÷ Total portofolio). Di bawah 60% skor otomatis 0.',
                'source_note' => '',
                'application_note' => 'Area kinerja: Kualitas Portofolio (bobot area 40%). Ketentuan penalti: < 60% (Skor 0).',
            ],
            [
                'code' => 'AO-KRD-04',
                'name' => 'Rasio MOB 6 (Month on Book 6)',
                'score_type' => 'L',
                'unit' => '%',
                'target' => 3,
                'weight_percent' => 10,
                'definition' => 'Definisi target: Rasio MOB 6 maksimal 3,00% (Lower is better)'.PHP_EOL.'Cara mengukur & formula: (Nominal outstanding debitur Kol 2-5 usia 6 bln ÷ Pencairan bulan vintage) × 100%.',
                'source_note' => '',
                'application_note' => 'Area kinerja: Kualitas Portofolio (bobot area 40%). Ketentuan penalti: > 3,00% (Skor 0).',
            ],
            [
                'code' => 'AO-KRD-05',
                'name' => 'Rasio NPL (Non-Performing Loan)',
                'score_type' => 'L',
                'unit' => '%',
                'target' => 5,
                'weight_percent' => 10,
                'definition' => 'Definisi target: NPL Posisi Kol 3, 4, 5 maksimal ≤ 5,00% (Lower is better)'.PHP_EOL.'Cara mengukur & formula: (Total nominal kredit macet AO ÷ Total portofolio). Jika realisasi NPL > 5% skor 0.',
                'source_note' => '',
                'application_note' => 'Area kinerja: Kualitas Portofolio (bobot area 40%). Ketentuan penalti: > 5,00% (Skor 0).',
            ],
            [
                'code' => 'AO-KRD-06',
                'name' => 'Kecepatan & Akurasi Analisis Kredit (SLA)',
                'score_type' => 'Q',
                'unit' => '%',
                'target' => 90,
                'weight_percent' => 5,
                'definition' => 'Definisi target: Minimal 90% berkas sesuai SLA (maks 3 hari kerja sejak lengkap hingga komite)'.PHP_EOL.'Cara mengukur & formula: Ketepatan waktu penyusunan nota analisa kredit sesuai SOP pada periode terpilih.',
                'source_note' => '',
                'application_note' => 'Area kinerja: Proses Kerja & Kepatuhan (bobot area 10%).',
            ],
            [
                'code' => 'AO-KRD-07',
                'name' => 'Kepatuhan Monitoring & Pelaporan Pasca Cair',
                'score_type' => 'Q',
                'unit' => '%',
                'target' => 90,
                'weight_percent' => 5,
                'definition' => 'Definisi target: Minimal 90% kepatuhan monitoring & pelaporan (maks 20 hari kerja sejak realisasi)'.PHP_EOL.'Cara mengukur & formula: Kepatuhan kunjungan dan laporan monitoring pasca realisasi kredit pada periode terpilih.',
                'source_note' => '',
                'application_note' => 'Area kinerja: Proses Kerja & Kepatuhan (bobot area 10%).',
            ],
        ];
    }
}
