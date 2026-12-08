<?php

use App\Models\InsuranceReceivable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual Book 4.5-4.8 and 6.1: policy and claim numbers, registration, sent-to-insurer, insurer decision date, and the
 * stored Status Klaim. Existing rows are backfilled so UAT data reads the same as new data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_receivables', function (Blueprint $table) {
            $table->string('policy_number')->nullable()->after('insurance_company_id');
            $table->string('claim_number')->nullable()->after('policy_number');
            $table->timestamp('registered_at')->nullable()->after('documents_expired_at');
            $table->date('sent_to_insurer_at')->nullable()->after('registered_at');
            $table->string('claim_lifecycle_status')->default(InsuranceReceivable::CLAIM_LIFECYCLE_DRAFT)->after('workflow_status');

            $table->unique('claim_number', 'ir_claim_number_unique');
            $table->index('claim_lifecycle_status', 'ir_claim_lifecycle_status_index');
        });

        Schema::table('claim_status_change_requests', function (Blueprint $table) {
            $table->date('decision_date')->nullable()->after('reason');
        });

        // Approved decisions so far have only an approval time; it is the closest known decision date.
        DB::table('claim_status_change_requests')
            ->where('status', 'approved')
            ->whereNotNull('approved_at')
            ->whereNull('decision_date')
            ->update(['decision_date' => DB::raw('DATE(approved_at)')]);

        $this->backfillClaimNumbers();

        InsuranceReceivable::withTrashed()->chunkById(200, function ($receivables): void {
            foreach ($receivables as $receivable) {
                DB::table('insurance_receivables')
                    ->where('id', $receivable->id)
                    ->update(['claim_lifecycle_status' => $receivable->resolveClaimLifecycleStatus()]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('claim_status_change_requests', function (Blueprint $table) {
            $table->dropColumn('decision_date');
        });

        Schema::table('insurance_receivables', function (Blueprint $table) {
            $table->dropUnique('ir_claim_number_unique');
            $table->dropIndex('ir_claim_lifecycle_status_index');
            $table->dropColumn(['policy_number', 'claim_number', 'registered_at', 'sent_to_insurer_at', 'claim_lifecycle_status']);
        });
    }

    /**
     * A formed receivable that already has a cover letter was registered then: number it in first-letter order.
     */
    private function backfillClaimNumbers(): void
    {
        $firstLetters = DB::table('insurance_cover_letters')
            ->selectRaw('insurance_receivable_id, MIN(created_at) as first_letter_at')
            ->groupBy('insurance_receivable_id')
            ->orderBy('first_letter_at')
            ->orderBy('insurance_receivable_id')
            ->get();

        foreach ($firstLetters as $letter) {
            $receivable = InsuranceReceivable::withTrashed()->with('branchOffice')->find($letter->insurance_receivable_id);

            // A letter made before formation (allowed by the old flow) is not a registration.
            if ($receivable === null || filled($receivable->claim_number) || ! $receivable->isFormed()) {
                continue;
            }

            $registeredAt = Carbon::parse($letter->first_letter_at);
            DB::table('insurance_receivables')->where('id', $receivable->id)->update([
                'claim_number' => InsuranceReceivable::nextClaimNumber($receivable->claimBranchCode(), $registeredAt->year),
                'registered_at' => $registeredAt,
            ]);
        }
    }
};
