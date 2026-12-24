<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cv_documents', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('source_type')->default('html');
            $table->string('source_filename')->nullable();
            $table->longText('source_html')->nullable();
            $table->longText('source_text')->nullable();
            $table->json('header')->nullable();
            $table->string('photo_path')->nullable();
            $table->boolean('show_photo')->default(false);
            $table->string('language', 2)->default('id');
            $table->foreignId('parent_id')->nullable()->constrained('cv_documents')->nullOnDelete();
            $table->json('pdf_stats')->nullable();
            $table->timestamps();
        });

        Schema::create('cv_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cv_document_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('heading');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->timestamps();
        });

        Schema::create('cv_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cv_section_id')->constrained()->cascadeOnDelete();
            $table->string('title')->nullable();
            $table->string('subtitle')->nullable();
            $table->string('date')->nullable();
            $table->string('stack')->nullable();
            $table->json('body')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cv_blocks');
        Schema::dropIfExists('cv_sections');
        Schema::dropIfExists('cv_documents');
    }
};
