<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(FocusedDemoSeeder::class);
        $this->call(AOKreditKpiSeeder::class);
        $this->call(KepalaSubBidangKreditKpiSeeder::class);
        $this->call(KpiCatalogProposalSeeder::class);
        $this->call(StafSistemJaringanKpiSeeder::class);
        $this->call(StafRemedialKpiSeeder::class);
        $this->call(AttitudeCriterionSeeder::class);
        $this->call(AssessmentScoreWeightSeeder::class);
    }
}
