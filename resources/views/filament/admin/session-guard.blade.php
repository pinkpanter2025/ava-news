{{--
    اسکریپت نشست پنل: خروج خودکار فقط بعد از بی‌کاری واقعی، هشدار ۲ دقیقه پیش از خروج، ورود دوباره بدون از دست رفتن فرم
    و ذخیره‌ی خودکار پیش‌نویس. منطق در public/js/admin/session-guard.js؛ اینجا فقط تنظیمات و ظاهر پنجره‌هاست.
--}}
<script type="application/json" id="ava-session-config">@json($config)</script>

<div id="ava-idle-warning" class="ava-overlay" role="alertdialog" aria-modal="true" aria-labelledby="ava-idle-title" aria-describedby="ava-idle-text" hidden>
    <div class="ava-overlay__box">
        <h2 id="ava-idle-title" class="ava-overlay__title">هنوز اینجا هستید؟</h2>
        <p id="ava-idle-text" class="ava-overlay__text">به‌دلیل بی‌کاری تا ۲ دقیقه دیگر خارج می‌شوید.</p>
        <p class="ava-overlay__text ava-overlay__muted">تغییرات فرم‌ها به‌طور خودکار به‌عنوان پیش‌نویس ذخیره می‌شوند.</p>
        <button type="button" class="ava-overlay__button" data-ava-continue>ادامه کار</button>
    </div>
</div>

<div id="ava-relogin" class="ava-overlay" role="dialog" aria-modal="true" aria-labelledby="ava-relogin-title" hidden>
    <div class="ava-overlay__box ava-overlay__box--wide">
        <h2 id="ava-relogin-title" class="ava-overlay__title">نشست شما تمام شده است</h2>
        <p class="ava-overlay__text">چیزی از دست نرفته؛ فرم همین‌جا سر جایش است. دوباره وارد شوید تا ذخیره انجام شود.</p>
        <iframe class="ava-overlay__frame" title="ورود دوباره" data-ava-login-frame></iframe>
    </div>
</div>

<style>
    .ava-overlay { position: fixed; inset: 0; z-index: 100; display: flex; align-items: center; justify-content: center; padding: 1rem; background: rgb(15 23 42 / 0.55); }
    .ava-overlay[hidden] { display: none; }
    .ava-overlay__box { width: 100%; max-width: 26rem; padding: 1.5rem; border-radius: 1rem; background: var(--ava-surface, #fff); color: inherit; box-shadow: 0 20px 50px rgb(0 0 0 / 0.25); text-align: center; }
    .ava-overlay__box--wide { max-width: 32rem; }
    .ava-overlay__title { margin: 0 0 0.5rem; font-size: 1.125rem; font-weight: 700; }
    .ava-overlay__text { margin: 0 0 0.75rem; line-height: 1.8; }
    .ava-overlay__muted { font-size: 0.875rem; color: var(--ava-muted, #5a6178); }
    .ava-overlay__button { min-height: 2.75rem; padding: 0.5rem 1.5rem; border: 0; border-radius: 0.5rem; background: #f27420; color: #13213f; font-weight: 700; cursor: pointer; }
    .ava-overlay__frame { width: 100%; height: 34rem; max-height: 70vh; border: 1px solid var(--ava-line, #dde1e8); border-radius: 0.75rem; background: #fff; }
</style>

<script src="{{ asset('js/admin/session-guard.js') }}?v={{ $version }}" defer></script>
