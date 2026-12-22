<?php

namespace Database\Seeders;

use App\Models\AttitudeCriterion;
use App\Models\AttitudeRubric;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class AttitudeCriterionSeeder extends Seeder
{
    public function run(): void
    {
        $source = json_decode(
            file_get_contents(database_path('seeders/data/attitude_criteria.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $labels = [
            1 => 'Sangat Kurang (Kritis)',
            2 => 'Kurang (Perlu Pembinaan)',
            3 => 'Cukup (Sesuai Standar)',
            4 => 'Baik (Melampaui Standar)',
            5 => 'Sangat Baik (Role Model)',
        ];

        foreach ($source as $index => $item) {
            $code = Str::upper(Str::slug($item['nama'], '_'));
            $id = 'ATTITUDE-'.$code;
            $criterion = AttitudeCriterion::query()->updateOrCreate(
                ['code' => $code],
                [
                    'id' => $id,
                    'legacy_key' => $item['legacy_key'] ?? null,
                    'name' => $item['nama'],
                    'definition' => $item['definisi'],
                    'sort_order' => $index + 1,
                    'is_active' => true,
                ],
            );

            foreach ($item['rubrik'] as $rubricIndex => $description) {
                $score = $rubricIndex + 1;
                AttitudeRubric::query()->updateOrCreate(
                    ['attitude_criterion_id' => $criterion->id, 'score' => $score],
                    [
                        'id' => $criterion->id.'-SCORE-'.$score,
                        'label' => $labels[$score],
                        'description' => $description,
                    ],
                );
            }
        }
    }
}
