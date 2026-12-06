<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Receivables and claim status requests close through Cancel only (#12); their delete, restore and force-delete
 * permissions are gone. Rows already soft-deleted stay hidden. Not reversible: the app is not in production.
 */
return new class extends Migration
{
    public function up(): void
    {
        $names = collect(['Delete', 'DeleteAny', 'Restore', 'RestoreAny', 'ForceDelete', 'ForceDeleteAny'])
            ->crossJoin(['InsuranceReceivable', 'ClaimStatusChangeRequest'])
            ->map(fn (array $pair): string => "{$pair[0]}:{$pair[1]}")
            ->all();

        // role_has_permissions and model_has_permissions cascade on delete.
        DB::table('permissions')->whereIn('name', $names)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Irreversible by design.
    }
};
