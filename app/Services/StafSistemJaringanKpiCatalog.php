<?php

namespace App\Services;

class StafSistemJaringanKpiCatalog
{
    /**
     * @return array<int, array{
     *     code: string,
     *     name: string,
     *     score_type: string,
     *     definition: string,
     *     unit: string,
     *     target: float,
     *     weight: float,
     *     source_note: string,
     *     quality_flag: bool,
     *     application_note: string
     * }>
     */
    public function indicators(): array
    {
        $applicationNote = 'Target dan bobot merupakan usulan awal. Tinjau kembali bersama Admin-SDM dan atasan teknis berdasarkan SLA, jadwal layanan, serta kebijakan TI yang berlaku.';

        return [
            [
                'code' => 'TI-OPS-01',
                'name' => 'Ketersediaan layanan sistem dan jaringan',
                'score_type' => 'Q',
                'definition' => 'Persentase waktu layanan sistem dan jaringan kritikal beroperasi sesuai jadwal layanan. Rumus: menit tersedia dibagi total menit layanan terjadwal, dikali 100%.',
                'unit' => '%',
                'target' => 99.5,
                'weight' => 0.25,
                'source_note' => 'Log monitoring jaringan, server, dan aplikasi; daftar layanan kritikal; catatan pemeliharaan terjadwal.',
                'quality_flag' => true,
                'application_note' => $applicationNote.' Pemeliharaan hanya dikecualikan jika sudah disetujui dan tercatat sebelum pelaksanaan.',
            ],
            [
                'code' => 'TI-OPS-02',
                'name' => 'Penyelesaian tiket gangguan sesuai SLA',
                'score_type' => 'Q',
                'definition' => 'Persentase tiket gangguan TI yang ditangani pegawai dan diselesaikan dalam batas waktu sesuai prioritas. Rumus: tiket selesai sesuai SLA dibagi seluruh tiket gangguan yang jatuh tempo, dikali 100%.',
                'unit' => '%',
                'target' => 95.0,
                'weight' => 0.20,
                'source_note' => 'Sistem service desk/ticketing dengan prioritas, waktu respons, waktu penyelesaian, dan petugas penanggung jawab.',
                'quality_flag' => true,
                'application_note' => $applicationNote.' Tiket yang dibatalkan atau dialihkan harus memiliki alasan dan jejak persetujuan.',
            ],
            [
                'code' => 'TI-OPS-03',
                'name' => 'Keberhasilan backup terjadwal',
                'score_type' => 'Q',
                'definition' => 'Persentase pekerjaan backup terjadwal untuk sistem dalam cakupan yang selesai dan lolos pemeriksaan integritas. Rumus: pekerjaan backup berhasil dibagi seluruh pekerjaan backup terjadwal, dikali 100%.',
                'unit' => '%',
                'target' => 98.0,
                'weight' => 0.15,
                'source_note' => 'Log perangkat lunak backup, katalog pekerjaan terjadwal, dan hasil pemeriksaan integritas backup.',
                'quality_flag' => true,
                'application_note' => $applicationNote.' Pekerjaan gagal tetap dihitung sampai berhasil dijalankan ulang dan dibuktikan pada log.',
            ],
            [
                'code' => 'TI-OPS-04',
                'name' => 'Kepatuhan remediasi kerentanan dan patch',
                'score_type' => 'Q',
                'definition' => 'Persentase temuan kerentanan prioritas tinggi/kritis dan patch yang jatuh tempo pada periode berjalan, lalu diselesaikan dalam SLA remediasi. Rumus: temuan selesai tepat waktu dibagi seluruh temuan jatuh tempo, dikali 100%.',
                'unit' => '%',
                'target' => 95.0,
                'weight' => 0.15,
                'source_note' => 'Hasil pemindaian kerentanan, inventaris aset, catatan patch, dan daftar pengecualian yang disetujui.',
                'quality_flag' => true,
                'application_note' => $applicationNote.' Pengecualian teknis harus memiliki mitigasi, pemilik risiko, dan tanggal tindak lanjut.',
            ],
            [
                'code' => 'TI-OPS-05',
                'name' => 'Keberhasilan perubahan sistem dan jaringan',
                'score_type' => 'Q',
                'definition' => 'Persentase perubahan produksi yang selesai tanpa rollback dan tanpa insiden berdampak tinggi dalam 24 jam setelah implementasi. Rumus: perubahan berhasil dibagi seluruh perubahan produksi yang disetujui, dikali 100%.',
                'unit' => '%',
                'target' => 95.0,
                'weight' => 0.15,
                'source_note' => 'Register perubahan, persetujuan, rencana rollback, hasil implementasi, dan catatan insiden pascaperubahan.',
                'quality_flag' => true,
                'application_note' => $applicationNote.' Jika tidak ada perubahan produksi yang disetujui pada periode, tandai tidak berlaku dengan bukti register perubahan.',
            ],
            [
                'code' => 'TI-OPS-06',
                'name' => 'Keberhasilan uji pemulihan layanan TI',
                'score_type' => 'Q',
                'definition' => 'Persentase skenario uji pemulihan layanan TI yang dijadwalkan dan berhasil memenuhi RTO/RPO yang disetujui. Rumus: skenario uji lulus dibagi seluruh skenario uji yang dijadwalkan pada periode, dikali 100%.',
                'unit' => '%',
                'target' => 100.0,
                'weight' => 0.10,
                'source_note' => 'Jadwal uji pemulihan, berita acara uji restore/DR, hasil pemulihan, serta catatan pencapaian RTO/RPO.',
                'quality_flag' => true,
                'application_note' => $applicationNote.' Jika tidak ada skenario uji pada bulan berjalan, tandai tidak berlaku dan lampirkan jadwal uji yang disetujui.',
            ],
        ];
    }
}
