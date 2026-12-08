<?php

namespace Tests\Feature;

use App\Actions\Ckpn\ExportCkpnNominativeAction;
use App\Filament\Resources\CkpnWorkpapers\Pages\ListCkpnWorkpapers;
use App\Models\BranchOffice;
use App\Models\CkpnAdjustment;
use App\Models\CkpnWorkpaper;
use App\Models\CkpnWorkpaperItem;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\RolePermissionSeeder;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class CkpnNominativeExportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_nominative_covers_every_branch_for_the_cutoff_date(): void
    {
        $this->seedDependencies();
        $user = $this->userWithRole('accounting_maker', '000');
        $workpaper = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001');
        $receivable = InsuranceReceivable::factory()->create([
            'branch_office_id' => $workpaper->branch_office_id,
            'branch_code' => '001',
            'loan_account_number' => 'LIVE-LOAN',
            'remaining_receivable_amount' => '999999.99',
        ]);
        $this->item($workpaper, [
            'insurance_receivable_id' => $receivable->id,
            'remaining_receivable_amount' => '777.77',
            'snapshot' => [
                'source' => 'Insurance Receivable',
                'date_of_death' => '2026-01-15',
                'loan_alt_account_number' => 'SNAP-ALT',
                'adjustment_delta' => '222.22',
            ],
        ]);
        $other = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '002');
        $this->item($other, ['branch_code' => '002', 'customer_name' => 'Branch Two Customer', 'loan_account_number' => 'LOAN-002']);
        $this->workpaper(CkpnWorkpaper::STATUS_CANCELLED, '003');
        $previous = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001', '2026-05-31');
        $previous->forceFill(['total_effective_ckpn_amount' => '100.00'])->save();
        $nextPeriod = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001', '2026-07-31');
        $this->item($nextPeriod, ['customer_name' => 'Other Period Customer']);
        $receivable->forceFill(['loan_account_number' => 'LIVE-CHANGED'])->save();

        Carbon::setTestNow('2026-07-02 09:30:00');
        $response = app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user);
        [$items, $summary] = $this->sheets($response);
        [$block, $table] = [array_slice($items, 0, 4), array_slice($items, 4)];

        $this->assertSame('attachment; filename=nominatif-ckpn-2026-06-15.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertSame(['Tanggal Valuasi CKPN', 'Kantor Cabang', 'Dibuat oleh', 'Dibuat pada'], array_column($block, 0));
        $this->assertSame('2026-06-15', $block[0][1]->format('Y-m-d'));
        $this->assertSame('Semua Cabang', $block[1][1]);
        $this->assertSame($user->name, $block[2][1]);
        $this->assertSame('2026-07-02 09:30:00', $block[3][1]);
        $this->assertCount(6, $table);
        $this->assertSame($this->headers(), $table[0]);
        $this->assertSame([1, 'Subtotal 001', 2, 'Subtotal 002', 'GRAND TOTAL'], [$table[1][0], $table[2][1], $table[3][0], $table[4][1], $table[5][1]]);
        $this->assertSame(['001', '-', '-'], [$table[1][1], $table[1][3], $table[1][8]]);
        $this->assertSame('SNAP-LOAN', $table[1][6]);
        $this->assertSame('SNAP-ALT', $table[1][7]);
        $this->assertSame(4, $table[1][12]);
        $this->assertSame('ON PROSES', $table[1][13]);
        $this->assertSame(777.77, $table[1][15]);
        $this->assertEqualsWithDelta(0.25, $table[1][16], 0.0000001);
        $this->assertEqualsWithDelta(0.10, $table[1][17], 0.0000001);
        $this->assertEqualsWithDelta(0.05, $table[1][18], 0.0000001);
        $this->assertEqualsWithDelta(0.125, $table[1][19], 0.0000001);
        $this->assertSame(100.10, $table[1][20]);
        $this->assertSame(222.22, $table[1][21]);
        $this->assertSame(150.30, $table[1][22]);
        $this->assertInstanceOf(DateTimeInterface::class, $table[1][10]);
        $this->assertSame('2026-01-15', $table[1][10]->format('Y-m-d'));
        $this->assertSame([777.77, 100.10, 150.30], [$table[2][15], $table[2][20], $table[2][22]]);
        $this->assertSame('Branch Two Customer', $table[3][5]);
        $this->assertSame([1000.50, 100.10, 150.30], [$table[4][15], $table[4][20], $table[4][22]]);
        $this->assertSame([1778.27, 200.20, 300.60], [$table[5][15], $table[5][20], $table[5][22]]);
        $this->assertNotContains('Other Period Customer', array_column($table, 5));

        $this->assertSame(['Kode Cabang', 'Nama Cabang', 'Jumlah Debitur', 'Sisa Piutang', 'CKPN Periode Sebelumnya', 'CKPN Efektif', 'Selisih (Dijurnal)'], $summary[0]);
        $this->assertEquals(['001', 1, 777.77, 100.0, 150.30, 50.30], [$summary[1][0], $summary[1][2], $summary[1][3], $summary[1][4], $summary[1][5], $summary[1][6]]);
        $this->assertEquals(['002', 1, 1000.50, 0.0, 150.30, 150.30], [$summary[2][0], $summary[2][2], $summary[2][3], $summary[2][4], $summary[2][5], $summary[2][6]]);
        $this->assertEquals(['TOTAL', 2, 1778.27, 100.0, 300.60, 200.60], [$summary[3][0], $summary[3][2], $summary[3][3], $summary[3][4], $summary[3][5], $summary[3][6]]);
    }

    public function test_nominative_includes_approved_empty_branch_workpaper(): void
    {
        $this->seedDependencies();
        $user = $this->userWithRole('accounting_maker', '000');
        $this->item($this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001'));
        $empty = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '002');
        $empty->forceFill(['total_receivable_amount' => '0', 'total_effective_ckpn_amount' => '0', 'total_ckpn_amount' => '0'])->save();
        $previous = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '002', '2026-05-31');
        $previous->forceFill(['total_effective_ckpn_amount' => '40.00'])->save();

        [$items, $summary] = $this->sheets(app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user));

        // Header block, column headers, one item, its subtotal and the grand total: the empty branch adds no rows.
        $this->assertCount(8, $items);
        // The empty branch still journals the reversal of last period's CKPN.
        $this->assertEquals(['002', 0, 0.0, 40.0, 0.0, -40.0], [$summary[2][0], $summary[2][2], $summary[2][3], $summary[2][4], $summary[2][5], $summary[2][6]]);
    }

    public function test_nominative_waits_for_a_rejected_branch_to_be_resubmitted(): void
    {
        // A rejected workpaper goes back to the maker for correction; dropping it would leave the branch out of the journal.
        $this->seedDependencies();
        $user = $this->userWithRole('accounting_maker', '000');
        $this->item($this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001'));
        $this->item($this->workpaper(CkpnWorkpaper::STATUS_REJECTED, '002'), ['branch_code' => '002']);

        $this->assertExportBlocked($user, 'All selected CKPN workpapers for this date must be approved first. Not yet approved: 002.');
    }

    public function test_nominative_requires_every_workpaper_approved_and_no_pending_adjustment(): void
    {
        $this->seedDependencies();
        $user = $this->userWithRole('accounting_maker', '000');
        $approved = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001');
        $item = $this->item($approved);
        $submitted = $this->workpaper(CkpnWorkpaper::STATUS_SUBMITTED, '002');

        $this->assertExportBlocked($user, 'Not yet approved: 002');

        $submitted->forceFill(['status' => CkpnWorkpaper::STATUS_APPROVED])->save();
        $adjustment = CkpnAdjustment::query()->create([
            'ckpn_workpaper_id' => $approved->id,
            'ckpn_workpaper_item_id' => $item->id,
            'requested_by' => $user->id,
            'status' => CkpnAdjustment::STATUS_DRAFT,
            'calculated_ckpn_rate' => '15.0000',
            'calculated_ckpn_amount' => '150.30',
            'requested_adjusted_ckpn_rate' => '20.0000',
            'requested_adjusted_ckpn_amount' => '200.00',
            'reason' => 'Pending',
        ]);

        $this->assertExportBlocked($user, 'adjustments are still pending for: 001');

        $adjustment->forceFill(['status' => CkpnAdjustment::STATUS_CANCELLED])->save();

        $this->assertCount(8, $this->sheets(app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user))[0]);
    }

    public function test_nominative_branch_filter_exports_and_checks_only_the_selected_branches(): void
    {
        $this->seedDependencies();
        $user = $this->userWithRole('accounting_maker', '000');
        $approved = $this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001');
        $this->item($approved);
        $this->item($this->workpaper(CkpnWorkpaper::STATUS_SUBMITTED, '002'), ['branch_code' => '002', 'customer_name' => 'Unapproved Branch']);

        $this->assertExportBlocked($user, 'Not yet approved: 002');

        [$items, $summary] = $this->sheets(app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user, [$approved->branch_office_id]));

        $this->assertSame("001 - {$approved->branchOffice->branch_name}", $items[1][1]);
        $this->assertNotContains('Unapproved Branch', array_column($items, 5));
        $this->assertSame(['Subtotal 001', 'GRAND TOTAL'], [$items[6][1], $items[7][1]]);
        $this->assertSame(['001', 'TOTAL'], [$summary[1][0], $summary[2][0]]);
    }

    public function test_nominative_is_central_only_and_downloads_from_list_page(): void
    {
        $this->seedDependencies();
        $central = $this->userWithRole('accounting_maker', '000');
        $branch = $this->userWithRole('branch_maker', '001');
        $this->item($this->workpaper(CkpnWorkpaper::STATUS_APPROVED, '001'));

        $this->assertTrue(ExportCkpnNominativeAction::canExport($central));
        $this->assertFalse(ExportCkpnNominativeAction::canExport($branch));
        $this->assertSame(['2026-06-15' => '15 Jun 2026'], ExportCkpnNominativeAction::periodOptions());
        $this->expectException(ValidationException::class);

        try {
            Livewire::actingAs($central)
                ->test(ListCkpnWorkpapers::class)
                ->callAction('downloadNominative', ['period' => '2026-06-15'])
                ->assertFileDownloaded('nominatif-ckpn-2026-06-15.xlsx');

            Livewire::actingAs($branch)
                ->test(ListCkpnWorkpapers::class)
                ->assertActionHidden('downloadNominative');
        } finally {
            app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $branch);
        }
    }

    private function seedDependencies(): void
    {
        $this->seed([
            BranchOfficeSeeder::class,
            RolePermissionSeeder::class,
        ]);
        // The export needs a workpaper for every active branch; these tests use 001 and 002 only.
        BranchOffice::query()->whereNotIn('branch_code', ['000', '001', '002'])->update(['is_active' => false]);
    }

    private function workpaper(string $status, string $branchCode, string $period = '2026-06-15'): CkpnWorkpaper
    {
        $branch = BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail();

        return CkpnWorkpaper::query()->create([
            'period' => $period,
            'branch_office_id' => $branch->id,
            'status' => $status,
            'total_receivable_amount' => '1000.50',
            'total_calculated_ckpn_amount' => '100.10',
            'total_adjustment_delta' => '50.20',
            'total_effective_ckpn_amount' => '150.30',
            'total_ckpn_amount' => '150.30',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function item(CkpnWorkpaper $workpaper, array $overrides = []): CkpnWorkpaperItem
    {
        $originType = $overrides['origin_type'] ?? InsuranceReceivable::ORIGIN_TYPE_WORKFLOW;
        $receivableId = $overrides['insurance_receivable_id'] ?? (
            $originType === InsuranceReceivable::ORIGIN_TYPE_LEGACY
                ? InsuranceReceivable::factory()->legacy()->create()->id
                : InsuranceReceivable::factory()->create()->id
        );

        return CkpnWorkpaperItem::query()->create([
            'ckpn_workpaper_id' => $workpaper->id,
            'insurance_receivable_id' => $receivableId,
            'origin_type' => $originType,
            'branch_code' => '001',
            'branch_name' => 'Cabang 001',
            'cif_no' => 'CIF-1',
            'loan_account_number' => 'SNAP-LOAN',
            'customer_name' => 'Customer One',
            'insurance_company_name' => 'ASKRINDO',
            'claim_status_code' => 'on_process',
            'claim_status_name' => 'ON PROSES',
            'receivable_formation_date' => '2026-02-01',
            'receivable_amount' => '1000.50',
            'remaining_receivable_amount' => '1000.50',
            'age_months' => 4,
            'age_bucket_name' => '1 - 6 bulan',
            'insurance_company_weight' => '25.0000',
            'age_weight' => '5.0000',
            'claim_status_weight' => '10.0000',
            'calculated_ckpn_rate' => '12.5000',
            'calculated_ckpn_amount' => '100.10',
            'adjusted_ckpn_rate' => '15.0000',
            'adjusted_ckpn_amount' => '150.30',
            'adjustment_applied_at' => now(),
            'adjustment_reason' => 'Approved adjustment note',
            'effective_ckpn_rate' => '15.0000',
            'effective_ckpn_amount' => '150.30',
            'calculation_rule_code' => 'test',
            'calculation_explanation' => 'Snapshot',
            'snapshot' => [
                'source' => 'Insurance Receivable',
                'date_of_death' => '2026-01-15',
                'loan_alt_account_number' => 'SNAP-ALT',
            ],
            ...$overrides,
        ]);
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        return [
            'No',
            'Kantor Cabang',
            'Jenis Piutang / Source',
            'Nomor Klaim / Registrasi',
            'CIF',
            'Nama Debitur / Tertanggung',
            'No Rekening Kredit',
            'No Rekening Alternatif',
            'Nomor Polis / Sertifikat',
            'Perusahaan Asuransi',
            'Tanggal Meninggal',
            'Tanggal Piutang Terbentuk',
            'Usia Piutang (bulan)',
            'Status Klaim',
            'Nominal Piutang',
            'Saldo Piutang',
            'Bobot SLA %',
            'Bobot Status Klaim %',
            'Bobot Usia Piutang %',
            'Persentase CKPN %',
            'Nilai CKPN',
            'Adjustment Delta',
            'CKPN Efektif',
            'Catatan Adjustment',
        ];
    }

    private function assertExportBlocked(User $user, string $message): void
    {
        try {
            app(ExportCkpnNominativeAction::class)->handle('2026-06-15', $user);
            $this->fail('Nominative export should be blocked.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, collect($exception->errors())->flatten()->first());
        }
    }

    /**
     * @return list<list<list<mixed>>>
     */
    private function sheets(StreamedResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'ckpn').'.xlsx';
        ob_start();
        $response->sendContent();
        file_put_contents($path, ob_get_clean());
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];

            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_map(fn ($cell): mixed => $cell->getValue(), $row->getCells());
            }

            $sheets[] = $rows;
        }

        $reader->close();
        unlink($path);

        return $sheets;
    }

    private function userWithRole(string $role, string $branchCode): User
    {
        $branch = BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail();
        $user = User::factory()->create(['branch_office_id' => $branch->id]);
        $user->assignRole($role);

        return $user;
    }
}
