<?php

use App\Models\ClaimStatusChangeRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Manual Book 4.6-4.8 on already-seeded databases: insurer decisions move from Bisnis to Asuransi, and requests still
 * pending with Manajer Bisnis are returned to the maker.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'business_maker' => ['Create:ClaimStatusChangeRequest', 'Update:ClaimStatusChangeRequest', 'Submit:ClaimStatusChangeRequest', 'Cancel:ClaimStatusChangeRequest'],
        'business_approver' => ['Approve:ClaimStatusChangeRequest', 'Reject:ClaimStatusChangeRequest', 'Return:ClaimStatusChangeRequest'],
    ];

    public function up(): void
    {
        $this->move(from: 'business', to: 'insurance');
        $this->returnPendingBusinessDecisions();
    }

    public function down(): void
    {
        $this->move(from: 'insurance', to: 'business');
    }

    /**
     * Pending requests still wait on business_approver, who can no longer act, and have no decision date. They go
     * back to the maker so Staf Asuransi resubmits them with the date.
     */
    private function returnPendingBusinessDecisions(): void
    {
        $note = 'Dikembalikan sistem: keputusan asuransi kini diproses Staf/Manajer Asuransi dan wajib tanggal keputusan. Ajukan ulang.';
        $requests = DB::table('approval_requests')
            ->where('workflow_code', 'claim_status_update')
            ->where('approvable_type', ClaimStatusChangeRequest::class)
            ->where('status', 'submitted')
            ->whereExists(fn ($query) => $query->from('approval_steps')
                ->whereColumn('approval_steps.approval_request_id', 'approval_requests.id')
                ->where('role_name', 'business_approver')
                ->where('status', 'pending'))
            ->get(['id', 'approvable_id']);

        foreach ($requests as $request) {
            DB::table('approval_steps')->where('approval_request_id', $request->id)->where('status', 'pending')
                ->update(['status' => 'returned', 'acted_at' => now(), 'notes' => $note, 'updated_at' => now()]);
            DB::table('approval_requests')->where('id', $request->id)->update(['status' => 'returned', 'updated_at' => now()]);
            DB::table('approval_logs')->insert([
                'approval_request_id' => $request->id,
                'actor_id' => null,
                'action' => 'returned',
                'notes' => $note,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('claim_status_change_requests')->where('id', $request->approvable_id)->where('status', 'submitted')
                ->update(['status' => 'returned', 'updated_at' => now()]);
        }
    }

    private function move(string $from, string $to): void
    {
        $guard = config('auth.defaults.guard', 'web');

        // A fresh database gets the roles from RolePermissionSeeder.
        if (! Role::query()->where('guard_name', $guard)->exists()) {
            return;
        }

        foreach (self::PERMISSIONS as $businessRole => $names) {
            $permissions = array_map(fn (string $name): Permission => Permission::findOrCreate($name, $guard), $names);
            $fromRole = str_replace('business', $from, $businessRole);
            $toRole = str_replace('business', $to, $businessRole);

            Role::query()->where('name', $fromRole)->where('guard_name', $guard)->first()?->revokePermissionTo($permissions);
            Role::findOrCreate($toRole, $guard)->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
