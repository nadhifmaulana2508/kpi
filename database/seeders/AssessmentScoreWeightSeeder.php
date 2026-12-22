<?php

namespace Database\Seeders;

use App\Models\AssessmentScoreWeight;
use Illuminate\Database\Seeder;

class AssessmentScoreWeightSeeder extends Seeder
{
    public function run(): void
    {
        AssessmentScoreWeight::query()->firstOrCreate(
            ['id' => 'GLOBAL'],
            ['kpi_percent' => 70, 'attitude_percent' => 30],
        );
    }
}
