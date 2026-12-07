# Rencana Perbaikan — Audit End-to-End 2026-12-06

Status: **Fase 1–3 selesai dan di-commit**, ditambah lanjutan AV 2026-12-07. Semua sudah di-merge (fast-forward) ke `pre-prod` dan di-push ke `origin/pre-prod` pada 2026-12-07, full suite 352/352. Branch `fix/*` sudah dihapus.

| Bagian | Branch | Commit |
|---|---|---|
| Fase 1 — pembayaran piutang | `fix/audit-phase-1-receivable-payment` | `d4f2980` |
| Fase 2 — AV & ET | `fix/audit-phase-2-accounting-validation` | `6a30c5e` |
| Fase 3 — bersih-bersih + D15 | `fix/audit-phase-3-cleanup` | `98d0545`, `980bbf8` |
| Lanjutan AV: cek TRS sebelum repayment, Reject AV → Accounting follow-up | `fix/av-contract-outstanding-precheck` | `78ef007`, `804ff97` |

UAT setelah deploy: `php artisan migrate` (4 migration `2026_12_06_*`/`2026_12_07_*`) lalu seed ulang `RolePermissionSeeder`.

## 1. Ringkasan

Audit flow end-to-end (create → inquiry → approval cabang → RPA → AV → piutang terbentuk → ET → pembayaran → CKPN) menemukan dua kelompok masalah:

- **Jalur uang (blocker rilis):** ada jalur di mana Core sudah posting tapi aplikasi tidak mencatatnya, mencatat status yang salah, mengizinkan posting kedua, atau tidak punya jalan keluar.
- **Redundant / kode mati:** bersih-bersih tanpa mengubah perilaku.

Semua temuan jalur uang divalidasi silang oleh Codex (`gpt-6.2-sol`, reasoning high), lalu dibuktikan ulang dengan test.

## 2. Test pembukti (saat ini merah semua — target: hijau)

`tests/Feature/ReceivablePaymentReconciliationRiskTest.php`

| Test | Temuan |
|---|---|
| `test_unknown_gl_outcome_blocks_a_second_payment_for_the_same_receivable` | A1 |
| `test_maker_with_approver_role_cannot_post_own_payment_to_core` | A2 |
| `test_payment_posted_in_core_cannot_be_rejected_afterwards` | A2 lanjutan |
| `test_reject_during_core_call_does_not_orphan_a_posted_payment` | A4 |
| `test_late_core_failure_does_not_overwrite_a_rejection` | C5a |

`tests/Feature/AccountingValidationRecoveryRiskTest.php`

| Test | Temuan |
|---|---|
| `test_av_submitter_with_approver_role_cannot_post_repayment_via_retry` | C1 |
| `test_unknown_refund_outcome_blocks_rejecting_accounting_validation` | C2a |
| `test_reject_during_refund_call_does_not_orphan_a_posted_refund` | C2b |
| `test_malformed_post_repayment_inquiry_leaves_a_recovery_path` | C3 |
| `test_accounting_validation_survives_crossing_midnight_after_repayment_posted` | C4 |

Baseline yang wajib tetap hijau: `AccountingValidationInstallmentRepaymentTest`, `PostDeathAutodebitRefundTest`, `ReceivablePaymentTest`, `SecurityAuditRegressionTest` (39/39 per 2026-12-06), lalu full suite.

## 3. Keputusan

