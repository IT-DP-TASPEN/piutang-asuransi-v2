<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\BranchOffice;
use App\Models\User;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserPhoneNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_r5_f01_admin_sets_a_normalised_unique_whatsapp_number(): void
    {
        $this->seed([BranchOfficeSeeder::class, RolePermissionSeeder::class]);
        $branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();
        $admin = User::factory()->create(['branch_office_id' => $branch->id]);
        $admin->assignRole('super_admin');
        $kc = User::factory()->create(['branch_office_id' => $branch->id, 'phone_number' => null]);

        foreach (['0812-3456-7890' => '6281234567890', '+62 812 3456 7890' => '6281234567890', '' => null] as $input => $stored) {
            Livewire::actingAs($admin)->test(EditUser::class, ['record' => $kc->id])
                ->set('data.phone_number', $input)
                ->call('save')
                ->assertHasNoFormErrors();
            $this->assertSame($stored, $kc->refresh()->phone_number, $input);
        }

        $kc->update(['phone_number' => '6281234567890']);
        Livewire::actingAs($admin)->test(CreateUser::class)
            ->fillForm([
                'name' => 'Other KC',
                'email' => 'other@example.test',
                'username' => 'other_kc',
                'branch_office_id' => $branch->id,
                'phone_number' => '081234567890',
                'password' => 'Secret#2026',
                'password_confirmation' => 'Secret#2026',
            ])
            ->call('create')
            ->assertHasFormErrors(['phone_number' => 'unique']);

        Livewire::actingAs($admin)->test(EditUser::class, ['record' => $admin->id])
            ->set('data.phone_number', '12345')
            ->call('save')
            ->assertHasFormErrors(['phone_number']);

        Livewire::actingAs($admin)->test(ListUsers::class)->assertCanRenderTableColumn('phone_number');
    }

    public function test_r5_k4_invalid_input_does_not_erase_a_saved_number(): void
    {
        $this->seed([BranchOfficeSeeder::class, RolePermissionSeeder::class]);
        $branch = BranchOffice::query()->where('branch_code', '002')->firstOrFail();
        $admin = User::factory()->create(['branch_office_id' => $branch->id]);
        $admin->assignRole('super_admin');
        $kc = User::factory()->create(['branch_office_id' => $branch->id, 'phone_number' => '6281234567890']);

        Livewire::actingAs($admin)->test(EditUser::class, ['record' => $kc->id])
            ->set('data.phone_number', 'abc')
            ->call('save')
            ->assertHasFormErrors(['phone_number']);

        $this->assertSame('6281234567890', $kc->refresh()->phone_number);
    }
}
