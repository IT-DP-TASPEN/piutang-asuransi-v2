<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_companies', function (Blueprint $table) {
            // Manual Book Bab 5. Null means no automatic reminders / no expiry for that insurer.
            $table->unsignedSmallInteger('reminder_interval_days')->nullable()->after('sla_description');
            $table->unsignedSmallInteger('reminder_last_day')->nullable()->after('reminder_interval_days');
            $table->unsignedSmallInteger('document_expiry_value')->nullable()->after('reminder_last_day');
            $table->string('document_expiry_unit')->nullable()->after('document_expiry_value');
            $table->unsignedSmallInteger('payment_tat_value')->nullable()->after('document_expiry_unit');
            $table->string('payment_tat_unit')->nullable()->after('payment_tat_value');
            $table->unsignedSmallInteger('payment_tat_warning_value')->nullable()->after('payment_tat_unit');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_companies', function (Blueprint $table) {
            $table->dropColumn([
                'reminder_interval_days',
                'reminder_last_day',
                'document_expiry_value',
                'document_expiry_unit',
                'payment_tat_value',
                'payment_tat_unit',
                'payment_tat_warning_value',
            ]);
        });
    }
};
