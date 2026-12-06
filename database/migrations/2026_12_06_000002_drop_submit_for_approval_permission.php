<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Initial approval is submitted automatically after inquiry; the manual submit action and its permission are gone.
 * Not reversible: the app is not in production.
 */
return new class extends Migration
{
    public function up(): void
    {
        // role_has_permissions and model_has_permissions cascade on delete.
        DB::table('permissions')->where('name', 'SubmitForApproval:InsuranceReceivable')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Irreversible by design.
    }
};
