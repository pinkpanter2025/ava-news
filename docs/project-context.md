# زمینه پروژه آوا نیوز (برای شروع هر جلسه)

این فایل را همراه docs/progress.md و CLAUDE.md بخوان تا کامل در جریان باشی. هیچ رمز یا کلید واقعی اینجا نیست.

## ۱. پروژه و مدیر پروژه

- سایت خبری دوزبانه (فارسی و انگلیسی) با پنل مدیریت فارسی و (در آینده) خط تولید خودکار خبر با هوش مصنوعی.
- مدیر پروژه مبتدی است و دستورها را فارسی و پیست‌شده می‌دهد؛ جواب‌ها ساده، کوتاه و فارسی باشد.
- فقط کاری که خواسته شده انجام شود؛ در ابهام سؤال شود؛ بدون دستور صریح commit/push نشود.
- گزارش پایانی هر کار: یک بلوک کد، حداکثر ۱۵ خط، با قالب CLAUDE.md (و اگر خواسته شد، جدول جدا در بلوک دوم).

## ۲. نسخه‌ها و ابزارها

- PHP 8.5، Laravel 13.17، Filament 5.11 (پنل)، Inertia 3 با React 19 و TypeScript 5، Vite (vite-plus)، Tailwind 4.
- بسته‌ها: spatie/laravel-permission 8، laravel-activitylog 5، laravel-backup 10، laravel-translatable 6، morilog/jalali + ariaieboy/filament-jalali، enshrined/svg-sanitize، openspout (اکسل)، Fortify (ورود سایت عمومی)، Wayfinder.
- تست: Pest 5 روی MySQL مجزا؛ استاتیک: Larastan سطح ۷؛ فرمت: Pint (PHP) و `vp check` (JS/MD).
- دیتابیس MySQL (DBngin روی ویندوز)؛ توسعه روی ویندوز با Laravel Herd؛ کش و صف در توسعه درایور database و روی سرور اصلی Redis؛ جستجو با Meilisearch (هنوز نصب نشده).
- در PowerShell دستورهای php/composer/npm اجرا شود (در Bash نیستند). مسیر mysqldump در `DB_DUMP_BINARY_PATH` (فقط ویندوز).

## ۳. قوانین ثابت (خلاصه CLAUDE.md)

- کامنت فارسی که «چرا» را بگوید؛ نام‌گذاری انگلیسی؛ Clean Code؛ ماژولار.
- هر تغییر دیتابیس فقط با migration جدید؛ migration قبلی ویرایش نمی‌شود؛ `migrate:fresh/reset` و `db:wipe` و هر کار پاک‌کننده‌ی داده ممنوع؛ فایل‌های آپلودی در storage هرگز پاک نمی‌شوند.
- رمز و کلید فقط در `.env`؛ هرگز در گیت یا گزارش.
- قبل از هر commit: `composer ci:check` (فرمت، تایپ، Pint، PHPStan، کل تست‌ها) و فقط اگر سبز بود commit.
- ویژگی‌ها و تنظیمات فقط از راه مدل (`save`) یا FeatureService و SettingService نوشته شوند، نه `update` گروهی، تا کش پاک شود.
- در حین کار فقط تست‌های مربوط؛ کل تست‌ها یک بار قبل از commit. ایجنت فرعی فقط اگر مدیر پروژه صریحاً خواست.
- راست‌چین کامل، فونت Vazirmatn از فایل‌های خود پروژه، تاریخ شمسی، اول موبایل؛ هیچ سرویس گوگل (فونت، کپچا، آنالیتیکس).
- پیشرفت هر بخش در docs/progress.md ثبت شود.

## ۴. معماری

