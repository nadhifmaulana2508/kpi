<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('assessment_score_weights', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedTinyInteger('kpi_percent')->default(70);
            $table->unsignedTinyInteger('attitude_percent')->default(30);
            $table->string('updated_by_employee_id')->nullable();
            $table->timestamps();

            $table->foreign('updated_by_employee_id')
                ->references('id')
                ->on('employees')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_score_weights');
    }
};
