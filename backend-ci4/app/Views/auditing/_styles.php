<?php /* Auditing screens (owner page and staff screens). Inline like reports.php; same table look as Reports (B2). */ ?>
<style>
/* Every Auditing screen sits in .au-page. Screen-reader-only labels (.visually-hidden: position absolute,
   no top/left) would otherwise be placed relative to the whole page, at their row's place in the list:
   on a long count (131 items) the page became taller than the window and scrolling past the end slid
   the green header and the sidebar away, leaving a blank area (as in B1). Anchored here, they stay
   inside the content area and only .main-scroll scrolls. */
.au-page { position: relative; }
.au-tabs { display: flex; gap: 4px; margin-bottom: 16px; border-bottom: 1px solid #dcdad2; flex-wrap: wrap; }
.au-tab { padding: 10px 18px; font-size: 14px; font-weight: 500; color: #3A4030; text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; border-radius: 8px 8px 0 0; }
.au-tab:hover { color: #1F2617; background: #F2F0EA; }
.au-tab:focus-visible { outline: 2px solid #4b6a3f; outline-offset: 2px; }
.au-tab.active { color: #1F2617; font-weight: 600; border-bottom-color: #4b6a3f; }
/* The filter row (same as Reports) */
.rp-filter { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; margin-bottom: 16px; }
.rp-filter .btn { display: inline-flex; align-items: center; gap: 7px; height: 40px; white-space: nowrap; flex-shrink: 0; }
.rp-exports { display: flex; gap: 10px; flex-wrap: wrap; margin-left: auto; }
.btn.rp-btn-secondary { padding: 0 16px; border: 1px solid #D6D2C6; border-radius: 10px; background: #fff; color: #1F2617; font-size: 14px; font-weight: 500; }
.au-item { min-width: 280px; flex: 0 1 330px; }
.au-item-box { position: relative; }
.au-item-box i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #4b6a3f; }
.au-item-box input { width: 100%; height: 40px; padding: 0 12px 0 34px; font-size: 14px; border: 1px solid #D6D2C6; border-radius: 10px; background: #fff; }
/* Cards and tables */
.au-panel { background: #fff; border: 1px solid #E3E0D7; border-radius: 12px; padding: 18px 20px 20px; margin-bottom: 16px; }
.au-head { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 10px 16px; margin-bottom: 12px; }
.au-title { margin: 0; font-size: 14px; color: #5C6152; }
.au-title strong { color: #1F2617; font-weight: 600; }
.au-sub { margin: 2px 0 0; font-size: 13px; color: #5C6152; }
.data-table.au-table { font-size: 13px; width: 100%; }
.data-table.au-table th { --th-bg: #F4F2EC; padding: 10px; font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; border-bottom: 1px solid #E3E0D7; white-space: nowrap; }
.data-table.au-table td { padding: 9px 10px; border-bottom-color: #EEEBE4; vertical-align: middle; }
.au-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.au-table th.num { text-align: right; }
.data-table.au-table tr.au-forward td { background: #F4F2EC; font-weight: 500; color: #1F2617; }
.data-table.au-table tr.au-total td { font-weight: 700; color: #1F2617; border-bottom: 0; }
.au-muted { color: #8a8d7e; }
.au-note { background: #F4F2EC; border-radius: 10px; padding: 10px 14px; font-size: 13px; color: #5C6152; margin-top: 12px; }
.au-warn { background: #FEF6E0; border: 1px solid #F3DFA2; border-radius: 10px; padding: 10px 14px; font-size: 13px; color: #6B4E00; margin: 10px 0; }
.au-bad { background: #FDE8E8; border: 1px solid #F5C2C2; border-radius: 10px; padding: 10px 14px; font-size: 13px; color: #8A1C1C; margin: 10px 0; }
.au-ok { color: #2F5A27; }
.au-badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 500; line-height: 18px; white-space: nowrap; background: #EEEBE4; color: #3A4030; }
.au-badge.t-RESTOCK { background: #E3ECFA; color: #1F4E8C; }
.au-badge.t-RETURN { background: #E4EFDF; color: #2F5A27; }
.au-badge.t-STOCK_COUNT { background: #FEF3D6; color: #7A5A00; }
.au-badge.t-DAMAGED_LOST, .au-badge.t-SALE_VOID { background: #FDE8E8; color: #8A1C1C; }
.au-badge.s-Draft { background: #EEEBE4; color: #3A4030; }
.au-badge.s-Reasons, .au-badge.s-Pending { background: #FEF3D6; color: #7A5A00; }
.au-badge.s-Approved, .au-badge.s-Applied { background: #E4EFDF; color: #2F5A27; }
.au-badge.s-Rejected { background: #FDE8E8; color: #8A1C1C; }
.au-reject-note { display: block; font-size: 12px; color: #5C6152; margin-top: 4px; }
.au-late { color: #A0392B; font-size: 12px; }
.au-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; height: 40px; padding: 0 18px; border-radius: 10px; font-size: 14px; font-weight: 600; }
.au-btn-light { border: 1px solid #D6D2C6; background: #fff; color: #1F2617; font-weight: 500; }
.au-btn-light:hover { background: #F7F5F0; color: #1F2617; }
.au-btn-danger { border: 1px solid #E5B3B3; background: #fff; color: #8A1C1C; font-weight: 500; }
.au-btn-danger:hover { background: #FDF3F3; color: #8A1C1C; }
.au-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: center; gap: 10px; margin-top: 14px; }
.au-progress { margin-right: auto; font-size: 13px; color: #5C6152; }
/* Stock count */
.au-chips { display: flex; flex-wrap: wrap; gap: 8px; margin: 4px 0 12px; }
.au-chip { height: 32px; padding: 0 14px; border-radius: 999px; border: 1px solid #D6D2C6; background: #fff; color: #1F2617; font-size: 13px; }
.au-chip.on { background: #26301C; border-color: #26301C; color: #fff; }
.au-chip:focus-visible { outline: 2px solid #4b6a3f; outline-offset: 2px; }
.au-blind { display: flex; gap: 10px; align-items: center; background: #F4F2EC; border: 1px solid #E3E0D7; border-radius: 10px; padding: 10px 14px; font-size: 13px; color: #3A4030; margin-bottom: 12px; }
.au-count-input { width: 82px; height: 36px; padding: 0 10px; text-align: right; border: 1px solid #D6D2C6; border-radius: 8px; font-variant-numeric: tabular-nums; }
.au-reason-input { width: 100%; min-width: 180px; height: 34px; padding: 0 10px; border: 1px solid #D6D2C6; border-radius: 8px; font-size: 13px; }
.au-reason-input.missing { border-color: #C0392B; }
.au-search { width: 100%; max-width: 320px; height: 36px; padding: 0 12px; border: 1px solid #D6D2C6; border-radius: 8px; font-size: 13px; margin-bottom: 10px; }
.au-start { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
.au-start select { height: 40px; border: 1px solid #D6D2C6; border-radius: 10px; padding: 0 10px; font-size: 14px; }
.au-btn.au-btn-sm { height: 34px; padding: 0 14px; font-size: 13px; white-space: nowrap; }
.au-table th.au-act, .au-table td.au-act { text-align: right; white-space: nowrap; width: 1%; }
.au-count-no { color: #1F2617; font-weight: 600; }
.au-turn { font-size: 13px; white-space: nowrap; }
.au-save-state { display: block; min-height: 16px; margin-top: 3px; font-size: 12px; color: #5C6152; }
.au-save-state.ok { color: #2F5A27; }
.au-save-state.bad { color: #A0392B; }
#signedOutNote a { color: #8A1C1C; font-weight: 600; text-decoration: underline; }
/* Reject dialog (RejectCountV1): the shared confirm dialog's shell, left-aligned, with a note. */
.au-reject-modal .modal-body { text-align: left; }
.au-reject-modal .confirm-icon { width: 40px; height: 40px; margin: 0 0 14px; border-radius: 10px; font-size: 18px; }
.au-reject-modal .confirm-title { font-size: 18px; }
.au-reject-modal .confirm-message { font-size: 13px; }
.au-dlg-label { display: block; margin: 18px 0 6px; font-size: 13px; font-weight: 600; color: #1F2617; }
textarea.au-dlg-note { min-height: 72px; resize: vertical; }
.au-dlg-hint { margin: 6px 0 0; font-size: 12px; color: #8A1C1C; }
.au-dlg-error { margin: 10px 0 0; }
.au-dlg-error a { color: #8A1C1C; font-weight: 600; text-decoration: underline; }
/* "Reject count" disabled: the shared disabled look (admin-theme.css variables), in every state. */
.au-reject-modal #rejectSubmit:disabled,
.au-reject-modal #rejectSubmit:disabled:is(:hover, :active, :focus) { background-color: var(--btn-disabled-bg); border-color: var(--btn-disabled-bg); color: var(--btn-disabled-text); cursor: not-allowed; opacity: 1; pointer-events: auto; }
.au-missing { font-size: 13px; color: #A0392B; font-weight: 500; }
.au-elsewhere { font-size: 12px; color: #8a8d7e; }
textarea.au-text, input.au-text { width: 100%; border: 1px solid #D6D2C6; border-radius: 10px; padding: 8px 12px; font-size: 14px; }
/* Cash count */
.au-cash { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; align-items: start; }
@media (max-width: 991.98px) { .au-cash { grid-template-columns: 1fr; } }
.au-row { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 9px 0; border-bottom: 1px solid #F0EDE6; font-size: 14px; }
.au-row.au-strong { font-weight: 600; border-top: 1px solid #D6D2C6; border-bottom: 0; }
.au-row .v { font-variant-numeric: tabular-nums; white-space: nowrap; }
.au-label { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: #5C6152; margin: 16px 0 6px; }
.au-gcash { list-style: none; padding: 0; margin: 0; font-size: 13px; }
.au-gcash li { padding: 3px 0; }
.au-denom { display: grid; grid-template-columns: 70px minmax(0, 1fr) 90px; align-items: center; gap: 10px; padding: 6px 0; border-bottom: 1px solid #F0EDE6; font-size: 14px; }
.au-denom input { height: 38px; text-align: right; border: 1px solid #D6D2C6; border-radius: 8px; padding: 0 10px; font-variant-numeric: tabular-nums; width: 100%; }
.au-denom .sub { text-align: right; color: #5C6152; font-variant-numeric: tabular-nums; }
.au-diff { display: flex; justify-content: space-between; align-items: center; background: #F4F2EC; border-radius: 10px; padding: 12px 14px; margin: 10px 0 14px; font-size: 14px; }
.au-diff strong { font-size: 16px; }
.au-diff.short strong { color: #A0392B; }
.au-diff.over strong { color: #7A5A00; }
.au-diff.exact strong { color: #2F5A27; }
.au-field-error { color: #A0392B; font-size: 12px; margin-top: 4px; }
.au-settings { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
.au-settings label { display: block; font-size: 12px; color: #5C6152; margin-bottom: 4px; }
.au-settings input { height: 38px; width: 160px; border: 1px solid #D6D2C6; border-radius: 8px; padding: 0 10px; }
</style>
