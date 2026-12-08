<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual Book 7.3 ages receivables in whole months. Bucket rows are wiped because
 * CkpnAgeBucketSeeder refills them with the month boundaries.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ckpn_age_buckets')->delete();

        Schema::table('ckpn_age_buckets', function (Blueprint $table) {
            $table->dropColumn(['min_days', 'max_days']);
        });

        Schema::table('ckpn_age_buckets', function (Blueprint $table) {
            $table->unsignedInteger('min_months')->nullable()->after('name');
            $table->unsignedInteger('max_months')->nullable()->after('min_months');
        });

        // The claim status weight is flat per status now, so the remaining-amount keterangan is gone too.
        Schema::table('ckpn_workpaper_items', function (Blueprint $table) {
            $table->dropColumn(['age_days', 'claim_status_keterangan']);
        });

        Schema::table('ckpn_workpaper_items', function (Blueprint $table) {
            $table->unsignedInteger('age_months')->default(0)->after('remaining_receivable_amount');
        });

        // Backfilled in PHP so the whole-month rule matches the calculation on both MySQL and SQLite.
        DB::table('ckpn_workpaper_items')
            ->join('ckpn_workpapers', 'ckpn_workpapers.id', '=', 'ckpn_workpaper_items.ckpn_workpaper_id')
            ->whereNotNull('ckpn_workpaper_items.receivable_formation_date')
            ->select('ckpn_workpaper_items.id', 'ckpn_workpaper_items.receivable_formation_date', 'ckpn_workpapers.period')
            ->chunkById(500, function ($items): void {
                foreach ($items as $item) {
                    $formation = CarbonImmutable::parse($item->receivable_formation_date)->startOfDay();
                    $period = CarbonImmutable::parse($item->period)->startOfDay();

                    DB::table('ckpn_workpaper_items')->where('id', $item->id)->update([
                        'age_months' => $period->lt($formation) ? 0 : (int) floor($formation->diffInMonths($period)),
                    ]);
                }
            }, 'ckpn_workpaper_items.id', 'id');
    }

    public function down(): void
    {
        DB::table('ckpn_age_buckets')->delete();

        Schema::table('ckpn_age_buckets', function (Blueprint $table) {
            $table->dropColumn(['min_months', 'max_months']);
        });

        Schema::table('ckpn_age_buckets', function (Blueprint $table) {
            $table->integer('min_days')->nullable()->after('name');
            $table->integer('max_days')->nullable()->after('min_days');
        });

        Schema::table('ckpn_workpaper_items', function (Blueprint $table) {
            $table->dropColumn('age_months');
        });

        Schema::table('ckpn_workpaper_items', function (Blueprint $table) {
            $table->integer('age_days')->default(0)->after('remaining_receivable_amount');
            $table->string('claim_status_keterangan')->nullable()->after('claim_status_name');
        });
    }
};
