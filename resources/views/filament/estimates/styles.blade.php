<style>
    .estimate-sheet {
        --paper: #fff; --ink: #1d2938; --muted: #59697b; --line: #d7dfe7;
        --band: #edf2f6; --soft: #f7f9fb; --accent: #30566b;
        --warn-bg: #fff8eb; --warn-border: #d97706; --warn-ink: #92400e;
        --ok-bg: #ecfdf5; --ok-ink: #065f46;
        box-sizing: border-box; min-width: 0; max-width: 100%; color: var(--ink);
        background: var(--paper); border: 1px solid var(--line); border-radius: .85rem;
        overflow: hidden; box-shadow: 0 2px 6px #152b410a;
    }
    .dark .estimate-sheet {
        --paper: #1b2029; --ink: #e6ecf2; --muted: #a7b6c5; --line: #394553;
        --band: #293542; --soft: #222b35; --accent: #a7cfde;
        --warn-bg: #3b2a14; --warn-border: #f59e0b; --warn-ink: #fcd34d;
        --ok-bg: #123328; --ok-ink: #6ee7b7;
    }
    .estimate-masthead { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 2rem; padding: 1.25rem 1.5rem; border-top: 3px solid var(--accent); }
    .estimate-masthead > div:first-child { flex: 1 1 18rem; min-width: 0; overflow-wrap: anywhere; }
    .estimate-downloads { margin-inline-start: auto; display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; }
    .estimate-downloads a { color: var(--accent); text-decoration: underline; text-underline-offset: .2em; font-weight: 550; font-size: .875rem; }
    .estimate-masthead h2 { margin: 0; font-size: 1.35rem; font-weight: 650; line-height: 1.35; }
    .estimate-masthead p { margin: .25rem 0 0; color: var(--muted); line-height: 1.45; }
    .estimate-grand-total { display: grid; gap: .125rem; }
    .estimate-grand-total span, .estimate-sheet dt { color: var(--muted); font-size: .75rem; }
    .estimate-grand-total strong { font-size: 1.25rem; font-variant-numeric: tabular-nums; }
    .estimate-passport, .estimate-facts { margin: 0; display: flex; flex-wrap: wrap; gap: .5rem 1.75rem; }
    .estimate-passport { padding: .8rem 1.5rem; border-top: 1px solid var(--line); }
    .estimate-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .6rem 1.25rem; padding: .65rem 1.5rem; border-top: 1px solid var(--line); background: var(--soft); }
    .estimate-tabs { display: flex; flex-wrap: wrap; gap: .4rem; }
    .estimate-tab, .estimate-toggle-cols {
        padding: .32rem .7rem; border: 1px solid var(--line); border-radius: .45rem;
        background: var(--paper); color: var(--ink); font-size: .8rem; font-weight: 550; cursor: pointer;
    }
    .estimate-tab.is-active, .estimate-toggle-cols.is-active {
        background: var(--accent); border-color: var(--accent); color: var(--paper);
    }
    .estimate-toolbar-meta { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .9rem; font-size: .78rem; color: var(--muted); }
    .estimate-pill-warn { color: var(--warn-ink); background: var(--warn-bg); border: 1px solid var(--warn-border); border-radius: 999px; padding: .12rem .55rem; font-weight: 600; }
    .estimate-sheet dd { margin: .125rem 0 0; font-size: .875rem; overflow-wrap: anywhere; }
    .estimate-scroll { max-width: 100%; overflow-x: auto; }
    .estimate-sheet :focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
    .estimate-grid, .estimate-resources { width: 100%; border-collapse: collapse; font-size: .875rem; line-height: 1.4; font-variant-numeric: tabular-nums; }
    .estimate-grid { min-width: 42rem; }
    .estimate-grid > caption { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .estimate-grid th, .estimate-grid td { padding: .65rem .8rem; vertical-align: middle; border: 1px solid var(--line); }
    .estimate-grid > :is(thead,tbody) > tr > :first-child { border-left: 0; }
    .estimate-grid > :is(thead,tbody) > tr > :last-child { border-right: 0; }
    .estimate-grid > tbody:last-child > tr:last-child > * { border-bottom: 0; }
    .estimate-grid > thead th { background: var(--band); text-align: center; font-weight: 650; font-size: .8rem; padding-block: .5rem; }
    .estimate-grid > thead > tr:nth-child(2) th { background: var(--soft); color: var(--muted); font-weight: 550; white-space: nowrap; }
    .estimate-grid .estimate-name { width: 48%; text-align: left; overflow-wrap: anywhere; }
    .estimate-item .estimate-name { font-weight: 500; }
    .estimate-grid .estimate-no { width: 3rem; text-align: center; color: var(--muted); }
    .estimate-unit { text-align: center; }
    .estimate-num { text-align: right; white-space: nowrap; }
    .estimate-sum { font-weight: 600; }
    .estimate-item:nth-of-type(even) { background: var(--soft); }
    .estimate-grid small { display: block; color: var(--muted); font-size: .77rem; font-weight: 400; }
    .estimate-cell-issue { background: var(--warn-bg) !important; box-shadow: inset 0 0 0 1px var(--warn-border); }
    .estimate-val-null { color: var(--muted); opacity: .75; }
    .estimate-val-empty { color: var(--muted); font-style: italic; font-size: .78rem; }
    .estimate-val-zero { color: var(--ink); font-weight: 500; text-decoration: underline dotted var(--muted); text-underline-offset: .18em; }
    .estimate-group th { padding: 0; background: var(--band); }
    .estimate-group button, .estimate-disclosure { display: flex; align-items: center; gap: .55rem; cursor: pointer; color: var(--accent); }
    .estimate-group button { width: 100%; padding: .65rem 1rem .65rem calc(1rem + var(--level) * .85rem); text-align: left; font-weight: 650; }
    .estimate-chevron { width: .45rem; height: .45rem; border-right: 1.5px solid; border-bottom: 1.5px solid; transform: rotate(-45deg); flex-shrink: 0; }
    [aria-expanded="true"] > .estimate-chevron { transform: rotate(45deg); }
    .estimate-disclosure { margin-top: .3rem; font-size: .78rem; }
    .estimate-detail { background: var(--paper); text-align: left; }
    .estimate-detail > * + * { margin-top: .75rem; }
    .estimate-detail h4 { margin: 0 0 .35rem; font-size: .82rem; font-weight: 650; color: var(--muted); }
    .estimate-field-badges { margin: 0; display: flex; flex-wrap: wrap; align-items: center; gap: .35rem; font-size: .78rem; color: var(--muted); }
    .estimate-badge-issue { padding: .1rem .45rem; border-radius: .35rem; background: var(--warn-bg); border: 1px solid var(--warn-border); color: var(--warn-ink); font-weight: 600; }
    .estimate-raw-grid code { font-size: .75rem; padding: .08rem .3rem; border-radius: .25rem; background: var(--band); color: var(--ink); }
    .estimate-offers .is-winner { background: var(--ok-bg); }
    .estimate-offers .is-winner th { color: var(--ok-ink); font-weight: 650; }
    .estimate-resources caption, .estimate-totals h3 { text-align: left; font-weight: 650; padding-block: .5rem; }
    .estimate-resources th { text-align: left; font-weight: 500; }
    .estimate-resources thead { background: var(--soft); }
    .estimate-notes { padding-inline-start: 1.25rem; list-style: disc; }
    .estimate-totals { border-top: 1px solid var(--line); padding: .75rem 1.5rem 1rem; }
    .estimate-totals ul { padding-inline-start: 1rem; }
    .estimate-totals > ul { padding: 0; }
    .estimate-totals li { padding-block: .3rem; border-top: 1px solid var(--line); }
    .estimate-totals summary { cursor: pointer; }
    .estimate-total-value { float: right; font-variant-numeric: tabular-nums; }
    .estimate-sheet [x-cloak] { display: none !important; }
</style>
