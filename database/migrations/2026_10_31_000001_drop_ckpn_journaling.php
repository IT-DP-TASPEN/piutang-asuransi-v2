<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * CKPN is journaled manually in core (the API cannot backdate); the system only exports the nominative.
 * Drops the automated journaling and stored-export data. Not reversible: the app is not in production.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gl_to_gl_transactions')->where('purpose', 'ckpn_journal')->delete();

        // MySQL backs each FK with the composite index, so the FKs go first.
        Schema::table('gl_to_gl_transactions', function (Blueprint $table) {
            $table->dropForeign(['ckpn_journal_id']);
            $table->dropForeign(['ckpn_workpaper_id']);
        });

        Schema::table('gl_to_gl_transactions', function (Blueprint $table) {
            $table->dropIndex(['ckpn_journal_id', 'status']);
            $table->dropIndex(['ckpn_workpaper_id', 'status']);
            $table->dropColumn(['ckpn_journal_id', 'ckpn_workpaper_id']);
        });

        Schema::table('gl_to_gl_transactions', function (Blueprint $table) {
            $table->string('purpose')->default(null)->change();
        });

        // approval_steps and approval_logs cascade on delete.
        DB::table('approval_requests')->where('workflow_code', 'ckpn_journal_approval')->delete();
        DB::table('ckpn_workpapers')->where('status', 'locked')->update(['status' => 'approved']);

        Schema::dropIfExists('ckpn_journals');
        Schema::dropIfExists('generated_exports');

        DB::table('permissions')
            ->where('name', 'like', '%:CkpnJournal')
            ->orWhere('name', 'like', '%:GeneratedExport')
            ->orWhere('name', 'CreateJournal:CkpnWorkpaper')
            ->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Irreversible by design.
    }
};
