<?php

namespace App\Services;

use App\Models\Position;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SimpegPositionCatalogSynchronizer
{
    public function __construct(private readonly SimpegApiClient $simpeg) {}

    /** @return Collection<int, Position> */
    public function synchronize(): Collection
    {
        $catalog = $this->simpeg->positionCatalog();

        return DB::transaction(function () use ($catalog): Collection {
            $positions = collect();

            foreach ($catalog as $record) {
                $code = trim((string) $record['kode_jabatan']);
                $name = trim((string) $record['nama_jabatan']);
                $level = trim((string) ($record['level'] ?? ''));
                $group = trim((string) ($record['group_jabatan'] ?? ''));

                $attributes = [
                    'name' => $name,
                    'group_name' => $group !== '' ? $group : ($level !== '' ? $level : 'Pegawai'),
                    'access_role' => $this->accessRole($name, $level),
                    'demo_only' => true,
                ];
                $position = Position::query()->firstOrCreate(
                    ['simpeg_code' => $code],
                    ['id' => 'SIMPEG-JAB-'.$code, ...$attributes],
                );
                $position->fill($attributes)->save();

                $positions->push($position);
            }

            return $positions;
        });
    }

    private function accessRole(string $name, string $level): string
    {
        $title = mb_strtolower($name.' '.$level);

        return match (true) {
            str_contains($title, 'kepala kantor wilayah') => 'KORWIL',
            str_contains($title, 'kepala cabang') => 'KEPALA_CABANG',
            str_contains($title, 'direktur') => 'DIREKSI',
            str_contains($title, 'kepala divisi'),
            str_contains($title, 'kepala satuan kerja'),
            str_contains($title, 'sekretaris perusahaan') => 'KEPALA_DIVISI',
            str_contains($title, 'kepala bidang'),
            str_contains($title, 'koordinator satuan kerja') => 'KEPALA_BIDANG',
            str_contains($title, 'kepala sub bidang'),
            str_contains($title, 'residen') => 'KEPALA_SUB_BIDANG',
            default => 'PEGAWAI',
        };
    }
}
