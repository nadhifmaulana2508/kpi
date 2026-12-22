<?php

namespace Database\Seeders;

use App\Models\KpiDefinition;
use App\Models\Position;
use App\Models\PositionKpiVersion;
use App\Models\PositionKpiVersionItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class KpiCatalogProposalSeeder extends Seeder
{
    public function run(): void
    {
        $allowedEnvironment = app()->environment('local')
            || (app()->environment('staging') && (bool) config('demo.data_allowed'));

        if (! $allowedEnvironment) {
            throw new RuntimeException('Katalog KPI usulan hanya boleh diatur pada local atau UAT terisolasi.');
        }

        $catalogPath = __DIR__.'/data/kpi_catalog_proposal.json';
        $contents = file_get_contents($catalogPath);

        if ($contents === false) {
            throw new RuntimeException('Berkas katalog KPI usulan tidak dapat dibaca.');
        }

        $catalog = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $indicators = collect($catalog['indicators'] ?? []);
        $indicatorsByPosition = $indicators->groupBy('position_name');

        if ($indicators->count() !== 96 || $indicatorsByPosition->count() !== 16) {
            throw new RuntimeException('Katalog KPI harus berisi 96 indikator untuk 16 jabatan.');
        }

        foreach ($indicatorsByPosition as $positionIndicators) {
            if ($positionIndicators->count() !== 6) {
                throw new RuntimeException('Setiap jabatan harus memiliki enam indikator usulan.');
            }

            $weightTotal = $positionIndicators->sum(fn (array $indicator): float => (float) $indicator['weight']);

            if (abs($weightTotal - 1.0) >= 0.0001) {
                throw new RuntimeException('Total bobot indikator setiap jabatan harus 100%.');
            }
        }

        $sourceFile = (string) ($catalog['metadata']['source_file'] ?? 'Katalog KPI usulan');

        DB::transaction(function () use ($indicatorsByPosition, $sourceFile): void {
            foreach ($indicatorsByPosition as $positionName => $positionIndicators) {
                $groupName = (string) $positionIndicators->first()['group_name'];
                $position = $this->resolvePosition((string) $positionName, $groupName);
                $definitions = [];

                foreach ($positionIndicators as $indicator) {
                    $definitions[] = [
                        'indicator' => $indicator,
                        'definition' => $this->storeDefinition($position, $indicator, $sourceFile),
                    ];
                }

                $this->storeDraftVersion($position, $definitions);
            }
        });

        $this->command?->info('Katalog usulan siap: 96 indikator untuk 16 jabatan, semuanya berstatus DRAFT.');
    }

    private function resolvePosition(string $name, string $groupName): Position
    {
        $position = Position::query()
            ->where('name', $name)
            ->where('demo_only', true)
            ->first();

        if ($position) {
            if ($position->group_name !== $groupName) {
                $position->update(['group_name' => $groupName]);
            }

            return $position;
        }

        return Position::query()->firstOrCreate(
            ['id' => 'DEMO-POS-KPI-CATALOG-'.Str::upper(Str::slug($name))],
            [
                'name' => $name,
                'group_name' => $groupName,
                'access_role' => $this->accessRoleForPosition($name),
                'demo_only' => true,
            ],
        );
    }

    private function accessRoleForPosition(string $name): string
    {
        return match ($name) {
            'Pimpinan Cabang' => 'KEPALA_CABANG',
            'Kepala Operasional Cabang' => 'KEPALA_BIDANG',
            default => 'PEGAWAI',
        };
    }

    /**
     * @param  array<string, mixed>  $indicator
     */
    private function storeDefinition(Position $position, array $indicator, string $sourceFile): KpiDefinition
    {
        $code = (string) $indicator['catalog_code'];
        $positionKey = Str::upper(Str::slug($position->name));
        $definitionPrefix = 'DEMO-KPI-CATALOG-'.$positionKey.'-'.Str::slug($code).'-V';
        $existingDefinitions = KpiDefinition::query()
            ->where('position_id', $position->id)
            ->where('code', $code)
            ->orderByDesc('version')
            ->get();
        $latestDefinition = $existingDefinitions->first();
        $reuseLatestProposal = $latestDefinition
            && str_starts_with($latestDefinition->id, $definitionPrefix)
            && ! $latestDefinition->published;
        $definitionVersion = $reuseLatestProposal
            ? $latestDefinition->version
            : (int) $existingDefinitions->max('version') + 1;

        $definitionText = (string) $indicator['definition']
            ."\n\nRumus usulan: ".(string) $indicator['scoring_formula'];
        $applicationNote = 'Keterangan target: '.(string) $indicator['target_note']
            ."\nKetentuan penerapan: ".(string) $indicator['application_note'];
        $sourceNote = 'Sumber data: '.(string) $indicator['source_data']
            .' | Kelompok sumber: '.(string) $indicator['source_group']
            .' | Katalog: '.$sourceFile;

        return KpiDefinition::query()->updateOrCreate(
            ['id' => $definitionPrefix.$definitionVersion],
            [
                'position_id' => $position->id,
                'code' => $code,
                'version' => $definitionVersion,
                'name' => (string) $indicator['name'],
                'score_type' => (string) $indicator['score_type'],
                'definition' => $definitionText,
                'unit' => (string) $indicator['unit'],
                'example_target' => (float) $indicator['target'],
                'weight' => round((float) $indicator['weight'], 4),
                'source_note' => $sourceNote,
                'is_quality' => (bool) $indicator['quality_flag'],
                'application_note' => $applicationNote,
                'demo_only' => true,
                'published' => false,
            ],
        );
    }

    /**
     * @param  array<int, array{indicator: array<string, mixed>, definition: KpiDefinition}>  $definitions
     */
    private function storeDraftVersion(Position $position, array $definitions): void
    {
        $positionKey = Str::upper(Str::slug($position->name));
        $versionPrefix = 'DEMO-POSITION-KPI-PROPOSAL-'.$positionKey.'-V';
        $latestVersion = PositionKpiVersion::query()
            ->where('position_id', $position->id)
            ->orderByDesc('version')
            ->first();
        $reuseLatestProposal = $latestVersion
            && str_starts_with($latestVersion->id, $versionPrefix)
            && $latestVersion->status === 'DRAFT';
        $versionNumber = $reuseLatestProposal
            ? $latestVersion->version
            : (int) PositionKpiVersion::query()->where('position_id', $position->id)->max('version') + 1;

        $version = $reuseLatestProposal
            ? $latestVersion
            : PositionKpiVersion::query()->create([
                'id' => $versionPrefix.$versionNumber,
                'position_id' => $position->id,
                'version' => $versionNumber,
                'status' => 'DRAFT',
                'created_by_employee_id' => null,
            ]);
        $assignedWeight = 0.0;
        $definitionIds = [];

        foreach (array_values($definitions) as $index => $record) {
            $indicator = $record['indicator'];
            $definition = $record['definition'];
            $weight = $index === count($definitions) - 1
                ? round(1.0 - $assignedWeight, 4)
                : round((float) $indicator['weight'], 4);
            $assignedWeight += $weight;
            $definitionIds[] = $definition->id;
            $itemId = 'DEMO-POSITION-KPI-PROPOSAL-ITEM-'.$positionKey.'-'
                .Str::slug((string) $indicator['catalog_code']).'-V'.$versionNumber;

            PositionKpiVersionItem::query()->updateOrCreate(
                ['id' => $itemId],
                [
                    'position_kpi_version_id' => $version->id,
                    'kpi_definition_id' => $definition->id,
                    'target' => (float) $indicator['target'],
                    'weight' => $weight,
                    'sort_order' => $index,
                ],
            );
        }

        PositionKpiVersionItem::query()
            ->where('position_kpi_version_id', $version->id)
            ->whereNotIn('kpi_definition_id', $definitionIds)
            ->delete();
    }
}