| # | Keputusan | Sumber |
|---|---|---|
| D1 | Resolve payment/refund yang nyangkut: role `accounting_approver` | User, 2026-12-06 |
| D2 | Bukti resolve: capture transaksi dari Core. **Default:** upload file wajib (gambar/PDF) + catatan wajib; disimpan seperti dokumen klaim (`DocumentsRelationManager`, disk `local`) | User + default |
| D3 | Snapshot Contract Outstanding beda tanggal bisnis → refresh otomatis. **Konsekuensi:** tanggal AV = hari approve, sesuai keputusan "klaim = contractual as-of AV". Refund idempoten per nomor jurnal, jadi aman di-rerun | User + memory |
| D4 | Maker-checker selalu lewat `ApprovalService::canActOnCurrentStep`, dicek **sebelum** call ke Core | Turunan audit |
| D5 | Belum production → status/konstanta/kode lama boleh dihapus penuh | Memory |
| D6 | Draft `INQUIRY_COMPLETED` yang auto-submit-nya gagal boleh di-Retry Inquiry | User, 2026-12-06 |
| D7 | Respons Core yang tidak membuktikan penolakan dianggap **unknown → rekonsiliasi**: kode 01, 06, 07, 10, 24, 87, kode kosong, HTTP non-2xx, error koneksi. Kode lain = gagal pasti. Berlaku di keempat jalur uang (pembayaran, top-up/refund GL, ET, repayment angsuran). Sumber: Mgate spec hal. 20–23 | User, 2026-12-06 |
| D8 | Request `processing` baru boleh di-resolve setelah 15 menit tanpa jawaban Core | User, 2026-12-06 |
| D9 | `super_admin` **tetap boleh** resolve (pengecualian maker-checker super_admin tetap berlaku) | User, 2026-12-06 |
| D10 | Tidak ada API inquiry transaksi berdasarkan reference/jurnal di Core. Bukti posting/tidak = capture manual | User, 2026-12-06 |
| D11 | Resolve `NOT_POSTED` baru boleh 15 menit setelah attempt dikirim, karena Core bisa masih memproses (kode 07). `POSTED` boleh langsung | User, 2026-12-06 |
| D12 | Temuan review yang sangat kecil kemungkinannya atau non-deterministik dilepas | User, 2026-12-06 |
| D13 | Idealnya satu user satu role | User, 2026-12-06 |
| D14 | Approval Queue bukan satu-satunya pintu approve; halaman detail tetap bisa approve | User, 2026-12-06 |
| D15 | Receivable dan claim status change request ditutup lewat Cancel saja, tidak bisa di-delete (super_admin juga tidak) | User, 2026-12-06 |

## 4. Fase 1 — Jalur pembayaran piutang ✅

Target: 5 test di `ReceivablePaymentReconciliationRiskTest` hijau. **Tercapai.** Ditambah 6 test resolve di `ReceivablePaymentResolutionTest`. Full suite 280/285; yang merah hanya 5 test risiko Fase 2.

Catatan implementasi:
- Dua test risiko (A2 lanjutan, C5) ditulis ulang karena pemicu lamanya sudah tertutup. Keduanya terbukti merah di kode lama.
- Permission baru `Resolve:ReceivablePaymentRequest` (untuk `accounting_approver`) **butuh `RolePermissionSeeder` dijalankan ulang** di DB lokal/UAT.
- File capture disimpan di disk `local`, folder `receivable-payment-resolutions/`, path-nya di `gl_to_gl_transactions.resolution_payload`. Belum ada tombol download (follow-up).

Hasil review Codex atas Fase 1 (7 masalah, dibuktikan di `ReceivablePaymentPhaseOneReviewRiskTest`) sudah diperbaiki di fase yang sama:
- Reject memakai lock eksekusi dan mengecek ulang status di row yang dikunci. Reject juga boleh untuk `validation_failed`/`gl_failed` selama tidak ada GL yang mungkin sudah posting.
- Eksekusi mengecek ulang status dan approval sebelum dispatch. Jawaban Core yang terlambat hanya menulis ke attempt aktif, tidak menimpa hasil resolve.
- `CoreBankingClient::isUnknownOutcome` (D7) dipakai bersama oleh keempat jalur. Sukses = HTTP 2xx + `00`.
- Resolve menyimpan konfirmasi + capture dulu, baru mencatat pembayaran. Capture wajib ada di disk dan folder yang benar. Stale 15 menit (D8). Mismatch payload dilewati untuk attempt yang sudah di-resolve `NOT_POSTED`.
- Fallback unique-constraint gagal aman. Approval Queue menampilkan `processing`/`reconciliation_required`.
- Review ulang Codex: diperbaiki jeda `NOT_POSTED` 15 menit (D11), `responseCode` kosong = ambigu (keempat jalur), dan test kode ambigu yang salah setup.
- Dilepas berdasarkan D12: form Resolve basi yang menyelesaikan attempt lain (butuh dua approver + retry selama modal terbuka); soft-delete receivable saat pembayaran terbuka (hanya super_admin); error handler menimpa status setelah lock 120 detik habis; baris GL yatim dari kode lama (belum production); capture berupa direktori (UI selalu mengunggah file); jawaban Core terlambat setelah resolve (butuh proses berhenti >15 menit).
- Full suite 306/311; yang merah hanya 5 test risiko Fase 2.

