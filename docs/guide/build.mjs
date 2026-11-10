// ساخت راهنماهای PDF از فایل‌های HTML همین پوشه (راهنمای پنل و راهنمای انتشار روی سرور).
// اجرا از ریشه‌ی پروژه: node docs/guide/build.mjs [admin|deploy]   (بدون آرگومان: admin)
//
// مراحل: ۱) فصل‌های chapters/*.html به ترتیب نام خوانده می‌شوند. ۲) هر فصل جدا با Chromium بی‌سر (Edge/Chrome) چاپ
// و تعداد صفحه‌اش شمرده می‌شود؛ چون هر فصل از صفحه‌ی تازه شروع می‌شود، شماره‌ی صفحه‌ی هر فصل = مجموع صفحه‌های قبلی.
// ۳) فهرست مطالب با همین شماره‌ها ساخته و index.html و PDF نهایی نوشته می‌شود.
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const dir = dirname(fileURLToPath(import.meta.url));

// هر راهنما پوشه‌ی فصل و جلد و فایل خروجی خودش را دارد؛ استایل (style.css) و روش ساخت مشترک است
const guides = {
    admin: { source: dir, out: 'ava-news-admin-guide.pdf', title: 'راهنمای کامل پنل مدیریت آوا نیوز' },
    deploy: { source: join(dir, 'deploy'), out: 'ava-news-deploy-guide.pdf', title: 'راهنمای انتشار آوا نیوز روی سرور' },
};
const guideName = process.argv[2] ?? 'admin';
const guide = guides[guideName];
if (!guide) {
    throw new Error(`راهنمای ناشناخته: ${guideName}؛ یکی از ${Object.keys(guides).join(' | ')} را بدهید.`);
}
const outPdf = join(dir, guide.out);
const tmp = join(dir, `.build-${guideName}`);

const browsers = [
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
];
const browser = process.env.GUIDE_BROWSER ?? browsers.find((path) => existsSync(path));
if (!browser) {
    throw new Error('Edge یا Chrome پیدا نشد؛ مسیرش را در GUIDE_BROWSER بگذارید.');
}

const cleanup = [];
process.on('exit', () => cleanup.forEach((path) => rmSync(path, { force: true })));

const fa = (value) => String(value).replace(/\d/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'[digit]);

/** چاپ یک فایل HTML به PDF و برگرداندن تعداد صفحه */
function print(htmlPath, pdfPath) {
    execFileSync(
        browser,
        [
            '--headless=new',
            '--disable-gpu',
            '--no-first-run',
            `--user-data-dir=${join(tmp, 'profile')}`,
            '--no-pdf-header-footer',
            `--print-to-pdf=${pdfPath}`,
            pathToFileURL(htmlPath).href,
        ],
        { timeout: 120000, stdio: 'ignore' },
    );

    const pdf = readFileSync(pdfPath).toString('latin1');
    const counts = [...pdf.matchAll(/\/Type\s*\/Pages[\s\S]{0,300}?\/Count\s+(\d+)/g)].map((match) => Number(match[1]));
    // ریشه‌ی درخت صفحه‌ها بزرگ‌ترین شمارنده است
    return Math.max(...counts);
}

// آدرس فونت در style.css نسبت به پوشه‌ی docs/guide نوشته شده؛ برای راهنمای دیگر نسبت به پوشه‌ی خودش بازنویسی می‌شود
const fontPath = relative(guide.source, resolve(dir, '../../public/fonts/vazirmatn/Vazirmatn-Variable.woff2')).replaceAll('\\', '/');
const css = readFileSync(join(dir, 'style.css'), 'utf8').replace('../../public/fonts/vazirmatn/Vazirmatn-Variable.woff2', fontPath);
const chapters = readdirSync(join(guide.source, 'chapters'))
    .filter((name) => name.endsWith('.html'))
    .sort()
    .map((name) => {
        const html = readFileSync(join(guide.source, 'chapters', name), 'utf8');
        const id = /<section[^>]*id="([^"]+)"/.exec(html)?.[1];
        const title = /<h1[^>]*>([\s\S]*?)<\/h1>/.exec(html)?.[1].replace(/<[^>]+>/g, '').trim();
        if (!id || !title) {
            throw new Error(`فصل ${name} باید section با id و h1 داشته باشد.`);
        }

        return { name, id, title, html };
    });

const cover = readFileSync(join(guide.source, 'cover.html'), 'utf8');

function document(body) {
    return `<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<title>${guide.title}</title>
<style>${css}</style>
</head>
<body>
${body}
</body>
</html>
`;
}

function toc(pages) {
    const rows = chapters
        .map((chapter, index) => {
            const page = pages ? fa(pages[index]) : '۰۰';

            return `<li><a href="#${chapter.id}"><span class="toc-n">${fa(index + 1)}</span><span class="toc-t">${chapter.title}</span><span class="toc-p">${page}</span></a></li>`;
        })
        .join('\n');

    return `<section class="toc-page"><h1 class="toc-h">فهرست مطالب</h1><ol class="toc">\n${rows}\n</ol></section>`;
}

rmSync(tmp, { recursive: true, force: true });
mkdirSync(tmp, { recursive: true });

// فصل‌ها با شماره‌ی فصل در عنوان
const numbered = chapters.map((chapter, index) => ({
    ...chapter,
    html: chapter.html.replace(/<h1([^>]*)>/, `<h1$1><span class="ch-n">فصل ${fa(index + 1)}</span>`),
}));

// تعداد صفحه‌های جلد + فهرست
const frontPages = print(
    writeTemp('front.html', document(cover + toc(null))),
    join(tmp, 'front.pdf'),
);

let next = frontPages + 1;
const startPages = [];
for (const chapter of numbered) {
    startPages.push(next);
    // صفحه‌ی اول هر PDF حاشیه‌ی صفر دارد (قاعده‌ی :first جلد)؛ پس قبل از فصل یک صفحه‌ی آزمایشی می‌گذاریم تا صفحه‌بندی
    // فصل دقیقاً مثل نسخه‌ی نهایی باشد و آن صفحه را از شمارش کم می‌کنیم.
    const probe = '<div style="height:1px;break-after:page"></div>';
    next += print(writeTemp(`${chapter.id}.html`, document(probe + chapter.html)), join(tmp, `${chapter.id}.pdf`)) - 1;
}

const finalHtml = document(cover + toc(startPages) + numbered.map((chapter) => chapter.html).join('\n'));
const indexPath = join(guide.source, 'index.html');
writeFileSync(indexPath, finalHtml);
const total = print(indexPath, outPdf);
rmSync(tmp, { recursive: true, force: true });

console.log(`فصل‌ها: ${chapters.length} | صفحه‌ها: ${total} (پیش‌بینی ${next - 1}) | ${resolve(outPdf)}`);
if (total !== next - 1) {
    console.warn('هشدار: تعداد صفحه‌ی نهایی با جمع فصل‌ها فرق دارد؛ شماره‌های فهرست را بررسی کنید.');
}

function writeTemp(name, content) {
    const path = join(guide.source, `.tmp-${name}`);
    writeFileSync(path, content);
    cleanup.push(path);

    return path;
}