- سایت عمومی: React + Inertia (SSR هدف است)؛ هنوز فقط صفحه‌های پایه (فاز ۴ سایت عمومی را می‌سازد). طرح‌های مرجع در docs/design.
- پنل: Filament زیر مسیر محرمانه `ADMIN_PATH` (مقدار فقط در .env؛ مقدارهای قابل حدس رد می‌شوند). گارد جدا `admin` (ورود سایت عمومی به پنل راه نمی‌دهد). ورود با ایمیل یا نام کاربری + کپچای تصویری داخلی ۵ رقمی، قفل پیش‌رونده‌ی حساب و IP، رمز قوی، خروج خودکار بعد از ۶۰ دقیقه بی‌کاری (قابل تنظیم). ورود دومرحله‌ای: **تصمیم قطعی مدیر پروژه: اصلاً لازم نیست**؛ کد ۲FA پنل (پایان فاز ۷) و ۲FA اعضای سایت (فاز ۸) با ستون‌هایشان (migration) و کلید `ADMIN_2FA_REQUIRED` کامل حذف شد؛ ورود پنل = ایمیل یا نام کاربری + رمز + کپچای داخلی. زبان پنل با middleware برابر fa است.
- منوی پنل در گروه‌ها: محتوا، تعامل، ابزارها، سیستم (و داشبورد).
- مدل `User` گارد پیش‌فرض `web` دارد (`$guard_name`)؛ نقش‌ها روی web ذخیره می‌شوند و گارد `admin` فقط برای نشست پنل است.
- صف: کارهای طولانی (ایمپورت اکسل، پشتیبان، بازگردانی، محاسبه‌ی سئو) در صف‌اند و به worker نیاز دارند. زمان‌بندی: انتشار خبرهای زمان‌بندی‌شده هر دقیقه (`ava:publish-scheduled`) و پشتیبان روزانه ۰۳:۰۰؛ `backup:clean` عمداً زمان‌بندی نشده.

## ۵. ساختار پوشه‌ها (بخش مهم)

- `app/Filament/Resources/<بخش>/` منبع‌ها و صفحه‌هایشان؛ `app/Filament/Pages/` صفحه‌های سفارشی (SiteSettings، FeatureManagement، StorageManagement، BackupManagement، RolePermissions، AiSettings)، `Pages/Auth/` (Login، MyProfile)؛ `app/Filament/Widgets/` ویجت‌های داشبورد.
- `app/Services/<حوزه>/` منطق کسب‌وکار: Ads، Ai، Backup، Cache، Captcha، Categories، Comments، Contact، Content، Dashboard، Media، Menus، News (+Import)، Newsletter، Pages، Polls، Prices، Redirects، Rss، Seo، Slider، Social، Support، System، Users.
- `app/Support/` کمکی‌های بدون وضعیت: PublicSettings، FeatureCatalog، RoleLabels، ActivityLabels، PersianFormat، SocialIcons، EmailSwitch، AdminPanelPath، Admin/DashboardLinks، Net/UrlGuard و SafeHttpClient.
- `app/Policies/` یک policy برای هر مدلِ منبع پنل؛ `app/Observers/` (News، SliderItem و...)؛ `app/Jobs/` (ImportNewsJob، RecalculateSeoScoresJob، RunBackupJob، RestoreDatabaseJob)؛ `app/Console/Commands/` (ava:create-admin، ava:set-username، ava:publish-scheduled، ava:sync-media-usage).
- `database/seeders/` همه idempotent (firstOrCreate): نقش‌ها، دسته‌ها، ویژگی‌ها، تنظیمات، قیمت‌ها، صفحه‌ها، منوها، تبلیغ، ارائه‌دهنده‌ی هوش مصنوعی، شبکه‌های اجتماعی.
- `tests/Feature/Admin/...` تست هر بخش پنل؛ `PanelAuditTest` کل پنل را خودکار می‌سنجد (برچسب فارسی، policy، canAccess، راست‌چین، بدون گوگل).
- `docs/` : progress.md (پیشرفت)، project-context.md (این فایل)، deploy-notes.md (قفل اجرای کد در uploads برای Apache/Nginx)، design/ (طرح‌های مرجع فاز ۴: tokens.json، design-system.md، صفحه‌ها و components؛ فقط مرجع ظاهری، فایل‌های `.dc.html` قالب ابزار طراحی‌اند و تگ‌های ویژه‌ی آن کپی نشود).
- فایل‌های Wayfinder (`resources/js/routes`، `actions`، `wayfinder`) در گیت نیستند؛ اگر `tsc` شکایت کرد: `php artisan wayfinder:generate --with-form`.

