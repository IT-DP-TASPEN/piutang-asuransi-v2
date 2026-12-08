// Screenshot spec. {id} placeholders come from ids.php (rec:<loan account>, wp:<branch code>, ins:<insurer name>, csr, adj).
// Steps: click (button/link/menu item by exact name), clickText (any exact text, e.g. a tab), fill [label, value],
// row [text in a table row, button name in that row].
// full: true = full-page shot; otherwise the 1440x900 viewport (use it for modals and dropdowns).
const R = (acc) => `/admin/insurance-receivables/{rec:${acc}}`;
const MAIN = '3010010000000065'; // formed + ET executed, Dokumen Lengkap, registered (cover letter); decision waiting for Manajer Asuransi
const AT_BM = '3010010000000073'; // waiting branch approver
const AT_BIZM = '3010010000000198'; // waiting Staf Bisnis (verify)
const AT_BIZ = '3010010000000099'; // waiting Manajer Bisnis
const INCOMPLETE = '3010010000000206'; // waiting Staf Asuransi; documents incomplete (missing/rejected/pending), reminder sent
const AT_INS = '3010010000000081'; // waiting Manajer Asuransi; Dokumen Lengkap declaration waiting too
const AT_IT = '3010010000000107'; // waiting Staf IT (collectability + OPER confirmation)
const AT_ITA = '3010010000000214'; // waiting Asmen IT
const AT_ACCM = '3010010000000222'; // waiting Staf Keuangan (verify)
const AT_ACC = '3010010000000115'; // waiting accounting approver
const ET_FAILED = '3010010000000123'; // automatic Early Termination failed
const RETURNED = '3010010000000131'; // returned to branch maker
const FAILED = '3010010000000149'; // inquiry failed
const PAID = '3010010000000156'; // claim approved, partly paid, open payment request
const UNPAID = '3010010000000263'; // approved by insurer, unpaid, past payment TAT
const REJECTED = '3010010000000255'; // Ditolak by insurer, Ex-Gratia approved (Proses Ex-Gratia)
const RELIANCE = '{ins:PT ASURANSI JIWA RELIANCE}';

