<?php

namespace Tests\Feature;

use App\Actions\ClaimStatusChangeRequest\ApproveClaimStatusChangeRequestAction;
use App\Actions\ClaimStatusChangeRequest\CreateAndSubmitClaimStatusChangeFromReceivableAction;
use App\Filament\Resources\InsuranceReceivables\Pages\ListInsuranceReceivables;
use App\Models\BranchOffice;
use App\Models\CkpnAgeBucket;
use App\Models\ClaimFollowUp;
use App\Models\ClaimStatus;
use App\Models\InsuranceCompany;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\Ckpn\CkpnCalculationService;
use App\Services\InsuranceReceivable\ResolveClaimDocumentChecklist;
use Database\Seeders\BranchOfficeSeeder;
use Database\Seeders\CkpnAgeBucketSeeder;
use Database\Seeders\ClaimDocumentSeeder;
use Database\Seeders\ClaimStatusSeeder;
use Database\Seeders\InsuranceCompanySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Manual Book v1 Bab 8.3: monitoring reports as tabs on the claim list, with an XLSX download.
 */
class ManualBookMonitoringReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $kc;

    private User $staf;

    private User $manajer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-01 09:00:00'); // Monday
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->seed([
            BranchOfficeSeeder::class,
            InsuranceCompanySeeder::class,
            ClaimStatusSeeder::class,
            ClaimDocumentSeeder::class,
            RolePermissionSeeder::class,
            CkpnAgeBucketSeeder::class,
        ]);
        $this->company()->forceFill([
            'document_expiry_value' => 30,
            'document_expiry_unit' => InsuranceCompany::DAY_UNIT_CALENDAR,
            'reminder_interval_days' => 7,
            'reminder_last_day' => 28,
        ])->save();
        $this->kc = $this->user('branch_maker', '002');
        $this->staf = $this->user('insurance_maker', '000');
        $this->manajer = $this->user('insurance_approver', '000');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_semua_klaim_filters_by_submission_period(): void
    {
        $before = $this->claim(['submitted_at' => '2026-04-30 23:00:00']);
        $first = $this->claim(['submitted_at' => '2026-05-01 08:00:00']);
        $last = $this->claim(['submitted_at' => '2026-05-31 17:00:00']);
        $after = $this->claim(['submitted_at' => '2026-06-01 08:00:00']);

        $this->tab($this->staf, ListInsuranceReceivables::TAB_ALL)
            ->assertCanSeeTableRecords([$before, $first, $last, $after])
            ->filterTable('submission_period', ['from' => '2026-05-01', 'until' => '2026-05-31'])
            ->assertCanSeeTableRecords([$first, $last])
            ->assertCanNotSeeTableRecords([$before, $after]);
    }

    public function test_dokumen_belum_lengkap_lists_open_submitted_claims_with_age_reminders_and_expiry(): void
    {
        $open = $this->claim();
        $complete = $this->claim(['documents_completed_at' => '2026-05-25 10:00:00']);
        $expired = $this->claim(['documents_expired_at' => '2026-05-31 10:00:00']);
        $draft = $this->claim(['submitted_at' => null, 'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_DRAFT]);
        $cancelled = $this->claim(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_CANCELLED]);
        $open->documentReminders()->create(['reminder_day' => 7, 'sent_at' => '2026-05-28 08:00:00']);

        // Submitted 2026-05-21: 11 days old, last reminder day 7, next on day 14, expiry day 30.
        $this->tab($this->staf, ListInsuranceReceivables::TAB_DOCUMENTS_INCOMPLETE)
            ->assertCanSeeTableRecords([$open])
            ->assertCanNotSeeTableRecords([$complete, $expired, $draft, $cancelled])
            ->assertTableColumnVisible('outstanding_documents_count')
            ->assertTableColumnHidden('workflow_status')
            ->assertTableColumnStateSet('document_age_days', 11, $open)
            ->assertTableColumnStateSet('document_reminders_max_sent_at', '2026-05-28 08:00:00', $open)
            ->assertTableColumnStateSet('next_reminder_date', Carbon::parse('2026-06-04'), $open)
            ->assertTableColumnStateSet('document_expiry_date', Carbon::parse('2026-06-20'), $open)
            ->assertTableColumnStateSet('outstanding_documents_count', count(app(ResolveClaimDocumentChecklist::class)->handle($open)->missingDocuments), $open);
    }

    public function test_expiry_tab_includes_past_and_within_n_days_only(): void
    {
        $limit = InsuranceReceivable::DOCUMENT_EXPIRY_WARNING_DAYS;
        // Expiry is submitted + 30 calendar days.
        $atLimit = $this->claim(['submitted_at' => today()->addDays($limit - 30)->setTime(9, 0)]);
        $beyond = $this->claim(['submitted_at' => today()->addDays($limit + 1 - 30)->setTime(9, 0)]);
        $pastNotFlagged = $this->claim(['submitted_at' => today()->subDays(31)->setTime(9, 0)]);
        $flagged = $this->claim(['documents_expired_at' => '2026-05-31 10:00:00']);
        $completed = $this->claim(['submitted_at' => today()->subDays(40)->setTime(9, 0), 'documents_completed_at' => '2026-05-01 10:00:00']);

        $this->tab($this->staf, ListInsuranceReceivables::TAB_DOCUMENTS_EXPIRY)
            ->assertCanSeeTableRecords([$atLimit, $pastNotFlagged, $flagged])
            ->assertCanNotSeeTableRecords([$beyond, $completed])
            ->assertTableColumnStateSet('document_expiry_date', today()->addDays($limit), $atLimit)
            ->assertTableColumnStateSet('document_expiry_state', 'Mendekati', $atLimit)
            ->assertTableColumnStateSet('document_expiry_state', 'Lewat', $pastNotFlagged)
            ->assertTableColumnStateSet('document_expiry_state', 'Lewat', $flagged);
    }

    public function test_r5_k5_closed_claims_leave_the_document_tabs(): void
    {
        $open = $this->claim(['submitted_at' => today()->subDays(31)->setTime(9, 0)]);
        $closed = collect([InsuranceReceivable::CLAIM_LIFECYCLE_SELESAI, InsuranceReceivable::CLAIM_LIFECYCLE_DIBATALKAN])
            ->map(function (string $status): InsuranceReceivable {
                $claim = $this->claim(['submitted_at' => today()->subDays(31)->setTime(9, 0)]);
                $claim->forceFill(['claim_lifecycle_status' => $status])->saveQuietly();

                return $claim;
            })->all();

        foreach ([ListInsuranceReceivables::TAB_DOCUMENTS_INCOMPLETE, ListInsuranceReceivables::TAB_DOCUMENTS_EXPIRY] as $tab) {
            $this->tab($this->staf, $tab)
                ->assertCanSeeTableRecords([$open])
                ->assertCanNotSeeTableRecords($closed);
        }
    }

    public function test_approved_unpaid_tab_shows_decision_date_and_tat(): void
    {
        $unpaid = $this->claim(['insurance_company_id' => $this->company('PT ASURANSI JIWA RELIANCE')->id]);
        $paid = $this->claim();
        $pending = $this->claim();
        $this->decide($unpaid, ClaimStatus::APPROVED_CODE, '2026-04-01');
        $this->decide($paid, ClaimStatus::APPROVED_CODE, '2026-05-01');
        $paid->forceFill(['remaining_receivable_amount' => '0.00'])->save();
        $paid->refreshClaimLifecycleStatus();

        // Reliance: 30 working days from 2026-04-01.
        $this->tab($this->staf, ListInsuranceReceivables::TAB_APPROVED_UNPAID)
            ->assertCanSeeTableRecords([$unpaid])
            ->assertCanNotSeeTableRecords([$paid, $pending])
            ->assertTableColumnStateSet('latest_decision_date', Carbon::parse('2026-04-01'), $unpaid)
            ->assertTableColumnStateSet('payment_tat_due_date', Carbon::parse('2026-05-13'), $unpaid)
            ->assertTableColumnStateSet('payment_tat_status', InsuranceReceivable::PAYMENT_TAT_OVERDUE, $unpaid)
            ->filterTable('payment_tat_overdue')
            ->assertCanSeeTableRecords([$unpaid]);
    }

    public function test_receivable_age_tab_and_bucket_edges_match_ckpn(): void
    {
        $notFormed = $this->claim(['workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED, 'receivable_formation_date' => null]);
        $ages = [];

        foreach ([6 => '2025-12-01', 7 => '2025-11-01', 12 => '2025-06-01', 13 => '2025-05-01', 24 => '2024-06-01', 25 => '2024-05-01'] as $months => $date) {
            $ages[$months] = $this->claim(['receivable_formation_date' => $date]);
            $this->assertSame($months, $ages[$months]->receivableAgeMonths());
        }

        $ages[5] = $this->claim(['receivable_formation_date' => '2025-12-02']);
        $this->assertSame(5, $ages[5]->receivableAgeMonths());

        $this->tab($this->staf, ListInsuranceReceivables::TAB_RECEIVABLE_AGE)
            ->assertCanSeeTableRecords(array_values($ages))
            ->assertCanNotSeeTableRecords([$notFormed])
            ->assertTableColumnStateSet('receivable_age_months', 7, $ages[7]);

        $expected = ['1 - 6 bulan' => [5, 6], '7 - 12 bulan' => [7, 12], '13 - 18 bulan' => [13], '19 - 24 bulan' => [24], '> 24 bulan' => [25]];

        foreach ($expected as $bucketName => $months) {
            $bucket = CkpnAgeBucket::query()->where('name', $bucketName)->sole();
            $in = array_map(fn (int $month): InsuranceReceivable => $ages[$month], $months);
            $out = array_values(array_diff_key($ages, array_flip($months)));

            $this->tab($this->staf, ListInsuranceReceivables::TAB_RECEIVABLE_AGE)
                ->filterTable('receivable_age_bucket', $bucket->id)
                ->assertCanSeeTableRecords($in)
                ->assertCanNotSeeTableRecords($out);

            foreach ($months as $month) {
                $this->assertSame($bucket->id, CkpnCalculationService::ageBucketFor($month)->id, $bucketName);
            }
        }
    }

    public function test_rejected_tab_shows_follow_up_or_belum_ada(): void
    {
        $withFollowUp = $this->claim();
        $without = $this->claim();
        $approved = $this->claim();
        $this->decide($withFollowUp, ClaimStatus::REJECTED_CODE, '2026-05-10', 'Polis tidak aktif');
        $this->decide($without, ClaimStatus::REJECTED_CODE, '2026-05-12');
        $this->decide($approved, ClaimStatus::APPROVED_CODE, '2026-05-12');
        ClaimFollowUp::query()->create([
            'insurance_receivable_id' => $withFollowUp->id,
            'decision' => ClaimFollowUp::DECISION_EX_GRATIA,
            'reason' => 'Hubungan nasabah',
            'decision_date' => '2026-05-15',
            'status' => ClaimFollowUp::STATUS_SUBMITTED,
        ]);

        $this->tab($this->staf, ListInsuranceReceivables::TAB_REJECTED)
            ->assertCanSeeTableRecords([$withFollowUp, $without])
            ->assertCanNotSeeTableRecords([$approved])
            ->assertTableColumnStateSet('latest_decision_date', Carbon::parse('2026-05-10'), $withFollowUp)
            ->assertTableColumnStateSet('latest_decision_reason', 'Polis tidak aktif', $withFollowUp)
            ->assertTableColumnStateSet('follow_up_decision', 'Ex-Gratia', $withFollowUp)
            ->assertTableColumnStateSet('follow_up_status', 'Menunggu Approval', $withFollowUp)
            ->assertTableColumnStateSet('follow_up_decision_date', Carbon::parse('2026-05-15'), $withFollowUp)
            ->assertTableColumnStateSet('follow_up_decision', 'Belum ada', $without);
    }

    public function test_branch_user_sees_only_their_branch_in_tabs_and_download(): void
    {
        $own = $this->claim(['customer_name' => 'Debitur 002']);
        $other = $this->claim(['customer_name' => 'Debitur 003'], '003');

        $component = $this->tab($this->kc, ListInsuranceReceivables::TAB_RECEIVABLE_AGE)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$other]);

        $names = array_column($this->dataRows($this->download($component)), 2);
        $this->assertSame(['Debitur 002'], $names);
    }

    public function test_download_has_header_block_and_the_filtered_rows_with_tab_columns(): void
    {
        $kept = $this->claim(['customer_name' => '=HYPERLINK("x")', 'receivable_formation_date' => '2025-11-01', 'remaining_receivable_amount' => '2500.00']);
        $filteredOut = $this->claim(['receivable_formation_date' => '2026-05-01']);
        $bucket = CkpnAgeBucket::query()->where('name', '7 - 12 bulan')->sole();

        $component = $this->tab($this->staf, ListInsuranceReceivables::TAB_RECEIVABLE_AGE)
            ->filterTable('receivable_age_bucket', $bucket->id)
            ->assertCanNotSeeTableRecords([$filteredOut]);
        $rows = $this->rows($this->download($component));

        $this->assertSame(['Laporan', 'Umur piutang'], $rows[0]);
        $this->assertSame('Filter', $rows[1][0]);
        $this->assertStringContainsString('7 - 12 bulan', $rows[1][1]);
        $this->assertSame(['Dibuat oleh', $this->staf->name], $rows[2]);
        $this->assertSame(['Dibuat pada', '2026-06-01 09:00:00'], $rows[3]);
        // The reader skips the blank spacer row.
        $this->assertSame(
            ['Branch', 'Loan account', 'Customer', 'Nomor klaim', 'Insurance', 'Status piutang', 'Remaining', 'Tanggal piutang terbentuk', 'Umur piutang (bulan)', 'Nilai piutang', 'Total dibayar'],
            $rows[4],
        );

        $data = array_slice($rows, 5);
        $this->assertCount(1, $data);
        $this->assertSame(['002', $kept->loan_account_number, '=HYPERLINK("x")', '', 'TASPEN LIFE', 'Dibayar Sebagian', 2500], array_slice($data[0], 0, 7));
        $this->assertSame('2025-11-01', $data[0][7]->format('Y-m-d'));
        $this->assertSame([7, 10000, 7500], array_slice($data[0], 8));
    }

    public function test_download_requires_view_any(): void
    {
        $component = $this->tab($this->staf, ListInsuranceReceivables::TAB_ALL)->assertActionVisible('downloadReport');

        Role::findByName('insurance_maker')->revokePermissionTo('ViewAny:InsuranceReceivable');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staf->unsetRelation('roles')->unsetRelation('permissions');

        $component->assertActionHidden('downloadReport');
    }

    public function test_report_tabs_have_no_query_per_row(): void
    {
        $seed = function (): void {
            $claim = $this->claim();
            $claim->documentReminders()->create(['reminder_day' => 7, 'sent_at' => '2026-05-28 08:00:00']);
            $approved = $this->claim();
            $this->decide($approved, ClaimStatus::APPROVED_CODE, '2026-05-01');
            $rejected = $this->claim();
            $this->decide($rejected, ClaimStatus::REJECTED_CODE, '2026-05-01');
        };
        $queries = function (string $tab): int {
            $component = $this->tab($this->staf, $tab);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $component->call('$refresh');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $tabs = [
            ListInsuranceReceivables::TAB_DOCUMENTS_INCOMPLETE,
            ListInsuranceReceivables::TAB_DOCUMENTS_EXPIRY,
            ListInsuranceReceivables::TAB_APPROVED_UNPAID,
            ListInsuranceReceivables::TAB_RECEIVABLE_AGE,
            ListInsuranceReceivables::TAB_REJECTED,
        ];

        $seed();
        $one = array_map($queries, $tabs);
        $seed();
        $seed();
        $seed();

        $this->assertSame($one, array_map($queries, $tabs));
    }

    /** Review G1: plain text is exported literally, not run through strip_tags(). */
    public function test_review_g1_export_keeps_text_with_angle_brackets(): void
    {
        $rejected = $this->claim(['customer_name' => 'A <B> & C']);
        $this->decide($rejected, ClaimStatus::REJECTED_CODE, '2026-05-10', 'Polis <30 hari');

        $data = $this->dataRows($this->download($this->tab($this->staf, ListInsuranceReceivables::TAB_REJECTED)));

        $this->assertSame(['A <B> & C', 'Polis <30 hari'], [$data[0][2], $data[0][count($data[0]) - 4]]);
    }

    /** Review G1: datetime columns (last reminder) keep their time in the cell format. */
    public function test_review_g1_export_keeps_time_on_datetime_columns(): void
    {
        $open = $this->claim();
        $open->documentReminders()->create(['reminder_day' => 7, 'sent_at' => '2026-05-28 08:30:00']);
        $content = $this->download($this->tab($this->staf, ListInsuranceReceivables::TAB_DOCUMENTS_INCOMPLETE));
        $header = $this->rows($content)[4];
        $reminder = $this->dataRows($content)[0][array_search('Reminder terakhir', $header, true)];
        $this->assertSame('2026-05-28 08:30', $reminder->format('Y-m-d H:i'));

        $path = tempnam(sys_get_temp_dir(), 'report');
        file_put_contents($path, $content);
        $zip = new \ZipArchive;
        $zip->open($path);
        $styles = (string) $zip->getFromName('xl/styles.xml');
        $zip->close();
        unlink($path);
        $this->assertMatchesRegularExpression('/formatCode="[^"]*hh:mm/', $styles, 'Datetime columns need a format with the time.');
    }

    private function tab(User $user, string $tab): Testable
    {
        return Livewire::actingAs($user)->test(ListInsuranceReceivables::class)->set('activeTab', $tab);
    }

    private function download(Testable $component): string
    {
        $component->callAction('downloadReport');
        $download = $component->effects['download'] ?? null;
        $this->assertNotNull($download, 'Expected a file download.');

        return base64_decode($download['content']);
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'report').'.xlsx';
        file_put_contents($path, $content);
        $reader = new Reader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_map(fn ($cell): mixed => $cell->getValue(), $row->getCells());
            }

            break;
        }

        $reader->close();
        unlink($path);

        return $rows;
    }

    /**
     * @return list<list<mixed>>
     */
    private function dataRows(string $content): array
    {
        return array_slice($this->rows($content), 5);
    }

    private function decide(InsuranceReceivable $receivable, string $code, string $decisionDate, string $reason = 'Keputusan asuransi'): void
    {
        $request = app(CreateAndSubmitClaimStatusChangeFromReceivableAction::class)->handle($receivable->refresh(), $this->staf, [
            'to_claim_status_id' => ClaimStatus::query()->where('code', $code)->value('id'),
            'decision_date' => $decisionDate,
            'reason' => $reason,
        ]);
        app(ApproveClaimStatusChangeRequestAction::class)->handle($request, $this->manajer);
    }

    /** @param array<string, mixed> $attributes */
    private function claim(array $attributes = [], string $branchCode = '002'): InsuranceReceivable
    {
        $branch = BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail();

        return InsuranceReceivable::factory()->create([
            'branch_office_id' => $branch->id,
            'branch_code' => $branch->branch_code,
            'insurance_company_id' => $this->company()->id,
            'customer_name' => 'Debitur Uji',
            'date_of_death' => '2026-05-20',
            'death_document_condition' => InsuranceReceivable::DEATH_DOCUMENT_CONDITION_HOSPITAL,
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            'receivable_formation_date' => '2026-05-25',
            'receivable_amount' => '10000.00',
            'remaining_receivable_amount' => '10000.00',
            'contract_outstanding_amount' => '10000.00',
            'submitted_at' => '2026-05-21 09:00:00',
            'claim_number' => null,
            'created_by' => $this->kc->id,
            ...$attributes,
        ]);
    }

    private function company(string $name = 'TASPEN LIFE'): InsuranceCompany
    {
        return InsuranceCompany::query()->where('name', $name)->firstOrFail();
    }

    private function user(string $role, string $branchCode): User
    {
        $user = User::factory()->create([
            'branch_office_id' => BranchOffice::query()->where('branch_code', $branchCode)->firstOrFail()->id,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
