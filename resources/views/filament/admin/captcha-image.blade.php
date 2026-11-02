{{--
    تصویر کپچا و دکمه «کد جدید».
    دکمه فقط آدرس تصویر را با پارامتر تصادفی عوض می‌کند؛ مرورگر تصویر و کد تازه می‌گیرد و صفحه یا فرم بارگذاری مجدد نمی‌شود.
    آدرس پایه در data-base است تا عبارت Alpine ساده بماند و هیچ مقدار سمت سرور داخل کد JS تزریق نشود.
--}}
<div class="ava-captcha">
    <img
        src="{{ $imageUrl }}"
        data-base="{{ $imageUrl }}"
        alt="کد امنیتی"
        width="170"
        height="56"
        class="ava-captcha__image"
    >
    <button
        type="button"
        class="ava-captcha__refresh"
        x-data
        x-on:click="const image = $el.previousElementSibling; image.src = image.dataset.base + '&r=' + Date.now()"
    >
        کد جدید
    </button>
</div>