## ۶. سرویس‌های کلیدی

- **FeatureService**: روشن/خاموش ویژگی‌های سایت (جدول features)، کش همیشگی؛ پاک شدن کش با رویدادهای مدل Feature (پس `update` گروهی کش را پاک نمی‌کند). کمکی `feature('key')`. فهرست و گروه‌بندی صفحه‌ی مدیریت: `FeatureCatalog`.
- **SettingService**: تنظیمات کلید/مقدار (JSON، دوزبانه به‌صورت `{fa,en}`)، کش همیشگی؛ کمکی `setting('key')`. فقط فهرست سفید `PublicSettings` به مرورگر (Inertia) می‌رود؛ کلیدهای فایل (لوگو و favicon) به آدرس عمومی تبدیل می‌شوند؛ `social_links` از جدول پویا می‌آید.
- **SiteCache**: کش نسخه‌دار گروه‌های محتوا (دسته، اسلایدر، خبر فوری، برچسب، خبر، منو، صفحه، تبلیغ، قیمت، ریدایرکت) با متدهای `forget*`؛ هر تغییر مدل مربوط باید کش گروهش را بپاراند.
- **ImageProcessor**: تصویر آپلودی (JPG/PNG/WebP) را با GD به WebP در سه اندازه می‌برد، EXIF را حذف و سقف پیکسل را اعمال می‌کند، نام تصادفی می‌دهد؛ `Media->path` اندازه‌ی بزرگ است. **BrandingStorage** لوگو/favicon/آیکون را ذخیره می‌کند؛ SVG فقط بعد از **SvgSanitizer**.
- **ContentSanitizer**: پاک‌سازی HTML متن خبر و صفحه‌ها. **EditorImageStorage**، **MediaLibrary**، **MediaUsageSync**: رسانه‌ها و ردیابی استفاده.
- **SeoAnalyzer** (۱۴ معیار، وزن کل ۱۰۰) + **NewsSeoScorer** (ذخیره‌ی `seo_score` و `seo_issues` و job گروهی) + نوار زنده‌ی سئو در فرم خبر.
- **NewsWorkflow**: ارسال/انتشار/زمان‌بندی/رد با Gate و قفل ردیف؛ `publishDue` برای فرمان زمان‌بندی؛ **NewsFormData** ذخیره‌ی فرم (دبیر به بالا: خبر فوری، تاریخ انتشار، اسلایدر)؛ **RevisionRecorder/Restorer** تاریخچه‌ی نسخه؛ **BreakingNewsService**.
- **SliderService**: افزودن/خاموش کردن اسلاید (خاموش = `active_until` اکنون، بدون حذف)؛ ستون `news.show_in_slider` «قصد دبیر» است و هنگام انتشار خودکار اسلاید می‌سازد (NewsObserver).
- **SocialLinkService**: فهرست پویای شبکه‌های اجتماعی (https، آیکون آماده یا SVG پاک‌سازی‌شده، ترتیب، فعال) با کش.
- **UserService / RolePermissionService**: مدیریت کارکنان و نقش‌ها (محافظ آخرین مدیر کل، رمز موقت اجباری برای تغییر).
- **BackupCatalog / BackupExecutor / DatabaseRestorer / RestoreService** و jobها: پشتیبان روی دیسک خصوصی `backups` (`storage/app/backups`)، بازگردانی فقط دیتابیس با کلمه‌ی «بازگردانی»، پشتیبان ایمنی و برگشت خودکار؛ روی محیط یا دیتابیس تست هرگز اجرا نمی‌شود.
- **StorageReport / CacheMaintenance**: حجم‌ها و دکمه‌های کش (بدون هیچ دکمه‌ی حذف داده).
- **DashboardStats / DashboardAudience / DashboardLinks**: ارقام و جدول‌های داشبورد (کش ۵ دقیقه) و لینک‌ها؛ **PendingNewsCounter** و شمارنده‌های نظر و پیام.
- **CaptchaService** (تصویر داخلی با scopeها)، **EmailSwitch** (`EMAIL_ENABLED`)، **RedirectService** + middleware ریدایرکت و لاگ ۴۰۴، **UrlGuard/SafeHttpClient** (جلوگیری از SSRF برای RSS و هوش مصنوعی)، **AiDriverRegistry** (DeepSeek پیش‌فرض)، **PriceService**، **NewsletterService/Sender/Exporter**، **PollService/Results**، **CommentService**، **PageService**، **MenuItemService**.

