<?php

namespace Tests\Feature;

use App\Models\BranchOffice;
use App\Models\ClaimStatus;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\NullHandler;
use Tests\TestCase;

class LegacyOriginImportCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['logging.channels.legacy_import' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);

        config(['database.connections.dwh' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('dwh');
        Schema::connection('dwh')->create('fincloud_loan_details', function (Blueprint $table): void {
            $table->string('account_no')->primary();
            foreach (['alt_no', 'cif_no', 'product_id', 'product_code', 'installment_payment_account'] as $column) {
                $table->string($column)->nullable();
            }
            $table->decimal('credit_limit', 24, 6)->nullable();
            $table->integer('collectability_bi')->nullable();
            $table->integer('dpd')->nullable();
        });
        Schema::connection('dwh')->create('fincloud_eod_detail_outstanding_rekening_pinjaman', function (Blueprint $table): void {
            $table->date('as_of_date');
            foreach (['no_rekening', 'no_cif_alt', 'produk', 'periode_mulai', 'periode_akhir'] as $column) {
                $table->text($column)->nullable();
            }
        });
        Schema::connection('dwh')->create('fincloud_cifs', function (Blueprint $table): void {
            $table->string('cif_no');
            $table->string('alt_no');
        });
        // Decoy: Fincloud loan whose alt no equals the CSV number, but the receivable is MSO loan 08.302.00455.
        $this->dwhLoan('3000010000000061', '0130100455', 'CIF0001');
        $this->dwhLoan('3000010000000062', '0130100457', 'CIF0002');
        $this->dwhLoan('3000010000000063', '0130100460', 'CIF0003');
        DB::connection('dwh')->table('fincloud_cifs')->insert(['cif_no' => 'FC-CIF-B', 'alt_no' => '08100476']);
        Schema::connection('dwh')->create('fincloud_saving_details', function (Blueprint $table): void {
            $table->string('account_no')->primary();
            $table->string('alt_no')->nullable();
        });
        DB::connection('dwh')->table('fincloud_saving_details')->insert(['account_no' => '1000080000000335', 'alt_no' => '0810200335']);

        config(['database.connections.mso' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('mso');
        Schema::connection('mso')->create('data_kredit_master', function (Blueprint $table): void {
            foreach (['kre_rekening', 'kre_alternatif', 'kre_nasabah', 'kre_produk', 'kre_tabungan', 'kre_tgl_realisasi', 'kre_tgl_jthtempo'] as $column) {
                $table->string($column)->nullable();
            }
            $table->decimal('kre_plafon1', 15, 2)->nullable();
        });
        Schema::connection('mso')->create('data_kredit_produk', function (Blueprint $table): void {
            $table->string('produk_kode');
            $table->string('produk_nama');
        });
        DB::connection('mso')->table('data_kredit_produk')->insert(['produk_kode' => '02', 'produk_nama' => 'Kresun Flat']);
        $this->msoLoan('01.301.00455', '0000-131.001024', '01.1.00725', '2500000.00', '0000-00-00');
        $this->msoLoan('08.302.00455', '01.301.00455', '08.1.00476', '85000000.00', '2019-03-19');
        $this->msoLoan('01.301.00460', null, '01.1.00999', '50000000.00', '2018-01-01');
        $balances = ['01.301.00455' => '2500000.00', '08.302.00455' => '35018958.00'];
        $pdo = DB::connection('mso')->getPdo();
        $functions = [
            'HitungKreditBakiDebet' => fn (string $account, string $date): string => $balances[$account] ?? '0.00',
            'GetKreditKolek' => fn (string $account, string $date): string => 'L',
            'GetKreditKolnum' => fn (string $kolek): string => '1',
            'HitungKreditTunggakHari' => fn (string $account, string $date): int => 0,
        ];
        foreach ($functions as $name => $callback) {
            $pdo->createFunction($name, $callback);
        }
    }

    public function test_imports_legacy_origin_insurance_receivables_from_csv(): void
    {
        $this->seedMasters();

        $path = $this->csv([
            "\xEF\xBB\xBFcif; customer_name ;loan_account_number;loan_alt_account_number; loan_outstanding ;insurance_company;date_of_death;receivable_formation_date; original_receivable_amount ; remaining_receivable_amount ;claim_status; branch_office ",
            ' OLD-CIF ; Customer One ;01.301.00455;01.301.00455; 35.018.958 ; TASPEN LIFE ;2023-03-31;2023-04-01; 35.018.958 ; 0 ; ON PROSES ;001',
            ' OLD-CIF ; Customer Two ;3000010000000062;3000010000000062; 16.826.662 ; TASPEN LIFE ;2023-05-31;; 16.826.662 ; ; ON PROSES ;001',
            ' OLD-CIF ; Customer Three ;01.301.00460;01.301.00460; 10.000.000,85 ; TASPEN LIFE ;2025-01-31;; 10.000.000,85 ; ; ON PROSES ;001',
        ]);

        $this->artisan('insurance-receivables:import-legacy', ['path' => $path])
            ->expectsOutputToContain('Import started')
            ->expectsOutputToContain('Line 2: 01.301.00455 matches 2 MSO loans on 2023-03-30 (01.301.00455=2500000.00, 08.302.00455=35018958.00); picked 08.302.00455 (balance equals CSV outstanding).')
            ->expectsOutputToContain('Line 2: 0130100455 -> MSO 08.302.00455, not migrated (MSO).')
            ->expectsOutputToContain('Line 3: 3000010000000062 -> Fincloud 3000010000000062 (DWH).')
            ->expectsOutputToContain('Line 4: 0130100460 -> MSO 01.301.00460, migrated to Fincloud 3000010000000063 (DWH).')
            ->expectsOutputToContain('Imported 3 pre-go-live insurance receivable(s).')
            ->assertExitCode(Command::SUCCESS);

        $first = InsuranceReceivable::query()->where('customer_name', 'Customer One')->firstOrFail();
        $second = InsuranceReceivable::query()->where('customer_name', 'Customer Two')->firstOrFail();
        $third = InsuranceReceivable::query()->where('customer_name', 'Customer Three')->firstOrFail();

        $this->assertSame(InsuranceReceivable::ORIGIN_TYPE_LEGACY, $first->origin_type);
        $this->assertSame(InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED, $first->workflow_status);
        $this->assertSame(InsuranceReceivable::SYSTEM_STATUS_LEGACY_IMPORTED, $first->system_status);
        // Ambiguous MSO number resolved by balance the day before death; never migrated, so MSO data.
        $this->assertSame('0830200455', $first->loan_account_number);
        $this->assertSame('01.301.00455', $first->alt_number);
        $this->assertSame('FC-CIF-B', $first->cif_no);
        $this->assertSame('08100476', $first->cif_no_alt);
        $this->assertSame('85000000.00', $first->credit_limit);
        $this->assertSame('1', $first->collectability);
        $this->assertSame(0, $first->dpd);
        $this->assertSame('02', $first->product_id);
        $this->assertSame('Kresun Flat', $first->product_name);
        $this->assertSame('1000080000000335', $first->saving_account_for_loan_repayment);
        $this->assertSame('2019-03-19', $first->start_period?->toDateString());
        $this->assertSame('2025-03-19', $first->end_period?->toDateString());
        $this->assertSame('35018958.00', $first->loan_outstanding);
        $this->assertSame('35018958.00', $first->receivable_amount);
        $this->assertSame('0.00', $first->remaining_receivable_amount);
        $this->assertSame('2023-04-01', $first->receivable_formation_date?->toDateString());
        $this->assertSame(BranchOffice::query()->where('branch_code', '001')->value('id'), $first->branch_office_id);
        $this->assertSame(InsuranceCompany::query()->where('name', 'Taspen Life')->value('id'), $first->insurance_company_id);
        $this->assertSame(ClaimStatus::query()->where('name', ClaimStatus::LABELS[ClaimStatus::DEFAULT_CODE])->value('id'), $first->claim_status_id);
        $this->assertNull($first->created_by);

        $this->assertSame('3000010000000062', $second->loan_account_number);
        $this->assertSame('0130100457', $second->alt_number);
        $this->assertSame('CIF0002', $second->cif_no);
        $this->assertSame('ALT-CIF0002', $second->cif_no_alt);
        $this->assertSame('5', $second->collectability);
        $this->assertSame(120, $second->dpd);
        $this->assertSame('301', $second->product_id);
        $this->assertSame('Kredit Pegawai Aktif', $second->product_name);
        $this->assertSame('1000010000000189', $second->saving_account_for_loan_repayment);
        $this->assertSame('2023-10-30', $second->start_period?->toDateString());
        $this->assertSame('2028-10-30', $second->end_period?->toDateString());

        // MSO number of a migrated loan: identified in MSO, data from DWH.
        $this->assertSame('3000010000000063', $third->loan_account_number);
        $this->assertSame('CIF0003', $third->cif_no);
        // Comma decimals keep their cents; dots are thousand separators.
        $this->assertSame('10000000.85', $third->loan_outstanding);
        $this->assertSame('10000000.85', $third->receivable_amount);
        $this->assertSame('10000000.85', $third->remaining_receivable_amount);
        $this->assertSame('16826662.00', $second->receivable_amount);
        $this->assertSame('16826662.00', $second->remaining_receivable_amount);
        $this->assertSame('2023-05-31', $second->receivable_formation_date?->toDateString());
        $this->assertSame(0, $first->approvalRequests()->count());
    }

    public function test_missing_foreign_key_rolls_back_every_insert(): void
    {
        $this->seedMasters();

        $path = $this->csv([
            'cif;customer_name;loan_account_number;loan_alt_account_number;loan_outstanding;insurance_company;date_of_death;receivable_formation_date;original_receivable_amount;remaining_receivable_amount;claim_status;branch_office',
            'CIF0001;Customer One;0130100455;;35.018.958;TASPEN LIFE;2023-03-31;2023-04-01;35.018.958;5;ON PROSES;001',
            'CIF0002;Customer Two;3000010000000062;;16.826.662;MISSING INSURANCE;2025-05-26;2025-05-26;16.826.662;16.826.662;ON PROSES;001',
        ]);

        $this->artisan('insurance-receivables:import-legacy', ['path' => $path])
            ->assertExitCode(Command::FAILURE);

        $this->assertDatabaseCount('insurance_receivables', 0);
    }

    public function test_loan_missing_from_dwh_fails_the_whole_import(): void
    {
        $this->seedMasters();

        $path = $this->csv([
            'cif;customer_name;loan_account_number;loan_alt_account_number;loan_outstanding;insurance_company;date_of_death;receivable_formation_date;original_receivable_amount;remaining_receivable_amount;claim_status;branch_office',
            'X;Customer One;01.301.00455;01.301.00455;35.018.958;TASPEN LIFE;2023-03-31;2023-04-01;35.018.958;5;ON PROSES;001',
            'X;Customer Two;01.301.99999;01.301.99999;16.826.662;TASPEN LIFE;2025-05-26;2025-05-26;16.826.662;16.826.662;ON PROSES;001',
        ]);

        $this->artisan('insurance-receivables:import-legacy', ['path' => $path])
            ->expectsOutput('Line 3: loan not found in MSO: 01.301.99999')
            ->expectsOutput('Import failed; every row was rolled back.')
            ->assertExitCode(Command::FAILURE);

        $this->assertDatabaseCount('insurance_receivables', 0);
    }

    private function msoLoan(string $account, ?string $alternate, string $cif, string $plafon, string $start): void
    {
        DB::connection('mso')->table('data_kredit_master')->insert([
            'kre_rekening' => $account,
            'kre_alternatif' => $alternate,
            'kre_nasabah' => $cif,
            'kre_produk' => '02',
            'kre_plafon1' => $plafon,
            'kre_tabungan' => '08.102.00335',
            'kre_tgl_realisasi' => $start,
            'kre_tgl_jthtempo' => '2025-03-19',
        ]);
    }

    private function dwhLoan(string $account, string $alt, string $cif): void
    {
        DB::connection('dwh')->table('fincloud_loan_details')->insert([
            'account_no' => $account,
            'alt_no' => $alt,
            'cif_no' => $cif,
            'product_id' => '301 - Kredit Pegawai Aktif',
            'product_code' => '301',
            'installment_payment_account' => '1000010000000189 - DEBTOR',
            'credit_limit' => '100000000.000000',
            'collectability_bi' => 5,
            'dpd' => 120,
        ]);
        foreach (['2026-10-29' => '01/01/2020', '2026-10-30' => '30/10/2023'] as $asOf => $start) {
            DB::connection('dwh')->table('fincloud_eod_detail_outstanding_rekening_pinjaman')->insert([
                'as_of_date' => $asOf,
                'no_rekening' => $account,
                'no_cif_alt' => "ALT-{$cif}",
                'produk' => '301-Kredit Pegawai Aktif',
                'periode_mulai' => $start,
                'periode_akhir' => '30/10/2028',
            ]);
        }
    }

    private function seedMasters(): void
    {
        BranchOffice::create([
            'branch_code' => '001',
            'branch_name' => 'Cabang 001',
            'is_active' => true,
        ]);

        InsuranceCompany::create([
            'name' => 'Taspen Life',
            'claim_type' => InsuranceCompany::CLAIM_TYPE_AJK,
            'ckpn_weight' => '100',
            'is_active' => true,
        ]);

        ClaimStatus::create([
            'code' => ClaimStatus::DEFAULT_CODE,
            'name' => ClaimStatus::LABELS[ClaimStatus::DEFAULT_CODE],
            'is_default' => true,
            'is_terminal' => false,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function csv(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ir_legacy_origin_');

        file_put_contents($path, implode(PHP_EOL, $lines).PHP_EOL);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }
}
