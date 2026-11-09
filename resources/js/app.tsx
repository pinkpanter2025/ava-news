import { createInertiaApp } from '@inertiajs/react';
import { initializeTheme } from '@/hooks/use-appearance';
import SiteLayout from '@/layouts/site-layout';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Toaster و TooltipProvider عمداً نیستند: هیچ صفحه‌ای از toast یا tooltip استفاده نمی‌کند و کدشان بی‌دلیل
// به بسته‌ی همه‌ی صفحه‌ها اضافه می‌شد. اگر روزی لازم شدند، فقط در صفحه‌ی خودشان وارد شوند.
void createInertiaApp({
    // عنوان کامل (با نام سایت) را سرور با الگوی متا می‌سازد؛ اینجا چیزی اضافه نمی‌شود
    title: (title) => title || appName,
    // همه‌ی صفحه‌ها (سایت، ورود، ثبت‌نام، پروفایل) یک قالب مشترک دارند
    layout: () => SiteLayout,
    strictMode: true,
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
