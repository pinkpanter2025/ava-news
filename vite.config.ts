import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import babel from '@rolldown/plugin-babel';
import tailwindcss from '@tailwindcss/vite';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            refresh: true,
        }),
        inertia(),
        react(),
        babel({
            presets: [reactCompilerPreset()],
        }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
    ]),
    server: {
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
            ],
        },
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            // مستندات و تعریف ایجنت‌ها به‌صورت دستی نوشته می‌شوند و نباید بازفرمت شوند
            '.claude/**',
            'CLAUDE.md',
            // سند دستور تغییرات شامل بلوک‌های کد تأییدشده است و نباید بازفرمت شود.
            'COPILOT-CHANGES.md',
            // طرح‌های مرجع فاز ۴ (خروجی ابزار طراحی)؛ فقط مرجع‌اند و بازفرمت نمی‌شوند
            'docs/design/**',
            // راهنمای PDF (HTML و CSS چاپی دستی و خروجی ساخته‌شده)؛ با node docs/guide/build.mjs ساخته می‌شود
            'docs/guide/**',
            'composer.json',
            'resources/js/components/ui/*',
            'resources/views/mail/*',
            // فایل‌های آماده Filament و افزونه‌هایش که filament:upgrade منتشر می‌کند؛ کد ما نیستند
            'public/js/**',
            'public/css/**',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
