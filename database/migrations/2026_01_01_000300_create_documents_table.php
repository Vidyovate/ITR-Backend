<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('filing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);                      // form16, form26as, ais, tis, rent, homeloan, inv80c, health, bank, donation, cg, bizbank, books, gst
            $table->string('original_name')->nullable();
            $table->string('path')->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('sha256', 64)->nullable();
            $table->string('status', 20)->default('uploaded');  // uploaded | processing | extracted | confirmed | failed | not_applicable
            $table->string('extraction_engine', 40)->nullable();
            $table->decimal('confidence', 4, 2)->nullable();
            $table->json('extracted_data')->nullable();
            $table->json('confirmed_data')->nullable();
            $table->json('warnings')->nullable();
            $table->longText('raw_text')->nullable();
            $table->text('error')->nullable();
            $table->boolean('password_protected')->default(false);
            $table->timestamps();
            $table->index(['filing_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
