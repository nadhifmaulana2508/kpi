<?php

namespace App\Services;

use App\Models\Position;
use App\Models\PositionKpiVersion;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class PositionKpiWorkbookImporter
{
    private const MAX_ARCHIVE_ENTRIES = 64;

    private const MAX_UNCOMPRESSED_BYTES = 12_000_000;

    /** @return array<int, array{definition_id: string|null, code: string, name: string, score_type: string, definition: string, unit: string, target: float, weight_percent: float, source_note: string, quality_flag: bool, application_note: string}> */
    public function import(UploadedFile $file, Position $position): array
    {
        if (! class_exists(ZipArchive::class)) {
            $this->fail('Server belum mendukung pembacaan file Excel.');
        }

        $archive = new ZipArchive;
        $opened = $archive->open($file->getRealPath());

        if ($opened !== true) {
            $this->fail('File Excel tidak dapat dibuka. Unduh ulang template lalu coba lagi.');
        }

        try {
            $this->validateArchiveSize($archive);
            $sharedStrings = $this->sharedStrings($archive);
            $sheets = $this->sheets($archive);

            if (isset($sheets['Template KPI'])) {
                $items = $this->templateItems($this->worksheetRows($archive, $sheets['Template KPI'], $sharedStrings), $position);
            } elseif (isset($sheets['Indikator'])) {
                $items = $this->exportedItems($this->worksheetRows($archive, $sheets['Indikator'], $sharedStrings), $position);
            } else {
                $this->fail('Workbook harus memiliki tab Template KPI atau Indikator.');
            }

            return $this->attachDefinitionIds($this->validateItems($items), $position);
        } finally {
            $archive->close();
        }
    }

    /** @return array<string, string> */
    private function sheets(ZipArchive $archive): array
    {
        $workbook = $this->document($this->entry($archive, 'xl/workbook.xml'));
        $relationships = $this->document($this->entry($archive, 'xl/_rels/workbook.xml.rels'));
        $relationshipMap = [];
        $relationshipNodes = (new DOMXPath($relationships))->query('/*[local-name()="Relationships"]/*[local-name()="Relationship"]');

        foreach ($relationshipNodes ?: [] as $relationship) {
            if (! $relationship instanceof DOMElement) {
                continue;
            }

            $relationshipMap[$relationship->getAttribute('Id')] = [
                'target' => $relationship->getAttribute('Target'),
                'type' => $relationship->getAttribute('Type'),
                'target_mode' => $relationship->getAttribute('TargetMode'),
            ];
        }

        $sheetMap = [];
        $sheetNodes = (new DOMXPath($workbook))->query('/*[local-name()="workbook"]/*[local-name()="sheets"]/*[local-name()="sheet"]');

        foreach ($sheetNodes ?: [] as $sheet) {
            if (! $sheet instanceof DOMElement) {
                continue;
            }

            $relationshipId = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $relationship = $relationshipMap[$relationshipId] ?? null;

            if (! $relationship || $relationship['target_mode'] === 'External' || ! str_contains($relationship['type'], '/worksheet')) {
                continue;
            }

            $sheetMap[$sheet->getAttribute('name')] = $this->worksheetPath($relationship['target']);
        }

        return $sheetMap;
    }

    private function worksheetPath(string $target): string
    {
        $target = str_replace('\\', '/', trim($target));

        if ($target === '' || str_contains($target, '://') || str_contains($target, "\0")) {
            $this->fail('Workbook berisi alamat tab Excel yang tidak valid.');
        }

        $path = ltrim($target, '/');
        if (! str_starts_with($path, 'xl/')) {
            $path = 'xl/'.$path;
        }

        if (in_array('..', explode('/', $path), true)) {
            $this->fail('Workbook berisi alamat tab Excel yang tidak valid.');
        }

        return $path;
    }

    /** @return array<int, string> */
    private function sharedStrings(ZipArchive $archive): array
    {
        $contents = $archive->getFromName('xl/sharedStrings.xml');
        if ($contents === false) {
            return [];
        }

        $document = $this->document($contents);
        $nodes = (new DOMXPath($document))->query('/*[local-name()="sst"]/*[local-name()="si"]');
        $strings = [];

        foreach ($nodes ?: [] as $node) {
            $strings[] = $node->textContent;
        }

        return $strings;
    }

    /** @param array<int, string> $sharedStrings
     * @return array<int, array<int, string>>
     */
    private function worksheetRows(ZipArchive $archive, string $path, array $sharedStrings): array
    {
        $document = $this->document($this->entry($archive, $path));
        $xpath = new DOMXPath($document);
        $rowNodes = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');
        $rows = [];

        foreach ($rowNodes ?: [] as $rowNode) {
            if (! $rowNode instanceof DOMElement) {
                continue;
            }

            $rowNumber = (int) $rowNode->getAttribute('r');
            if ($rowNumber < 1) {
                continue;
            }

            $rows[$rowNumber] = [];
            foreach ($xpath->query('./*[local-name()="c"]', $rowNode) ?: [] as $cell) {
                if (! $cell instanceof DOMElement) {
                    continue;
                }

                $columnIndex = $this->columnIndex($cell->getAttribute('r'));
                if ($columnIndex === null) {
                    continue;
                }

                $type = $cell->getAttribute('t');
                $valueNode = $xpath->query('./*[local-name()="v"]', $cell)?->item(0);

                if ($type === 'inlineStr') {
                    $valueNode = $xpath->query('./*[local-name()="is"]', $cell)?->item(0);
                    $value = $valueNode?->textContent ?? '';
                } elseif ($type === 's') {
                    $stringIndex = (int) ($valueNode?->textContent ?? -1);
                    $value = $sharedStrings[$stringIndex] ?? '';
                } else {
                    $value = $valueNode?->textContent ?? '';
                }

                $rows[$rowNumber][$columnIndex] = trim($value);
            }
        }

        return $rows;
    }

    /** @param array<int, array<int, string>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function templateItems(array $rows, Position $position): array
    {
        [$headerNumber, $columns] = $this->findColumns($rows, true);
        $items = [];

        foreach ($rows as $rowNumber => $row) {
            if ($rowNumber <= $headerNumber || ! $this->hasIndicatorData($row, $columns)) {
                continue;
            }

            $positionCode = trim($row[$columns['position_code']] ?? '');
            $positionName = trim($row[$columns['position_name']] ?? '');

            if ($positionCode === '' && (string) $position->simpeg_code !== '') {
                $this->fail("Kode SIMPEG jabatan pada baris {$rowNumber} wajib diisi.");
            }

            if ($positionCode !== (string) $position->simpeg_code) {
                continue;
            }

            if (mb_strtolower($positionName) !== mb_strtolower($position->name)) {
                $this->fail("Nama jabatan pada baris {$rowNumber} tidak sama dengan master SIMPEG.");
            }

            $items[] = $this->itemFromRow($row, $columns, $rowNumber);
        }

        if ($items === []) {
            $this->fail('Tidak ada indikator berisi data untuk jabatan yang sedang dipilih.');
        }

        return $items;
    }

    /** @param array<int, array<int, string>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function exportedItems(array $rows, Position $position): array
    {
        $metadata = trim($rows[2][0] ?? '');
        if (! preg_match('/\bKode\s+SIMPEG\s*:\s*([^|]+)/iu', $metadata, $matches)) {
            $this->fail('Kode SIMPEG tidak ditemukan pada tab Indikator.');
        }

        if (trim($matches[1]) !== (string) $position->simpeg_code) {
            $this->fail('File indikator dibuat untuk jabatan lain. Pilih jabatan yang sesuai sebelum mengunggah.');
        }

        [$headerNumber, $columns] = $this->findColumns($rows, false);
        $items = [];

        foreach ($rows as $rowNumber => $row) {
            if ($rowNumber <= $headerNumber || ! $this->hasIndicatorData($row, $columns)) {
                continue;
            }

            $items[] = $this->itemFromRow($row, $columns, $rowNumber);
        }

        if ($items === []) {
            $this->fail('Tab Indikator belum berisi data KPI.');
        }

        return $items;
    }

    /** @param array<int, array<int, string>> $rows
     * @return array{0: int, 1: array<string, int>}
     */
    private function findColumns(array $rows, bool $includePosition): array
    {
        $aliases = [
            'code' => ['Kode Indikator'],
            'name' => ['Nama Indikator'],
            'score_type' => ['Jenis Pengukuran', 'Jenis Pengukuran (A/Q/L/Z)'],
            'target' => ['Target'],
            'unit' => ['Satuan'],
            'weight' => ['Bobot (%)'],
            'definition' => ['Keterangan Indikator'],
            'source_note' => ['Sumber Data'],
            'application_note' => ['Catatan Penerapan'],
        ];

        if ($includePosition) {
            $aliases = [
                'position_code' => ['Kode SIMPEG Jabatan'],
                'position_name' => ['Nama Jabatan'],
                ...$aliases,
            ];
        }

        foreach ($rows as $rowNumber => $row) {
            $normalizedHeaders = [];
            foreach ($row as $columnIndex => $value) {
                $normalizedHeaders[$this->normalizeHeader($value)] = $columnIndex;
            }

            $columns = [];
            foreach ($aliases as $key => $acceptedNames) {
                foreach ($acceptedNames as $acceptedName) {
                    $normalizedName = $this->normalizeHeader($acceptedName);
                    if (array_key_exists($normalizedName, $normalizedHeaders)) {
                        $columns[$key] = $normalizedHeaders[$normalizedName];
                        break;
                    }
                }
            }

            if (count($columns) === count($aliases)) {
                return [$rowNumber, $columns];
            }
        }

        $this->fail('Judul kolom tidak cocok dengan template KPI. Unduh template terbaru dari aplikasi.');
    }

    private function normalizeHeader(string $header): string
    {
        return preg_replace('/[^a-z0-9]+/u', '', mb_strtolower(trim($header))) ?? '';
    }

    /** @param array<int, string> $row
     * @param  array<string, int>  $columns
     */
    private function hasIndicatorData(array $row, array $columns): bool
    {
        foreach (['code', 'name', 'score_type', 'target', 'unit', 'weight', 'definition', 'source_note', 'application_note'] as $key) {
            if (trim($row[$columns[$key]] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, string> $row
     * @param  array<string, int>  $columns
     * @return array<string, mixed>
     */
    private function itemFromRow(array $row, array $columns, int $rowNumber): array
    {
        $target = $this->number($row[$columns['target']] ?? '', "Target pada baris {$rowNumber}");
        $weight = $this->number($row[$columns['weight']] ?? '', "Bobot pada baris {$rowNumber}");
        $scoreType = strtoupper(trim($row[$columns['score_type']] ?? ''));

        return [
            'definition_id' => null,
            'code' => trim($row[$columns['code']] ?? ''),
            'name' => trim($row[$columns['name']] ?? ''),
            'score_type' => $scoreType,
            'definition' => trim($row[$columns['definition']] ?? ''),
            'unit' => trim($row[$columns['unit']] ?? ''),
            'target' => $target,
            'weight_percent' => $weight,
            'source_note' => trim($row[$columns['source_note']] ?? ''),
            'quality_flag' => $scoreType === 'Q',
            'application_note' => trim($row[$columns['application_note']] ?? ''),
        ];
    }

    /** @param array<int, array<string, mixed>> $items
     * @return array<int, array{definition_id: string|null, code: string, name: string, score_type: string, definition: string, unit: string, target: float, weight_percent: float, source_note: string, quality_flag: bool, application_note: string}>
     */
    private function validateItems(array $items): array
    {
        if (count($items) > 30) {
            $this->fail('Satu paket KPI maksimal berisi 30 indikator.');
        }

        $codes = [];
        $weightTotal = 0.0;

        foreach ($items as $index => $item) {
            $rowNumber = $index + 1;
            foreach (['code' => 80, 'name' => 160, 'definition' => 3000, 'unit' => 40, 'source_note' => 3000, 'application_note' => 3000] as $field => $maximumLength) {
                $value = (string) $item[$field];

                if ($field !== 'source_note' && $field !== 'application_note' && trim($value) === '') {
                    $this->fail("Kolom {$field} indikator ke-{$rowNumber} wajib diisi.");
                }

                if (Str::length($value) > $maximumLength) {
                    $this->fail("Kolom {$field} indikator ke-{$rowNumber} melebihi {$maximumLength} karakter.");
                }
            }

            if (! in_array($item['score_type'], ['A', 'Q', 'L', 'Z'], true)) {
                $this->fail("Jenis pengukuran indikator ke-{$rowNumber} harus A, Q, L, atau Z.");
            }

            $normalizedCode = mb_strtolower($item['code']);
            if (isset($codes[$normalizedCode])) {
                $this->fail('Kode indikator tidak boleh duplikat dalam satu paket.');
            }
            $codes[$normalizedCode] = true;

            $target = $item['target'];
            if (($item['score_type'] === 'Z' && $target !== 0.0)
                || ($item['score_type'] !== 'Z' && $target <= 0)
                || (in_array($item['score_type'], ['Q', 'L'], true) && $target > 100)) {
                $this->fail("Target indikator ke-{$rowNumber} tidak sesuai dengan jenis pengukurannya.");
            }

            if ($item['weight_percent'] <= 0 || $item['weight_percent'] > 100) {
                $this->fail("Bobot indikator ke-{$rowNumber} harus lebih dari 0% dan paling tinggi 100%.");
            }

            $weightTotal += $item['weight_percent'];
        }

        if ($items === []) {
            $this->fail('Workbook tidak memuat indikator KPI.');
        }

        if (abs($weightTotal - 100) >= 0.011) {
            $this->fail('Total bobot indikator pada workbook harus tepat 100%.');
        }

        return $items;
    }

    /** @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function attachDefinitionIds(array $items, Position $position): array
    {
        $version = PositionKpiVersion::query()
            ->where('position_id', $position->id)
            ->whereIn('status', ['ACTIVE', 'DRAFT'])
            ->with('items.definition')
            ->orderByDesc('version')
            ->first();

        if (! $version) {
            return $items;
        }

        $definitionIds = $version->items->mapWithKeys(
            fn ($item): array => [mb_strtolower($item->definition->code) => $item->kpi_definition_id],
        );

        foreach ($items as &$item) {
            $item['definition_id'] = $definitionIds[mb_strtolower($item['code'])] ?? null;
        }
        unset($item);

        return $items;
    }

    private function number(string $value, string $label): float
    {
        $value = trim(str_replace([' ', "\u{00A0}", '%'], '', $value));
        if ($value === '') {
            $this->fail("{$label} wajib diisi dengan angka.");
        }

        if (str_contains($value, ',') && str_contains($value, '.')) {
            if (strrpos($value, ',') > strrpos($value, '.')) {
                $value = str_replace('.', '', $value);
                $value = str_replace(',', '.', $value);
            } else {
                $value = str_replace(',', '', $value);
            }
        } elseif (str_contains($value, ',')) {
            if (preg_match('/,\d{3}(?:,|$)/', $value)) {
                $value = str_replace(',', '', $value);
            } else {
                $value = str_replace(',', '.', $value);
            }
        } elseif (preg_match('/\.\d{3}(?:\.|$)/', $value)) {
            $value = str_replace('.', '', $value);
        }

        if (! is_numeric($value)) {
            $this->fail("{$label} wajib diisi dengan angka yang valid.");
        }

        $number = (float) $value;
        if (! is_finite($number)) {
            $this->fail("{$label} wajib diisi dengan angka yang valid.");
        }

        return $number;
    }

    private function columnIndex(string $reference): ?int
    {
        if (! preg_match('/^([A-Z]+)\d+$/i', $reference, $matches)) {
            return null;
        }

        $index = 0;
        foreach (str_split(strtoupper($matches[1])) as $letter) {
            $index = ($index * 26) + ord($letter) - 64;
        }

        return $index - 1;
    }

    private function validateArchiveSize(ZipArchive $archive): void
    {
        if ($archive->numFiles < 1 || $archive->numFiles > self::MAX_ARCHIVE_ENTRIES) {
            $this->fail('Struktur workbook tidak valid. Unduh ulang template lalu coba lagi.');
        }

        $totalSize = 0;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $entry = $archive->statIndex($index);
            if (! $entry) {
                $this->fail('Isi workbook tidak dapat dibaca.');
            }

            $totalSize += (int) ($entry['size'] ?? 0);
            if ($totalSize > self::MAX_UNCOMPRESSED_BYTES) {
                $this->fail('Ukuran isi workbook terlalu besar. Maksimal 5 MB sebelum diunggah.');
            }
        }
    }

    private function entry(ZipArchive $archive, string $name): string
    {
        $contents = $archive->getFromName($name);
        if ($contents === false) {
            $this->fail('Struktur workbook tidak lengkap. Unduh ulang template lalu coba lagi.');
        }

        return $contents;
    }

    private function document(string $xml): DOMDocument
    {
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            $this->fail('Workbook berisi XML yang tidak diizinkan.');
        }

        $document = new DOMDocument;
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $previousSetting = libxml_use_internal_errors(true);

        try {
            if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                $this->fail('Workbook tidak memiliki format Excel yang valid.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousSetting);
        }

        return $document;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
