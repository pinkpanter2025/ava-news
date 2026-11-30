{{--
    استایل لوگو و کپچای پنل؛ یک بار در head چاپ می‌شود (نه داخل خود لوگو که در چند جای صفحه تکرار می‌شود).
    بدون فایل یا سرویس بیرونی. حالت تاریک Filament با کلاس dark روی html فعال می‌شود.
--}}
<style>
    .ava-logo { display: inline-flex; align-items: center; gap: 0.5rem; height: 100%; white-space: nowrap; }
    .ava-logo__wave { display: inline-flex; align-items: center; gap: 3px; }
    .ava-logo__bar { display: block; width: 6px; border-radius: 3px; background-color: #f27420; }
    .ava-logo__text { font-family: 'Vazirmatn', sans-serif; font-weight: 900; font-size: 1.5rem; line-height: 1; }
    .ava-logo__first { color: #13213f; }
    .ava-logo__rest { color: #f27420; }
    .dark .ava-logo__first { color: #ffffff; }

    .ava-captcha { display: flex; align-items: center; gap: 0.75rem; }
    .ava-captcha__image { border-radius: 0.5rem; border: 1px solid rgb(0 0 0 / 0.1); }
    .ava-captcha__refresh { font-size: 0.875rem; font-weight: 600; color: #f27420; cursor: pointer; }
    .ava-captcha__refresh:hover { text-decoration: underline; }

    /* ---------- داشبورد: رنگ‌های برند و وضعیت (tokens.json)؛ حالت تاریک با کلاس dark ---------- */
    :root { --ava-navy: #13213f; --ava-orange: #f27420; --ava-good: #1a7f4b; --ava-warn: #b4500c; --ava-bad: #c4202b; --ava-muted: #5a6178; --ava-line: #dde1e8; --ava-surface: #ffffff; --ava-subtle: #f6f7f9; }
    .dark { --ava-navy: #9db4ec; --ava-good: #4cc38a; --ava-warn: #ff9a4d; --ava-bad: #ff6b72; --ava-muted: #a3acc2; --ava-line: #2a3654; --ava-surface: #121b2e; --ava-subtle: #0b1220; }

    /* فهرست اخبار و صف تأیید در موبایل: هر خبر یک کارت به‌جای جدول افقی */
    @media (max-width: 767px) {
        .fi-resource-pending-news .fi-ta-table, .fi-resource-pending-news .fi-ta-table tbody,
        .fi-resource-news .fi-ta-table, .fi-resource-news .fi-ta-table tbody { display: block; width: 100%; }
        .fi-resource-pending-news .fi-ta-table thead, .fi-resource-news .fi-ta-table thead { display: none; }
        .fi-resource-pending-news .fi-ta-table tbody tr, .fi-resource-news .fi-ta-table tbody tr { display: flex; flex-wrap: wrap; align-items: center; gap: 0.25rem 0.75rem; margin: 0.5rem 0; padding: 0.75rem; border: 1px solid var(--ava-line); border-radius: 0.75rem; background: var(--ava-surface); }
        .fi-resource-pending-news .fi-ta-table tbody td, .fi-resource-news .fi-ta-table tbody td { display: block; width: auto; padding: 0; border: 0; }
        .fi-resource-pending-news .fi-ta-table tbody td:has(.fi-ta-text), .fi-resource-news .fi-ta-table tbody td:has(.fi-ta-text) { flex: 1 1 100%; }
        .fi-resource-pending-news .fi-ta-table tbody td:last-child, .fi-resource-news .fi-ta-table tbody td:last-child { margin-inline-start: auto; }
    }

    .ava-dash-cards { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
    .ava-card { position: relative; display: grid; grid-template-columns: auto 1fr; column-gap: 0.75rem; row-gap: 0.125rem; align-items: center; padding: 1rem; border: 1px solid var(--ava-line); border-inline-start: 4px solid var(--ava-navy); border-radius: 0.75rem; background: var(--ava-surface); color: inherit; text-decoration: none; overflow: hidden; }
    a.ava-card:hover { border-color: var(--ava-orange); }
    .ava-card--good { border-inline-start-color: var(--ava-good); }
    .ava-card--warn { border-inline-start-color: var(--ava-warn); }
    .ava-card--bad { border-inline-start-color: var(--ava-bad); }
    .ava-card__icon { grid-row: span 2; display: inline-flex; align-items: center; justify-content: center; width: 2.75rem; height: 2.75rem; border-radius: 0.75rem; background: var(--ava-orange); color: #13213f; }
    .ava-card__label { font-size: 0.875rem; color: var(--ava-muted); }
    .ava-card__value { grid-column: 2; font-size: 1.75rem; font-weight: 800; line-height: 1.2; }
    .ava-card__change { grid-column: 1 / -1; font-size: 0.8125rem; font-weight: 600; }
    .ava-card--good .ava-card__change { color: var(--ava-good); }
    .ava-card--bad .ava-card__change { color: var(--ava-bad); }
    .ava-card__spark { grid-column: 1 / -1; width: 100%; height: 1.75rem; margin-top: 0.25rem; color: var(--ava-orange); }

    .ava-tasks { display: flex; flex-direction: column; gap: 0.5rem; margin: 0; padding: 0; list-style: none; }
    .ava-task { display: flex; align-items: center; gap: 0.625rem; min-height: 2.75rem; padding: 0.5rem 0.75rem; border: 1px solid var(--ava-line); border-radius: 0.5rem; color: inherit; text-decoration: none; }
    a.ava-task:hover { border-color: var(--ava-orange); }
    .ava-task__dot { width: 0.625rem; height: 0.625rem; border-radius: 999px; background: var(--ava-good); flex: none; }
    .ava-task--warn .ava-task__dot { background: var(--ava-warn); }
    .ava-task--bad .ava-task__dot { background: var(--ava-bad); }
    .ava-task__label { flex: 1; font-size: 0.9375rem; }
    .ava-task__count { font-weight: 800; font-size: 1.125rem; }

    .ava-quick { display: flex; flex-wrap: wrap; gap: 0.75rem; }
    .ava-quick__btn { display: inline-flex; align-items: center; gap: 0.5rem; min-height: 2.75rem; padding: 0.5rem 1.25rem; border: 1px solid var(--ava-line); border-radius: 0.5rem; font-weight: 700; color: inherit; text-decoration: none; }
    .ava-quick__btn--primary { background: var(--ava-orange); border-color: var(--ava-orange); color: #13213f; }
    .ava-quick__btn:hover { border-color: var(--ava-orange); }

    .ava-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    .ava-muted { color: var(--ava-muted); font-size: 0.875rem; margin: 0; }
    .ava-subhead { margin: 0.5rem 0 0.375rem; font-size: 0.8125rem; font-weight: 700; color: var(--ava-muted); }
    .ava-rank, .ava-activity { margin: 0; padding: 0; list-style: none; }
    .ava-rank li, .ava-activity li { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; justify-content: space-between; padding: 0.5rem 0; border-bottom: 1px solid var(--ava-line); }
    .ava-rank li:last-child, .ava-activity li:last-child { border-bottom: 0; }
    .ava-rank__title a { color: var(--ava-navy); font-weight: 600; text-decoration: none; }
    .ava-rank__title a:hover { text-decoration: underline; }
    .ava-rank__views { font-size: 0.8125rem; color: var(--ava-muted); }

    .ava-service { padding: 0.75rem; border: 1px solid var(--ava-line); border-radius: 0.5rem; }
    .ava-service--danger { border-color: var(--ava-bad); }
    .ava-service--warning { border-color: var(--ava-warn); }
    .ava-meter { height: 0.5rem; margin-top: 0.5rem; border-radius: 999px; background: var(--ava-subtle); overflow: hidden; }
    .ava-meter__fill { height: 100%; background: var(--ava-good); }
    .ava-service--warning .ava-meter__fill { background: var(--ava-warn); }
    .ava-service--danger .ava-meter__fill { background: var(--ava-bad); }
</style>
