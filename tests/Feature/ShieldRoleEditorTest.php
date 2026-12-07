<?php

namespace Tests\Feature;

use App\Models\BranchOffice;
use App\Models\User;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Codex re-review #5: Shield's role editor replaces a role's permissions with its checkboxes on save, so every
 * permission the app grants must be a checkbox there, or a routine role edit silently strips it.
 */
class ShieldRoleEditorTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_a_role_unchanged_keeps_every_seeded_permission(): void
    {
        $this->seed([BranchOfficeSeeder::class, RolePermissionSeeder::class]);
        $admin = User::factory()->create(['branch_office_id' => BranchOffice::query()->value('id')]);
        $admin->assignRole('super_admin');

        foreach (Role::query()->where('name', '!=', 'super_admin')->get() as $role) {
            $before = $role->permissions()->pluck('name')->sort()->values()->all();

            Livewire::actingAs($admin)->test(EditRole::class, ['record' => $role->getKey()])->call('save')->assertHasNoErrors();

            $this->assertSame([], array_values(array_diff($before, $role->refresh()->permissions()->pluck('name')->all())), "Saving role {$role->name} stripped these permissions.");
        }
    }
}
