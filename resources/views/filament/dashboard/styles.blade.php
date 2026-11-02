<style>
    .dsh { --dsh-line: var(--gray-200); --dsh-muted: var(--gray-500); --dsh-text: var(--gray-950); --dsh-soft: var(--gray-50); --dsh-track: var(--gray-100); }
    .dark .dsh { --dsh-line: color-mix(in oklab, white 10%, transparent); --dsh-muted: var(--gray-400); --dsh-text: white; --dsh-soft: color-mix(in oklab, white 5%, transparent); --dsh-track: color-mix(in oklab, white 10%, transparent); }
    .dsh { color: var(--dsh-text); font-size: .875rem; line-height: 1.25rem; }
    .dsh a { color: inherit; text-decoration: none; }
    .dsh-muted { color: var(--dsh-muted); }
    .dsh-num { font-variant-numeric: tabular-nums; }
    .dsh-label { color: var(--dsh-muted); font-size: .75rem; font-weight: 500; letter-spacing: .04em; text-transform: uppercase; }
    .dsh-link { color: var(--primary-600) !important; font-weight: 500; white-space: nowrap; }
    .dsh-link:hover { text-decoration: underline !important; }
    .dark .dsh-link { color: var(--primary-400) !important; }
    .dsh-plain { color: var(--dsh-text) !important; }
    .dsh-plain:hover { color: var(--primary-600) !important; text-decoration: underline !important; }

    /* Key numbers */
    .dsh-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); }
    .dsh-kpi { padding: .25rem 1.5rem; border-left: 1px solid var(--dsh-line); }
    .dsh-kpi:first-child { border-left: 0; padding-left: 0; }
    .dsh-kpi-value { font-size: 1.75rem; line-height: 2.25rem; font-weight: 600; margin-top: .25rem; }
    @media (max-width: 40rem) { .dsh-kpi { border-left: 0; padding: .75rem 0; border-top: 1px solid var(--dsh-line); } .dsh-kpi:first-child { border-top: 0; } }

    /* Workflow pipeline */
    .dsh-pipe { display: flex; align-items: stretch; gap: .25rem; overflow-x: auto; }
    .dsh-stage { flex: 1 1 0; min-width: 7.5rem; display: block; padding: .75rem; border-radius: .5rem; border: 1px solid var(--dsh-line); }
    a.dsh-stage:hover { background: var(--dsh-soft); border-color: var(--gray-300); }
    .dsh-stage-count { font-size: 1.5rem; line-height: 2rem; font-weight: 600; }
    .dsh-stage-zero .dsh-stage-count { color: var(--dsh-muted); font-weight: 500; }
    .dsh-stage-name { font-weight: 500; margin-top: .125rem; }
    .dsh-stage-hint { color: var(--dsh-muted); font-size: .75rem; }
    .dsh-stage-note { color: var(--warning-600); font-size: .75rem; font-weight: 500; margin-top: .25rem; }
    .dsh-arrow { align-self: center; color: var(--gray-400); flex: none; }
    .dsh-pipe-foot { display: flex; flex-wrap: wrap; gap: .25rem 1.5rem; margin-top: .75rem; color: var(--dsh-muted); font-size: .8125rem; }
    @media (max-width: 64rem) { .dsh-pipe { flex-wrap: wrap; } .dsh-arrow { display: none; } .dsh-stage { flex: 1 1 9rem; } }

    /* Needs attention */
    .dsh-items > * + * { border-top: 1px solid var(--dsh-line); }
    .dsh-item { display: flex; gap: .75rem; padding: .625rem 0; }
    .dsh-item:first-child { padding-top: 0; }
    .dsh-item:last-child { padding-bottom: 0; }
    .dsh-sev { flex: none; width: 3px; border-radius: 2px; background: var(--gray-300); }
    .dsh-sev-danger { background: var(--danger-600); }
    .dsh-sev-warning { background: var(--warning-500); }
    .dsh-item-body { flex: 1; min-width: 0; }
    .dsh-item-title { font-weight: 500; }
    .dsh-item-detail { color: var(--dsh-muted); font-size: .8125rem; overflow-wrap: anywhere; }
    .dsh-item-side { flex: none; text-align: right; font-size: .8125rem; }
    .dsh-sublist { margin-top: .25rem; font-size: .8125rem; }
    .dsh-sublist li { display: flex; gap: .5rem; justify-content: space-between; padding: .125rem 0; }
    .dsh-sublist li > :first-child { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .dsh-ok { display: flex; align-items: center; gap: .5rem; color: var(--dsh-muted); }
    .dsh-ok svg { color: var(--success-600); width: 1.25rem; height: 1.25rem; flex: none; }

    /* Receivable position */
    .dsh-aging { display: grid; grid-template-columns: minmax(6rem, auto) 1fr auto; gap: .5rem .75rem; align-items: center; margin-top: 1rem; }
    .dsh-track { height: .5rem; border-radius: 9999px; background: var(--dsh-track); overflow: hidden; }
    .dsh-fill { height: 100%; border-radius: 9999px; background: var(--primary-500); }

    /* CKPN + activity */
    .dsh-dl { display: grid; grid-template-columns: auto 1fr; gap: .375rem 1rem; margin-top: .75rem; }
    .dsh-dl dt { color: var(--dsh-muted); }
    .dsh-dl dd { text-align: right; }
    .dsh-badge { display: inline-block; padding: 0 .5rem; border-radius: .375rem; font-size: .75rem; font-weight: 500; line-height: 1.25rem; background: var(--dsh-track); }
    .dsh-badge-success { color: var(--success-700); background: color-mix(in oklab, var(--success-500) 12%, transparent); }
    .dsh-badge-warning { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 14%, transparent); }
    .dsh-badge-danger { color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 12%, transparent); }
    .dark .dsh-badge-success { color: var(--success-400); } .dark .dsh-badge-warning { color: var(--warning-400); } .dark .dsh-badge-danger { color: var(--danger-400); }
    .dsh-feed > * + * { border-top: 1px solid var(--dsh-line); }
    .dsh-feed li { display: grid; grid-template-columns: 5.5rem 1fr; gap: .75rem; padding: .5rem 0; }
    .dsh-feed li:first-child { padding-top: 0; }
</style>
