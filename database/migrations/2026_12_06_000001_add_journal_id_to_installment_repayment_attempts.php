<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Core journal confirmed by the resolver from the Core capture, for attempts whose Core answer carried none.
     */
    public function up(): void
    {
        Schema::table('insurance_receivable_installment_repayment_attempts', function (Blueprint $table) {
            $table->string('journal_id')->nullable()->after('response_description');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_receivable_installment_repayment_attempts', function (Blueprint $table) {
            $table->dropColumn('journal_id');
        });
    }
};