export default [
  // 00 — common
  { file: '00-login', user: 'guest', url: '/admin/login' },
  { file: '00-dashboard', user: 'test', url: '/admin', full: true },
  { file: '00-approval-queue', user: 'test', url: '/admin/approval-queue', full: true },
  // Monitoring report tabs (Manual Book 8.3)
  { file: '00-report-docs-incomplete', user: 'test', url: '/admin/insurance-receivables', full: true, steps: [{ clickText: 'Dokumen belum lengkap', wait: 1000 }] },
  { file: '00-report-docs-expiry', user: 'test', url: '/admin/insurance-receivables', full: true, steps: [{ clickText: 'Mendekati/lewat kedaluwarsa', wait: 1000 }] },
  { file: '00-report-approved-unpaid', user: 'test', url: '/admin/insurance-receivables', full: true, steps: [{ clickText: 'Disetujui belum dibayar', wait: 1000 }] },
  { file: '00-report-age', user: 'test', url: '/admin/insurance-receivables', full: true, steps: [{ clickText: 'Umur piutang', wait: 1000 }] },
  { file: '00-report-rejected', user: 'test', url: '/admin/insurance-receivables', full: true, steps: [{ clickText: 'Ditolak & tindak lanjut', wait: 1000 }] },

  // 01 — Branch Maker
  { file: '01-dashboard', user: 'maker_002', url: '/admin' },
  { file: '01-list', user: 'maker_002', url: '/admin/insurance-receivables', full: true },
  { file: '01-create', user: 'maker_002', url: '/admin/insurance-receivables/create', steps: [{ fill: ['Loan account number', MAIN] }, { fill: ['Nomor Polis/Sertifikat', 'POL/TSP/2023/00065'] }] },
  { file: '01-view-failed', user: 'maker_002', url: R(FAILED), steps: [{ click: 'System' }] },
  { file: '01-view-returned', user: 'maker_002', url: R(RETURNED), full: true },
  { file: '01-timeline', user: 'maker_002', url: R(RETURNED), full: true, steps: [{ clickText: 'Stage timeline' }] },
  { file: '01-checklist', user: 'maker_002', url: R(RETURNED), full: true, steps: [{ clickText: 'Checklist dokumen klaim' }] },
  { file: '01-upload', user: 'maker_002', url: R(RETURNED), steps: [{ clickText: 'Checklist dokumen klaim' }, { click: 'Unggah ulang', wait: 800 }] },
  { file: '01-edit', user: 'maker_002', url: `/admin/insurance-receivables/{rec:${RETURNED}}/edit`, full: true },
  { file: '01-doc-rejected', user: 'maker_002', url: R(INCOMPLETE), full: true, steps: [{ clickText: 'Checklist dokumen klaim' }] },

  // 02 — Branch Approver
  { file: '02-queue', user: 'approver_002', url: '/admin/approval-queue', full: true },
  { file: '02-queue-details', user: 'approver_002', url: '/admin/approval-queue', steps: [{ click: 'Details', wait: 800 }] },
  { file: '02-view', user: 'approver_002', url: R(AT_BM), steps: [{ click: 'Approval' }] },
  { file: '02-approve', user: 'approver_002', url: R(AT_BM), steps: [{ click: 'Approval' }, { click: 'Approve', wait: 800 }] },
  { file: '02-return', user: 'approver_002', url: R(AT_BM), steps: [{ click: 'Approval' }, { click: 'Return', wait: 800 }] },

  // 03 — Insurance Approver (Manajer Asuransi)
  { file: '03-queue', user: 'insurance_approver', url: '/admin/approval-queue', full: true },
  { file: '03-view', user: 'insurance_approver', url: R(AT_INS), steps: [{ click: 'Approval' }] },
  { file: '03-docs-complete', user: 'insurance_approver', url: '/admin/approval-queue', steps: [{ row: ['Dokumen Lengkap', 'Details'], wait: 800 }, { scroll: 'Approval Request' }] },

  // 04 — Business Approver (Manajer Bisnis)
  { file: '04-queue', user: 'business_approver', url: '/admin/approval-queue', full: true },
  { file: '04-view', user: 'business_approver', url: R(AT_BIZ), steps: [{ click: 'Approval' }] },
  // Decisions moved to Manajer Asuransi (Manual Book 4.6); kept under the old name, shot as insurance_approver.
  { file: '04-claim-status', user: 'insurance_approver', url: R(MAIN), steps: [{ clickText: 'Pending claim status update' }, { click: 'Claim Status' }] },
  { file: '04-csr-list', user: 'business_approver', url: '/admin/claim-status-change-requests', full: true },

  // 05 — IT (Staf IT, Asmen IT)
  { file: '05-dashboard', user: 'it_maker', url: '/admin', full: true },
  { file: '05-view', user: 'it_maker', url: R(AT_IT), steps: [{ click: 'System' }] },
  { file: '05-confirm', user: 'it_maker', url: R(AT_IT), steps: [{ click: 'System' }, { click: 'Confirm Collectability & OPER Change', wait: 800 }] },
  { file: '05-api-logs', user: 'it_maker', url: '/admin/api-integration-logs', full: true },
  { file: '05-it-approve', user: 'it_approver', url: R(AT_ITA), steps: [{ click: 'Approval' }] },

  // 06 — Accounting Maker
  { file: '06-dashboard', user: 'accounting_maker', url: '/admin', full: true },
  { file: '06-validation', user: 'accounting_maker', url: R(AT_ACCM), steps: [{ click: 'Approval' }] },
  { file: '06-payments', user: 'accounting_maker', url: R(PAID), full: true, steps: [{ clickText: 'Payments' }] },
  { file: '06-payment-create', user: 'accounting_maker', url: R(UNPAID), steps: [{ clickText: 'Payments' }, { click: 'Create Receivable Payment', wait: 800 }] },
  { file: '06-ckpn-list', user: 'accounting_maker', url: '/admin/ckpn-workpapers', full: true },
  { file: '06-ckpn-create', user: 'accounting_maker', url: '/admin/ckpn-workpapers', steps: [{ click: 'Create CKPN Workpapers', wait: 800 }] },
  { file: '06-ckpn-view', user: 'accounting_maker', url: '/admin/ckpn-workpapers/{wp:002}', full: true },
  { file: '06-ckpn-submit', user: 'accounting_maker', url: '/admin/ckpn-workpapers/{wp:002}', steps: [{ click: 'Workpaper' }] },
  { file: '06-ckpn-adjust', user: 'accounting_maker', url: '/admin/ckpn-workpapers/{wp:002}', steps: [{ clickText: 'CKPN items' }, { click: 'Request CKPN Adjustment', wait: 800 }] },
  { file: '06-ckpn-nominative', user: 'accounting_maker', url: '/admin/ckpn-workpapers', steps: [{ click: 'Download Nominatif CKPN', wait: 800 }] },
  { file: '06-adjustments', user: 'accounting_maker', url: '/admin/ckpn-adjustments', full: true },

  // 07 — Accounting Approver
  { file: '07-queue', user: 'accounting_approver', url: '/admin/approval-queue', full: true },
  { file: '07-validation', user: 'accounting_approver', url: R(AT_ACC), steps: [{ click: 'Approval' }] },
  { file: '07-validation-approve', user: 'accounting_approver', url: R(AT_ACC), steps: [{ click: 'Approval' }, { click: 'Approve', wait: 800 }] },
  { file: '07-et-failed', user: 'accounting_approver', url: R(ET_FAILED), steps: [{ click: 'System' }] },
  { file: '07-et-resolve', user: 'accounting_approver', url: R(ET_FAILED), steps: [{ click: 'System' }, { click: 'Verify & Resolve Early Termination', wait: 800 }] },
  { file: '07-payment-requests', user: 'accounting_approver', url: R(PAID), full: true, steps: [{ clickText: 'Payment requests' }] },
  { file: '07-ckpn-approve', user: 'accounting_approver', url: '/admin/ckpn-workpapers/{wp:003}', steps: [{ click: 'Approval' }] },
  { file: '07-adjustment', user: 'accounting_approver', url: '/admin/ckpn-workpapers/{wp:002}', full: true, steps: [{ clickText: 'CKPN adjustments', wait: 2000 }] },

  // 08 — Business Maker (Staf Bisnis). Claim status, cover letter: moved to Staf Asuransi (Manual Book 4.5–4.6);
  // kept under the old names, shot as insurance_maker.
  { file: '08-verify', user: 'business_maker', url: R(AT_BIZM), steps: [{ click: 'Approval' }] },
  { file: '08-claim-status', user: 'insurance_maker', url: R(PAID), steps: [{ click: 'Claim Status' }] },
  { file: '08-claim-status-modal', user: 'insurance_maker', url: R(PAID), steps: [{ click: 'Claim Status' }, { click: 'Update Claim Status', wait: 800 }] },
  { file: '08-cover-letters', user: 'insurance_maker', url: R(MAIN), full: true, steps: [{ clickText: 'Cover letters' }] },
  { file: '08-cover-generate', user: 'insurance_maker', url: `/admin/insurance-receivables/{rec:${ET_FAILED}}`, steps: [{ clickText: 'Cover letters' }, { click: 'Generate / reuse letter', wait: 800 }] },
  { file: '08-csr-list', user: 'business_maker', url: '/admin/claim-status-change-requests', full: true },

  // 09 — Auditor
  { file: '09-dashboard', user: 'auditor', url: '/admin', full: true },
  { file: '09-view', user: 'auditor', url: R(MAIN), full: true },

  // 10 — Super Admin
  { file: '10-users', user: 'test', url: '/admin/users', full: true },
  { file: '10-user-create', user: 'test', url: '/admin/users/create', full: true },
  { file: '10-insurance-companies', user: 'test', url: '/admin/insurance-companies', full: true },
  { file: '10-insurer-reminder-config', user: 'test', url: `/admin/insurance-companies/${RELIANCE}/edit`, full: true },
  { file: '10-doc-requirements', user: 'test', url: '/admin/claim-document-requirements', full: true },
  { file: '10-roles', user: 'test', url: '/admin/shield/roles', full: true },
  { file: '10-ckpn-param-changes', user: 'test', url: '/admin/ckpn-parameter-changes', full: true },

  // 11 — Insurance Maker (Staf Asuransi)
  { file: '11-queue', user: 'insurance_maker', url: '/admin/approval-queue', full: true },
  { file: '11-doc-verify', user: 'insurance_maker', url: R(INCOMPLETE), full: true, steps: [{ clickText: 'Checklist dokumen klaim' }] },
  { file: '11-doc-reject', user: 'insurance_maker', url: R(INCOMPLETE), steps: [{ clickText: 'Checklist dokumen klaim' }, { click: 'Tolak', wait: 800 }] },
  { file: '11-follow-up', user: 'insurance_maker', url: R(REJECTED), full: true, steps: [{ clickText: 'Tindak lanjut klaim ditolak' }] },
  { file: '11-follow-up-complete', user: 'insurance_maker', url: R(REJECTED), steps: [{ clickText: 'Tindak lanjut klaim ditolak' }, { click: 'Catat hasil Ex-Gratia', wait: 800 }] },
];
