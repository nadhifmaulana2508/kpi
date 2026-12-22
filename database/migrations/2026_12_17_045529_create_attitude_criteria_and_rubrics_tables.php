<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attitude_criteria', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('code')->unique();
            $table->string('legacy_key')->nullable()->unique();
            $table->string('name');
            $table->text('definition');
            $table->unsignedInteger('sort_order')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('attitude_rubrics', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('attitude_criterion_id');
            $table->unsignedTinyInteger('score');
            $table->string('label', 100);
            $table->text('description');
            $table->timestamps();

            $table->foreign('attitude_criterion_id')
                ->references('id')
                ->on('attitude_criteria')
                ->cascadeOnDelete();
            $table->unique(['attitude_criterion_id', 'score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attitude_rubrics');
        Schema::dropIfExists('attitude_criteria');
    }
};
