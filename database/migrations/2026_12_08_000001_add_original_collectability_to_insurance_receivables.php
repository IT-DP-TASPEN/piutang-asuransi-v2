<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_receivables', function (Blueprint $table) {
            // Fincloud BI and BPR collectability before the kolek 5 RPA, restored when the receivable is rejected.
            $table->string('original_collectability')->nullable()->after('collectability');
            $table->string('original_collectability_bpr')->nullable()->after('original_collectability');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_receivables', function (Blueprint $table) {
            $table->dropColumn(['original_collectability', 'original_collectability_bpr']);
        });
    }
};