## ۷. نقش‌ها و دسترسی‌ها

- نقش‌ها: `member` (عضو سایت، بدون پنل)، `reporter` خبرنگار، `editor` دبیر، `chief_editor` سردبیر، `super_admin` مدیر کل. فقط چهار نقش کارمند وارد پنل می‌شوند.
- «دبیر به بالا» یعنی دارنده‌ی `news.publish`. مدیر کل با `Gate::before` همه‌چیز را دارد؛ پس برای منبع‌های فقط‌مشاهده باید `canEdit/canDelete/canDeleteAny` صریح false شود (تست policy با مدیر کل بی‌اعتبار است).
- خبرنگار: خبر خودش و رسانه‌ی خودش. دبیر: انتشار، دسته، برچسب، اسلایدر، رسانه، نظر، نظرسنجی، پیام تماس، صفحه، منو، خبرنامه، تبلیغ تصویری، قیمت، سئو، ریدایرکت. سردبیر: همه‌ی دبیر + RSS، مدیریت ویژگی‌ها، لاگ فعالیت، دیدن تنظیمات و کاربران. مدیر کل: همه، به‌علاوه‌ی `ai.manage`، `roles.manage`، `system.manage`، کاربران، تنظیمات سایت، فضا، پشتیبان.
- کدهای دسترسی (فهرست کامل در `RolesAndPermissionsSeeder`): news._, comments._, categories._, tags._, slider._, media._, polls._, contact_messages._, pages._, menus._, newsletter._, ads._, prices._, rss._, ai.manage, features.manage, activity.view, roles.manage, system.manage, seo._, redirects._, settings._, users._.
- دسترسی‌های هر نقش از صفحه‌ی «نقش‌ها و دسترسی‌ها» قابل ویرایش است (مدیر کل ثابت). مدیر کل نمی‌تواند نقش یا فعال بودن خودش را عوض کند و آخرین مدیر کل فعال هرگز حذف/غیرفعال/تنزل نمی‌شود.

## ۸. کلیدهای .env (بدون مقدار)

- برنامه: `APP_NAME`، `APP_ENV`، `APP_KEY`، `APP_DEBUG`، `APP_URL`، `APP_LOCALE`، `APP_FALLBACK_LOCALE`، `LOG_*`، `BCRYPT_ROUNDS`.
- دیتابیس: `DB_CONNECTION`، `DB_HOST`، `DB_PORT`، `DB_DATABASE`، `DB_USERNAME`، `DB_PASSWORD`؛ پشتیبان‌گیری: `DB_DUMP_BINARY_PATH` (پوشه‌ی mysqldump و mysql).
- نشست/کش/صف: `SESSION_*`، `CACHE_STORE`، `QUEUE_CONNECTION`، `REDIS_*`، `FILESYSTEM_DISK`.
- پنل: `ADMIN_PATH` (محرمانه)، `CAPTCHA_ENABLED`، `EMAIL_ENABLED` (خاموش = ثبت‌نام بدون تأیید ایمیل، بدون «فراموشی رمز» و بدون ارسال خبرنامه/پاسخ).
- ایمیل: `MAIL_*`. کلید ارائه‌دهنده‌ی هوش مصنوعی در .env نیست؛ از پنل (رمزنگاری‌شده در دیتابیس) وارد می‌شود.
- تست: در `phpunit.xml` دیتابیس `ava_news_testing`؛ `tests/TestCase.php` اگر نام دیتابیس همین نباشد تست را متوقف می‌کند. در تست‌ها `EMAIL_ENABLED=true`، `CAPTCHA_ENABLED=false` اجبار می‌شود.