1. **Maker-checker sebelum Core (A2).** Ganti `ExecuteReceivablePaymentRequestAction::assertCanActOnApproval` dengan `ApprovalService::canActOnCurrentStep` di `prepareForExecution`. Hapus helper lokalnya.
2. **Status `processing` + hasil Core durable (A4, C5a, A2 lanjutan).**
   - Status baru `ReceivablePaymentRequest::STATUS_PROCESSING` (kolom string, tanpa migration). Diset di transaksi `prepareGlTransaction`, sebelum call ke Core.
   - Reject hanya untuk `SUBMITTED`, jadi otomatis menolak `processing`. Retry/approve tidak boleh masuk dari `processing`.
   - Begitu Core membalas, simpan hasil GL (SUCCESS / FAILED / UNKNOWN) di **transaksi sendiri**, lalu baru `recordPayment`. Polanya meniru `markRepaymentPostSucceeded`.
   - `markGlFailed` dan `recordPayment` hanya boleh mengubah request yang statusnya `processing`.
   - Kalau `recordPayment` gagal setelah GL sukses tersimpan, request pindah ke `RECONCILIATION_REQUIRED`, bukan kembali ke `SUBMITTED`.
3. **Blok request ganda (A1).** `RECONCILIATION_REQUIRED` dan `processing` ikut dihitung "open" di `SubmitReceivablePaymentRequestAction` dan di `ReceivablePaymentsRelationManager::canCreatePaymentRequest`.
4. **Flag rekonsiliasi tidak ikut rollback (C5b).** `markGlReconciliationRequired` saat payload berbeda dipindah keluar dari transaksi yang langsung throw.
5. **Flow resolve payment request (A1, D1, D2).**
   - Action baru `ResolveReceivablePaymentRequestAction`, hanya untuk request `RECONCILIATION_REQUIRED`.
   - Input: outcome (`POSTED` / `NOT_POSTED`), catatan wajib, file capture wajib.
   - `POSTED`: GL → resolved posted, catat `ReceivablePayment`, kurangi `remaining_receivable_amount`, request → `PAYMENT_RECORDED`, approval di-approve.
   - `NOT_POSTED`: GL → resolved not-posted (bisa retry), request → `GL_FAILED`.
   - UI: aksi "Resolve" di `ReceivablePaymentRequestsRelationManager`. Cek apakah Approval Queue adapter perlu ikut.
   - Test baru: dua outcome, permission, file wajib.
6. **Penyesuaian UI status.** Ada sekitar 26 rujukan status di Filament/Support/Services (badge, filter, dashboard, NeedsAttention) yang perlu dicek untuk `processing` dan `reconciliation_required`.

## 5. Fase 2 — Accounting Validation & ET ✅

Target: 5 test di `AccountingValidationRecoveryRiskTest` hijau. **Tercapai.** Full suite 325/325.

Catatan implementasi:
- Helper bersama `App\Support\CoreOutcomeResolution` (capture wajib, jeda `SETTLE_MINUTES` = 15 untuk `NOT_POSTED`). Resolve pembayaran piutang Fase 1 ikut memakainya; perilakunya tetap.
- Folder capture (disk `local`): `installment-repayment-resolutions/`, `gl-to-gl-resolutions/`, `early-termination-resolutions/`.
- **Migration baru**: kolom `journal_id` di `insurance_receivable_installment_repayment_attempts`. Accessor `journal_id` memakai kolom ini dulu, lalu `data.journalId` dari respons Core; nilai kosong dianggap tidak ada.
- Resolve repayment `POSTED`: catatan, capture, dan nomor jurnal wajib. Jurnal disimpan di attempt dalam transaksi resolve, sebelum refund. Repayment yang dikerjakan manual di Core mendapat attempt sendiri. Jurnal yang berbeda dari jurnal Core ditolak.
- Lock AV bersama (`ApproveAccountingValidationAction::whileLocked`, TTL 300 detik) dipakai approve AV, Retry, Resolve repayment, resolve refund, Reject, dan Return.
- `NOT_POSTED` untuk repayment (`ResolveInstallmentRepaymentAction`) dan ET (`ResolveEarlyTerminationNotPostedAction`, tombol baru di System). Retry setelah `NOT_POSTED` tidak lagi dibandingkan dengan payload attempt lama (repayment, ET, GL), mengikuti pola Fase 1.
- Refund post-death di-resolve lewat `ResolveEarlyTerminationTopUpReconciliationAction` (namanya tetap). Capture sekarang wajib untuk top-up ET juga.
- Hasil review Codex (6 temuan, dibuktikan di `AccountingValidationRecoveryRiskTest`, `EarlyTerminationActionTest`, `EarlyTerminationManualResolutionTest`) sudah diperbaiki:
  - R1: refund yang masih menunggu rekonsiliasi memblok AV walaupun histori TRS hasil refresh tidak lagi memuat jurnalnya.
  - R2: repayment `00` tanpa jurnal masuk `VERIFICATION_FAILED_AFTER_EXECUTION` dan di-resolve dengan jurnal.
  - R3: retry setelah `NOT_POSTED` tidak macet walaupun nominal atau pokok berubah.
  - R5: resolve refund wajib maker-checker AV dan lock AV.
  - R6: resolve ET `POSTED` (kode 77) atas attempt ambigu wajib capture dan catatan. Untuk kasus itu Approval Queue tidak menampilkan approve; resolve dilakukan dari halaman receivable.
