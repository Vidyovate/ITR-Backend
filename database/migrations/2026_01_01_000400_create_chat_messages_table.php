<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('filing_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('role', 12);                // user | assistant
            $table->text('content');
            $table->json('content_bilingual')->nullable();
            $table->string('lang', 2)->default('en');
            $table->string('step', 20)->nullable();
            $table->string('driver', 20)->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'filing_id', 'created_at']);
        });

        Schema::create('filing_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 60);
            $table->json('meta')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filing_activities');
        Schema::dropIfExists('chat_messages');
    }
};
