<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_receivables', function (Blueprint $table) {
            // Fincloud BI and BPR kolek change type (Automatic/Manual) before the kolek 5 RPA, restored with the collectability.
            $table->string('original_collectability_mode')->nullable()->after('original_collectability_bpr');
            $table->string('original_collectability_mode_bpr')->nullable()->after('original_collectability_mode');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_receivables', function (Blueprint $table) {
            $table->dropColumn(['original_collectability_mode', 'original_collectability_mode_bpr']);
        });
    }
};