## ۹. مصوبات و تصمیم‌های مهم

- **استثنای مصوبه ۱۱ و ۱۷ (تصمیم مدیر پروژه، فاز ۸):** سایت bartarnews.com مال خودمان است و فایل sqlite3 واردشده دیتابیس همان سایت است؛ به هاستش دسترسی نداریم. پس «دانلود از اینترنت» فقط برای **محتوای همین سایت قبلی خودمان** مجاز شد: عکس شاخص و عکس‌های داخل متن خبرهای «واردشده از بکاپ» با دستور `ava:fetch-old-images`. فقط دامنه‌ی bartarnews.com (و www آن) مجاز است، با SafeHttpClient/UrlGuard، نرخ حداکثر ۱ درخواست در ثانیه و User-Agent «آوا نیوز». دانلود از هر دامنه‌ی دیگر (از جمله عکس‌های خبرگزاری‌های دیگر داخل متن) همچنان ممنوع است.
- فاز ۷: ورود دومرحله‌ای پنل اصلاً لازم نیست (تصمیم قطعی مدیر پروژه)؛ کدش حذف شد و در گزارش‌های امنیتی یافته نیست.
- فاز ۷ امنیت ورود: قفل پیش‌رونده (LoginLockout در کش)، رمز کارکنان ۱۲ نویسه + حرف و عدد + نبودن در resources/security/common-passwords.txt، خروج خودکار پیش‌فرض ۶۰ دقیقه (تنظیمات سایت ← امنیت ورود)، اسکریپت بدون build در public/js/admin/session-guard.js (تست منطق: npm run test:js)، پیش‌نویس فرم در form_drafts (فقط خبر و صفحه)، CSP سایت با nonce (SecurityHeaders) و تبلیغ کدی از /ad-frame.

- نامک دوزبانه (slug_fa/slug_en) یکتا؛ متن‌های دوزبانه با translatable؛ نسخه‌ی انگلیسی با کلید `en_enabled` (روشن = تیتر و متن انگلیسی اجباری).
- خبر تازه همیشه پیش‌نویس است؛ وضعیت فقط از NewsWorkflow عوض می‌شود. خبر منتشرشده باید تصویر اصلی داشته باشد. انتشار زمان‌بندی‌شده با فرمان هر دقیقه.
- خبر فوری با `breaking_until` (ساعت‌ها از تنظیم `breaking_hours`)؛ اسلایدر به تعداد `slider_count`؛ اسلاید منقضی حذف نمی‌شود.
- SVG فقط پس از پاک‌سازی (سقف ۲۰۰ کیلوبایت، بدون DOCTYPE/ENTITY/script/رویداد)؛ مسیر فایل از مرورگر فقط اگر خودمان ساخته باشیم پذیرفته می‌شود؛ فایل قدیمی هنگام جایگزینی پاک نمی‌شود.
- حذف کاربر فقط اگر هیچ سابقه‌ای ندارد؛ رمز کارمند حداقل ۱۲ نویسه؛ رمز موقت = تغییر اجباری در «پروفایل من».
- لاگ فعالیت: فقط مشاهده، IP در ستون `activity_log.ip_address` (در کنسول خالی)؛ لاگ تنظیمات فقط نام کلیدها را می‌نویسد، نه مقدارها.
- پشتیبان‌ها فعلاً فقط محلی‌اند؛ پاک‌سازی خودکار نیست؛ اعلان ایمیلی پشتیبان خاموش است.
- شبکه‌های اجتماعی از چهار کلید ثابت به جدول `social_links` منتقل شد (کلیدهای قدیمی در دیتابیس مانده ولی عمومی نیستند).

