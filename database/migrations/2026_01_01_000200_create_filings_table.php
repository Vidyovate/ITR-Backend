<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('tax_year');                 // FY start year, e.g. 2025 = FY 2025-26 / AY 2026-27
            $table->string('itr_form', 5)->nullable();                // ITR-1 / ITR-2 / ITR-3 / ITR-4
            $table->string('regime_choice', 3)->nullable();           // new | old | null (= AI picks cheaper)
            $table->string('status', 20)->default('draft');           // draft | in_progress | validated | ready | filed
            $table->unsignedTinyInteger('current_step')->default(1);   // 1..7
            $table->json('completed_steps')->nullable();
            $table->json('personal')->nullable();
            $table->json('answers')->nullable();
            $table->json('income')->nullable();
            $table->json('deductions')->nullable();
            $table->json('field_sources')->nullable();                 // auto-fill source per field (⚡ badges)
            $table->json('computation')->nullable();                   // cached regime comparison
            $table->json('validation')->nullable();                    // cached checks
            $table->unsignedTinyInteger('health_score')->nullable();
            $table->date('planned_filing_date')->nullable();
            $table->string('acknowledgement_no', 30)->nullable();      // Phase 2 (ERI)
            $table->timestamp('filed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['user_id', 'tax_year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filings');
    }
};
