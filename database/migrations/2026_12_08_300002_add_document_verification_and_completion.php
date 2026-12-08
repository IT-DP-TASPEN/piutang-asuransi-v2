<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing uploads start as pending so Staf Asuransi verifies them like new ones.
        Schema::table('insurance_receivable_documents', function (Blueprint $table) {
            $table->string('verification_status')->default('pending')->after('uploaded_at');
            $table->text('rejection_reason')->nullable()->after('verification_status');
            $table->foreignId('verified_by')->nullable()->after('rejection_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable()->after('verified_by');
        });

        Schema::table('insurance_receivables', function (Blueprint $table) {
            $table->timestamp('documents_completed_at')->nullable()->after('submitted_at');
            $table->timestamp('documents_expired_at')->nullable()->after('documents_completed_at');
        });

        Schema::create('insurance_receivable_document_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insurance_receivable_id');
            $table->unsignedSmallInteger('reminder_day');
            $table->timestamp('sent_at');
            $table->json('channels')->nullable();
            $table->timestamps();

            // Explicit names: the generated ones exceed MySQL's 64-character limit.
            $table->foreign('insurance_receivable_id', 'ir_doc_reminders_receivable_fk')->references('id')->on('insurance_receivables')->cascadeOnDelete();
            $table->unique(['insurance_receivable_id', 'reminder_day'], 'ir_document_reminders_day_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurance_receivable_document_reminders');

        Schema::table('insurance_receivables', function (Blueprint $table) {
            $table->dropColumn(['documents_completed_at', 'documents_expired_at']);
        });

        Schema::table('insurance_receivable_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['verification_status', 'rejection_reason', 'verified_at']);
        });
    }
};