## ۱۰. هشدارها و نکات فنی جلسه‌های قبل

- فایل با نویسه‌ی فارسی را با PowerShell بدون `-Encoding utf8` نخوان/ننویس (خراب می‌شود)؛ برای ویرایش از ابزار Edit/Write استفاده شود؛ `Set-Content -Encoding utf8` ویندوز BOM اضافه می‌کند (Pint حذفش می‌کند).
- در Bash heredoc با نقل‌قول پیچیده و در `perl -0pi` با `\N`/`$1` فایل خراب شده؛ در PowerShell فلگ `--filter` با `|` به cmd می‌رسد و می‌شکند.
- تست Filament: ناوبری per-instance کش می‌شود (تست‌های جدا برای هر نقش)؛ برای Http fake تازه `app()->forgetInstance(Factory::class)`؛ عمل جدول با `TestAction::make('x')->table()`؛ در FileUpload داخل Repeater مقدار را آرایه بده و `fillForm` مقدار تکراری را ادغام می‌کند (برای جایگزینی `set` بزن).
- متد تست با نام `put` با کمکی HTTP تداخل دارد. تست data-provider باید همه‌ی آرگومان‌ها را بگیرد وگرنه pest با کد ۱ تمام می‌شود حتی با همه سبز.
- ستون JSON در MySQL ترتیب کلیدها را عوض می‌کند (`en` قبل از `fa`)؛ آرایه‌ها را با `==` مقایسه کن.
- `CarbonImmutable::createFromTimestamp` پیش‌فرض UTC است؛ منطقه‌ی برنامه Asia/Tehran را صریح بده.
- مسیر مدخل zip پشتیبان روی ویندوز با `\` است (`db-dumps\...`)؛ کد هر دو جداکننده را می‌پذیرد.
- اگر `config:cache` یا `optimize` در تست‌ها اجرا شود کش واقعی خراب می‌شود؛ Artisan پشت سرویس‌های قابل جایگزینی است.
- `Gate::before` مدیر کل را برای هر ability مجاز می‌کند؛ Filament متد نبودنِ policy را «مجاز» می‌گیرد (متدهای نوشتن را صریح false کن).

## ۱۱. وضعیت فعلی (پایان فاز ۳)

- فاز ۲ (دیتابیس، مدل‌ها، seeders، سرویس‌های ویژگی/تنظیمات) و فاز ۳ (کل پنل) کامل و commit شده است. آخرین بخش‌ها: قدم ۷ بخش سیستم، قدم ۸ تیک اسلایدر و شبکه‌های اجتماعی پویا و بازبینی کامل پنل. ۸۵۷ تست سبز.
- پنل شامل: داشبورد، اخبار (۳ تب، ویرایشگر، نسخه‌ها)، صف تأیید، ایمپورت اکسل، دسته‌ها، برچسب‌ها، اسلایدر، خبر فوری، رسانه‌ها، نظرها، نظرسنجی، پیام‌های تماس، صفحه‌ها، منوها، خبرنامه، تبلیغات، تیکر قیمت، RSS، تنظیمات هوش مصنوعی، بهینه‌ساز سئو، ریدایرکت و ۴۰۴، کاربران و نقش‌ها، تنظیمات سایت، مدیریت ویژگی‌ها، فضا، پشتیبان، لاگ فعالیت، پروفایل من.
- کارهای بزرگ ناقص (فقط گزارش شده، شروع نشده): دریافت خودکار قیمت از منابع؛ دریافت زمان‌بندی‌شده‌ی RSS؛ خط تولید هوش مصنوعی (RSS ← پیش‌نویس خبر و ثبت AiJob).
- کارهای فاز ۴ و بعد: ساخت سایت عمومی React/Inertia/SSR از روی docs/design (صفحه اصلی، خبر، دسته، موبایل)، نمایش شبکه‌های اجتماعی در فوتر، نقشه‌ی سایت و Google News، schema، hreflang، جستجوی Meilisearch، Redis روی سرور اصلی.
- نیاز از مدیر پروژه: وارد کردن کلید ارائه‌دهنده‌ی هوش مصنوعی (DeepSeek) از پنل، تنظیم `DB_DUMP_BINARY_PATH` روی سرور اصلی، روشن نگه‌داشتن worker صف.

## ۱۲. فاز ۵ (اتوماسیون) و فاز ۴ تمام‌شده

- سایت عمومی (فاز ۴) کامل است: دو زبانه (/en)، چیدمان دو ستونی با ستون کناری ۳۰۰ (float + flow-root)، تبلیغ فقط در ستون کناری (جایگاه‌های home_sidebar، home_sidebar_2، article_sidebar، category_sidebar)، کلیدهای member_registration و member_login.
- فاز ۵: ویژگی‌های auto_prices، auto_rss، ai_pipeline، daily_digest (گروه «خودکارسازی»). منابع قیمت (PriceSourceUpdater)، RSS (RssFeedFetcher)، سرویس هوش مصنوعی مستقل در `ai-service/` (PHP سبک، امضای HMAC، pull؛ راهنما docs/ai-service.md)، خط تولید (AiPipeline ← AutoNewsCreator: خبر همیشه «منتظر تأیید»، بدون تصویر، نویسنده‌ی سیستمی «تحریریه آوا نیوز» با users.is_system)، هزینه و سقف (AiCostCalculator، AiBudget)، خلاصه‌ی روزانه‌ی خبرنامه (DailyDigest). جدول ai_providers حذف شد: کلید API ارائه‌دهنده‌ها فقط روی سرویس است.
- env تازه: AI_SERVICE_URL، AI_SERVICE_SECRET، AI_SERVICE_PROVIDER (و اختیاری: PRICE_*، RSS_*، AI_PIPELINE_*)؛ در تست‌ها خالی اجبار می‌شود.
- زمان‌بند و worker: docs/deploy-notes.md.

## ۱۳. مصوبات این دوره (چهار بند: هوش مصنوعی سفارشی، SFTP، شفافیت مقصد، بکاپ تفاضلی)

### بند ۱: ارائه‌دهنده‌ی هوش مصنوعی سفارشی

- ارائه‌دهنده‌های آماده (fake، DeepSeek، Gemini، Claude) می‌مانند؛ مدیر کل «ارائه‌دهنده‌ی سفارشی سازگار با OpenAI» هم می‌سازد (جدول `ai_custom_providers`؛ نام جدول عمداً با `ai_providers` قدیمی که حذف شده فرق دارد). شناسه `custom-xxxxxxxx` یک‌بار ساخته می‌شود.
- مدل‌ها در جدول `ai_models` (هر دو نوع ارائه‌دهنده): نام، برچسب فارسی، قیمت ورودی/خروجی هر یک میلیون توکن، thinking (پشتیبانی/روشن)، پیش‌فرض (یکی برای هر ارائه‌دهنده)، فعال. مدل‌های config با firstOrCreate منتقل شدند. اولویت قیمت: `ai_prices` (تنظیم صریح) ← ردیف مدل ← config؛ ویرایش قیمت از فهرست مدل‌ها ورودی قدیمی همان مدل را پاک می‌کند.
- کلید API فقط روی ai-service (رمزنگاری sodium) است، نه سایت؛ نام کلید همان شناسه‌ی سفارشی. هدرهای اضافه در سایت با `encrypted:array` و روی صف ai-service با sodium رمزنگاری می‌شوند.
- امنیت آدرس: فقط https، بدون نام کاربری/پارامتر، فقط IP عمومی؛ در سایت با UrlGuard و روی ai-service با `UrlSafety` (IP یک‌بار ترجمه، همه‌ی IPها عمومی، `CURLOPT_RESOLVE` پین، ریدایرکت هرگز). هدرهای Host، Content-Length، Content-Type و مانند آن و CRLF ممنوع است؛ حداکثر ۱۰ هدر؛ هدر احراز هویت آخر نوشته می‌شود (هدر اضافه آن را عوض نمی‌کند).
- فرض من: thinking برای ارائه‌دهنده‌ی سفارشی به شکل `"thinking": {"type": "enabled|disabled"}` فرستاده می‌شود (فقط اگر مدل «thinking دارد» علامت خورده)؛ قالب هر ارائه‌دهنده‌ی دیگر ممکن است فرق کند و باید بعد از «تست اتصال» وارسی شود.
- ai-service باید `ALLOWED_PROVIDERS` شامل `custom` داشته باشد (پیش‌فرض تازه). دو صفحه‌ی جدید در «ابزارها»: ارائه‌دهنده‌های سفارشی و مدل‌های هوش مصنوعی (فقط مدیر کل، با policy). «تست اتصال» هر مدل چند توکن می‌فرستد.

### بند ۲: مقصد SFTP برای کپی بیرونی بکاپ

- بسته‌های `league/flysystem-aws-s3-v3`، `league/flysystem-ftp` و `league/flysystem-sftp-v3` در composer.json نصب شد (تصمیم قبلی «بدون پکیج» لغو). `league/flysystem-ftp` به افزونه‌ی PHP `ext-ftp` نیاز دارد (روی سرور `php8.5-ftp` یا همراه php-common؛ در GitHub Actions با `extensions: ftp`).
- SFTP: میزبان، پورت (۲۲)، نام کاربری، رمز یا کلید خصوصی (+ رمز کلید)، مسیر. رمز و کلید با `Crypt` (APP_KEY) در تنظیم `backup_sftp_secrets` رمزنگاری‌شده‌اند، در فرم فقط «تنظیم شده» دیده می‌شود، فیلد خالی = بدون تغییر، و در لاگ و پیام خطا نمی‌آیند.
- اثرانگشت کلید سرور (`SHA256:…` استاندارد OpenSSH): بار اول که «تست اتصال» موفق شد ذخیره می‌شود (TOFU)؛ از آن پس هر اتصال **پیش از ورود** آن را می‌سنجد. اگر عوض شده بود: هیچ رمزی فرستاده نمی‌شود، هشدار قرمز ثبت می‌شود و ارسال متوقف می‌ماند تا مدیر کل «پذیرفتن اثرانگشت جدید» را بزند. «تست اتصال» یک فایل کوچک می‌نویسد، می‌خواند و پاک می‌کند.

### بند ۳: شفافیت مقصد بکاپ

- مقصدها (S3، FTP، SFTP) هرکدام روشن/خاموش و نگهداری جدا (تعداد یا روز) دارند؛ برای هر نوع پشتیبان تیک‌های «کپی به S3 / FTP / SFTP» هست و فقط روی مقصدِ روشن اثر دارد. پیش‌فرض: همه تیک‌خورده (تنظیم قدیمی «یک مقصد» خودکار به ساختار تازه تبدیل می‌شود).
- نوع‌های جدول مقصد: «دیتابیس» (فقط دیتابیس)، «فول» (دیتابیس + رسانه و فایل‌ها) و در حالت دوم «تغییرات روزانه». چون رسانه جزو فایل‌هاست، ردیف جدا برای «رسانه» نیست (تفسیر من).
- نتیجه‌ی هر مقصد برای هر پشتیبان در فایل جانبی محلی `{نام}.offsite.json` ثبت می‌شود ({ok، زمان، خطای کوتاه فارسی}) و در فهرست پشتیبان‌ها دیده می‌شود؛ این فایل به مقصد کپی نمی‌شود. خطای یک مقصد بقیه را نمی‌ایستاند.
