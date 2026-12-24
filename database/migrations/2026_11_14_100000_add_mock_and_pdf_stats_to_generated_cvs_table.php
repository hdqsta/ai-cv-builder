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
        Schema::table('generated_cvs', function (Blueprint $table) {
            if (!Schema::hasColumn('generated_cvs', 'is_mock')) {
                $table->boolean('is_mock')->default(false);
            }
            if (!Schema::hasColumn('generated_cvs', 'pdf_stats')) {
                $table->json('pdf_stats')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('generated_cvs', function (Blueprint $table) {
            $table->dropColumn(['is_mock', 'pdf_stats']);
        });
    }
};