- Dilepas berdasarkan D12: R4, yaitu proses mati di tengah call Core sehingga attempt nyangkut `PROCESSING`/`PENDING` (non-deterministik). `markRepaymentPostSucceeded` tetap dipindah ke dalam `try`. Varian R1 berupa nominal refund yang sudah posting berubah di TRS juga dilepas.


0. **Prioritas: resolve repayment angsuran wajib nomor jurnal Core (Codex re-review #4).** Repayment ambigu (07, tanpa jurnal) yang di-resolve membuat proses refund tidak mengenali jurnal itu sebagai milik bank, sehingga uang OPER bisa ikut di-refund ke debitur. Resolver wajib mengisi nomor jurnal repayment dari capture Core, dan nomor itu disimpan di attempt sebelum refund berjalan.
1. **Maker-checker sebelum Core (C1, A3).**
   - `RetryInstallmentRepaymentAction` dan `ResolveInstallmentRepaymentAction`: ganti `assertCanActOnApproval` lokal dengan `ApprovalService::canActOnCurrentStep`, dicek sebelum repayment/refund.
   - `ResolveEarlyTerminationManuallyAction`: `completeManualVerificationApproval` diganti `ApprovalService::approveCurrentStep`. Tambah test merah dulu (pola A2).
2. **Reject/return memperhitungkan refund (C2a, C2b).**
   - Guard di `RejectInsuranceReceivableApprovalAction` dan `ReturnInsuranceReceivableApprovalAction` diperluas: tolak kalau ada GL `PURPOSE_POST_DEATH_AUTODEBIT_REFUND` yang pending, unknown, sukses, atau butuh rekonsiliasi.
   - Untuk race: lock bersama dengan alur approve AV, mirip lock `accounting-installment-repayment`, atau penanda "AV sedang diproses" yang dicek oleh reject/return. Pilih yang paling kecil setelah membaca alurnya.
3. **Repayment tidak nyangkut `PROCESSING` (C3).** Setelah `markRepaymentPostSucceeded`, kegagalan apa pun di verifikasi (parse `loanOutStanding`, exception) wajib berakhir di `VERIFICATION_FAILED_AFTER_EXECUTION`, yang bisa di-resolve.
4. **Refresh snapshot lintas hari (C4, D3).** Di `PrepareAccountingValidationContractOutstandingAction`, kalau tanggal snapshot ≠ hari ini, ambil ulang Contract Outstanding dan timpa snapshot, bukan throw. Catat stage log `contract_outstanding_snapshot_refreshed` (tanggal lama → baru). Validasi ke Fincloud tetap jalan.
5. **Jalan keluar bila Core terbukti tidak posting (Codex re-review #5).** D7 membuat lebih banyak ET dan repayment angsuran masuk rekonsiliasi. Tambahkan resolve `NOT_POSTED` (dengan capture, jeda D11) yang membuka retry, pola yang sama dengan pembayaran piutang.
6. **Resolve refund yang nyangkut (A5, D1, D2).** Perluas `ResolveEarlyTerminationTopUpReconciliationAction`, atau buat action kecil terpisah, supaya `PURPOSE_POST_DEATH_AUTODEBIT_REFUND` bisa di-resolve `POSTED`/`NOT_POSTED` dengan capture + catatan. Tambah test.
7. **Retry Inquiry untuk draft yang auto-submit-nya gagal (D6).** Izinkan `canRetryInquiry()` untuk draft/returned `INQUIRY_COMPLETED` tanpa approval aktif.
8. **Status ET atomik (#4).** Pindahkan `system_status`, `early_termination_executed_at`, dan clear error dari `ExecuteEarlyTerminationJob` ke transaksi sukses di `ExecuteEarlyTerminationAction`, lalu hapus penulisan di job. Stage log boleh tetap di job.

## 6. Fase 3 — Bersih-bersih (tanpa perubahan perilaku) ✅

Full suite 324/324. Jumlahnya turun satu karena test submit manual dihapus; akun AGF sudah dicakup test auto-submit.

Catatan implementasi:
- Test legacy origin sekarang memakai `AutoSubmitInsuranceReceivableForInitialApprovalAction`.
- Migration `2026_12_06_000002` menghapus permission `SubmitForApproval:InsuranceReceivable` di DB yang sudah di-seed, mengikuti pola `drop_ckpn_journaling`.
- Index unik lama untuk `early_termination_repayment_top_up` sudah di-drop oleh migration `2026_07_13`. Baris GL lama dengan purpose itu, kalau ada di DB UAT, tidak disentuh.
- Fixture `EarlyTerminationRepaymentPreflightTest` dan `SecurityAuditRegressionTest` memakai purpose contract top-up.
- Langkah 6: `ApproveAccountingValidationAction::finishAfterRepayment` dipakai approve AV, Retry Repayment, dan Resolve Repayment.


1. Hapus `SubmitInsuranceReceivableForApprovalAction`, policy `submitForApproval`, dan permission `SubmitForApproval:InsuranceReceivable` di seeder. Pindahkan test `InsuranceReceivableApprovalWorkflowTest:103` dan `InsuranceReceivableOriginTest:82` ke `AutoSubmit…`.
2. Hapus `RecordReceivablePaymentAction` dan test-nya (`ReceivablePaymentTest:~292`).
3. Hapus `ExecuteEarlyTerminationRepaymentTopUpAction::handle()`.
4. Hapus `GlToGlTransaction::PURPOSE_EARLY_TERMINATION_REPAYMENT_TOP_UP` beserta 3 rujukannya dan fixture `EarlyTerminationRepaymentPreflightTest`. Ini sekaligus menutup C6.
5. Hapus blok `remaining_receivable_amount` di `InsuranceReceivableObserver::saving`, **hanya** kalau full suite tetap hijau. Blok contract-outstanding di atasnya tetap.
6. Satukan contract outstanding → refund → approve (#6) di satu method bersama. Dikerjakan setelah Fase 1–2 stabil.

## 7. Masih terbuka (tidak memblok Fase 1–2)

1. ~~Recovery auto-submit gagal~~ → diputuskan (D6), masuk Fase 2.
2. ~~Multi-role maker+approver~~ → diputuskan (D13): idealnya satu user satu role. Belum dipaksakan di `UserForm`; maker-checker D4 tetap menjadi pengaman uangnya.
3. ~~Approval Queue satu-satunya pintu approve (#11)~~ → diputuskan (D14): tidak. Approve tetap bisa dari halaman detail.
4. ~~Delete vs Cancel (#12)~~ → diputuskan (D15): receivable dan claim status change request hanya bisa ditutup lewat Cancel. Delete, restore, dan force delete dihapus dari UI, policy, dan permission (migration `2026_12_06_000003`). Baris yang sudah soft-delete tetap tersembunyi. Workpaper CKPN tetap punya Delete.

## 8. Protokol kerja

- Branch terpisah dari `pre-prod` per fase. Commit hanya atas permintaan user.
- Sebelum **setiap** `php artisan test`: `test ! -f bootstrap/cache/config.php && php artisan test …`. Tidak menyentuh DB lokal/prod. Query read-only hanya bila diizinkan.
- Urutan per langkah: test merah → perubahan minimal → test target hijau → baseline hijau → full suite di akhir fase.
- Lapor ke user di akhir tiap fase sebelum lanjut.
