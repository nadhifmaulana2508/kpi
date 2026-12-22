<?php

namespace Database\Seeders;

use App\Models\KpiDefinition;
use App\Models\Position;
use App\Models\PositionKpiVersion;
use App\Models\PositionKpiVersionItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class StafRemedialKpiSeeder extends Seeder
{
    public function run(): void
    {
        $allowedEnvironment = app()->environment('local')
            || (app()->environment('staging') && (bool) config('demo.data_allowed'));

        if (! $allowedEnvironment) {
            throw new RuntimeException('Paket KPI uji coba Staf Remedial Kantor Pusat hanya boleh dibuat pada local atau UAT terisolasi.');
        }

        $position = Position::query()
            ->where('simpeg_code', '37')
            ->where('demo_only', true)
            ->first();

        if (! $position) {
            $position = Position::query()->create([
                'id' => 'SIMPEG-JAB-37',
                'simpeg_code' => '37',
                'name' => 'Staf Remedial Kantor Pusat',
                'group_name' => 'Staf',
                'access_role' => 'PEGAWAI',
                'demo_only' => true,
            ]);
        }

        $indicators = $this->indicators();
        $weightTotal = array_sum(array_column($indicators, 'weight_percent'));

        if (count($indicators) !== 5 || abs($weightTotal - 100) >= 0.011) {
            throw new RuntimeException('Paket KPI Staf Remedial harus memiliki lima indikator dengan total bobot 100%.');
        }

        $versionId = 'DEMO-POSITION-KPI-VERSION-REMEDIAL-KP-V1';
        $existingVersion = PositionKpiVersion::query()->whereKey($versionId)->first();

        if ($existingVersion) {
            $this->command?->info('Paket KPI uji coba Staf Remedial Kantor Pusat V1 sudah tersedia.');

            return;
        }

        $otherVersion = PositionKpiVersion::query()
            ->where('position_id', $position->id)
            ->where('id', '<>', $versionId)
            ->first();

        if ($otherVersion) {
            throw new RuntimeException('Jabatan ini sudah memiliki versi KPI lain. Gunakan pengaturan indikator untuk membuat versi berikutnya.');
        }

        DB::transaction(function () use ($indicators, $position, $versionId, $weightTotal): void {
            $version = PositionKpiVersion::query()->create([
                'id' => $versionId,
                'position_id' => $position->id,
                'version' => 1,
                'status' => 'ACTIVE',
                'created_by_employee_id' => null,
            ]);
            $assignedWeight = 0.0;

            foreach ($indicators as $index => $indicator) {
                $itemNumber = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                $weight = $index === count($indicators) - 1
                    ? round(1.0 - $assignedWeight, 4)
                    : round($indicator['weight_percent'] / $weightTotal, 4);
                $assignedWeight += $weight;

                $definition = KpiDefinition::query()->create([
                    'id' => 'DEMO-KPI-REMEDIAL-KP-'.$itemNumber.'-V1',
                    'position_id' => $position->id,
                    'code' => $indicator['code'],
                    'version' => 1,
                    'name' => $indicator['name'],
                    'score_type' => 'Q',
                    'definition' => $indicator['definition'],
                    'unit' => '%',
                    'example_target' => $indicator['target'],
                    'weight' => $weight,
                    'source_note' => $indicator['source_note'],
                    'is_quality' => true,
                    'application_note' => $indicator['application_note'],
                    'demo_only' => true,
                    'published' => true,
                ]);

                PositionKpiVersionItem::query()->create([
                    'id' => 'DEMO-POSITION-KPI-ITEM-REMEDIAL-KP-'.$itemNumber.'-V1',
                    'position_kpi_version_id' => $version->id,
                    'kpi_definition_id' => $definition->id,
                    'target' => $indicator['target'],
                    'weight' => $weight,
                    'sort_order' => $index,
                ]);
            }
        });

        $this->command?->info('Paket KPI uji coba Staf Remedial Kantor Pusat V1 aktif dengan bobot 100%.');
    }

    /** @return array<int, array{code: string, name: string, definition: string, target: float, weight_percent: float, source_note: string, application_note: string}> */
    private function indicators(): array
    {
        return [
            [
                'code' => 'REM-KP-01',
                'name' => 'Tindak lanjut kasus kredit bermasalah sesuai rencana',
                'definition' => 'Persentase tindak lanjut kasus kredit bermasalah yang jatuh tempo dan diselesaikan sesuai rencana serta tenggat pada periode penilaian. Rumus: jumlah tindak lanjut selesai sesuai rencana dan tenggat dibagi seluruh tindak lanjut yang jatuh tempo, dikali 100%.',
                'target' => 90,
                'weight_percent' => 30,
                'source_note' => 'Register kasus remedial, rencana tindak lanjut, tanggal jatuh tempo, dan bukti penyelesaian.',
                'application_note' => 'Hitung kasus yang jatuh tempo pada periode penilaian. Perubahan tenggat hanya dihitung jika disetujui dan tercatat sebelum tenggat awal. Jika tidak ada kasus jatuh tempo, lampirkan register nihil untuk pengajuan tidak berlaku.',
            ],
            [
                'code' => 'REM-KP-02',
                'name' => 'Ketepatan waktu laporan monitoring remedial',
                'definition' => 'Persentase laporan monitoring remedial yang lengkap dan disampaikan paling lambat pada tenggat yang ditetapkan. Rumus: jumlah laporan lengkap yang dikirim tepat waktu dibagi seluruh laporan yang wajib disampaikan, dikali 100%.',
                'target' => 100,
                'weight_percent' => 20,
                'source_note' => 'Jadwal pelaporan, arsip laporan, dan cap waktu penerimaan atau pengiriman.',
                'application_note' => 'Laporan revisi setelah tenggat dihitung terlambat kecuali koreksi diminta oleh atasan dan tercatat.',
            ],
            [
                'code' => 'REM-KP-03',
                'name' => 'Kelengkapan berkas penanganan kredit bermasalah',
                'definition' => 'Persentase berkas kasus remedial yang memenuhi seluruh butir checklist dokumen sesuai tahap penanganannya. Rumus: jumlah berkas yang seluruh dokumen wajibnya lengkap dibagi seluruh berkas yang diperiksa pada periode, dikali 100%.',
                'target' => 98,
                'weight_percent' => 20,
                'source_note' => 'Checklist dokumen penanganan, arsip berkas, dan hasil pemeriksaan atasan atau reviewer.',
                'application_note' => 'Dokumen yang belum wajib pada tahap kasus tersebut tidak dimasukkan ke checklist; alasan pengecualian harus tercatat.',
            ],
            [
                'code' => 'REM-KP-04',
                'name' => 'Penyelesaian rekomendasi penanganan remedial',
                'definition' => 'Persentase rekomendasi penanganan atau penyelesaian kredit bermasalah yang jatuh tempo dan ditindaklanjuti sampai status selesai sesuai tenggat. Rumus: rekomendasi jatuh tempo yang selesai tepat waktu dibagi seluruh rekomendasi yang jatuh tempo, dikali 100%.',
                'target' => 90,
                'weight_percent' => 20,
                'source_note' => 'Daftar rekomendasi, pemilik tindak lanjut, tenggat, status penyelesaian, dan bukti tindak lanjut.',
                'application_note' => 'Rekomendasi yang belum jatuh tempo tidak dihitung. Perubahan status harus didukung bukti dan tanggal tindak lanjut.',
            ],
            [
                'code' => 'REM-KP-05',
                'name' => 'Akurasi data portofolio remedial',
                'definition' => 'Persentase catatan portofolio remedial yang diperiksa dan tidak memiliki kesalahan material pada identitas kasus, posisi saldo, status, atau tindak lanjut. Rumus: catatan tanpa kesalahan material dibagi seluruh catatan yang diperiksa, dikali 100%.',
                'target' => 98,
                'weight_percent' => 10,
                'source_note' => 'Register portofolio remedial dan hasil pencocokan dengan dokumen sumber atau konfirmasi unit terkait.',
                'application_note' => 'Gunakan daftar pemeriksaan yang konsisten setiap periode. Kesalahan yang dikoreksi tetap dicatat sebagai temuan pada pemeriksaan periode tersebut.',
            ],
        ];
    }
}
