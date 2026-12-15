{{-- پشتیبان‌گیری و بازگردانی: کامل در برابر فقط دیتابیس، سلامت، دانلود تکه‌ها، و بازگردانی با تایپ کلمه‌ی تأیید. همه‌ی متن‌ها escape می‌شوند. --}}
@php
    $restoreSet = collect($this->backups())->firstWhere('name', $restoreTarget);
    $report = $this->lastRestore();
@endphp
<x-filament-panels::page>
    <div dir="rtl" style="display:grid;gap:1.25rem;">
        <div style="display:flex;gap:.5rem;border-bottom:1px solid rgba(128,128,128,.3);padding-bottom:.5rem;" role="tablist">
            <x-filament::button wire:click="showTab('backups')" :color="$tab === 'backups' ? 'primary' : 'gray'" size="sm" data-tab="backups">پشتیبان‌ها</x-filament::button>
            <x-filament::button wire:click="showTab('schedule')" :color="$tab === 'schedule' ? 'primary' : 'gray'" size="sm" data-tab="schedule">زمان‌بندی</x-filament::button>
            <x-filament::button wire:click="showTab('destinations')" :color="$tab === 'destinations' ? 'primary' : 'gray'" size="sm" data-tab="destinations">مقصدها</x-filament::button>
            <x-filament::button wire:click="showTab('restore')" :color="$tab === 'restore' ? 'danger' : 'gray'" size="sm" data-tab="restore">بازگردانی</x-filament::button>
        </div>

        @if (in_array($tab, ['backups', 'restore'], true) && $this->restoreRunning())
            <div style="border:2px solid #d97706;border-radius:.5rem;padding:.75rem 1rem;background:rgba(217,119,6,.08);" data-restore-running>
                <strong>بازگردانی هم‌اکنون در حال اجراست.</strong>
                تا پایان، سایت می‌تواند کند شود و داده‌ها در حال جایگزینی‌اند. این صفحه را نبندید؛ گزارش پس از پایان تازه می‌شود.
            </div>
        @endif

        @if ($tab === 'schedule')
            <div style="display:grid;gap:1rem;" data-schedule-tab>
                <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;" data-schedule-status>
                    <legend style="font-weight:700;padding:0 .5rem;">وضعیت</legend>
                    @foreach ($this->scheduleStatus() as $row)
                        <div style="padding:.25rem 0;">
                            <strong>{{ $row['label'] }}</strong>:
                            بکاپ بعدی: <strong>{{ $row['next'] }}</strong> — آخرین بکاپ موفق: <strong>{{ $row['last'] }}</strong>
                            @if ($row['overdue'])
                                <span style="color:#dc2626;font-weight:700;" data-overdue="{{ $row['label'] }}">— عقب‌افتاده است</span>
                            @endif
                        </div>
                    @endforeach
                </fieldset>

                <form wire:submit="saveSchedule" style="display:grid;gap:1rem;">
                    {{ $this->form }}
                    <div style="display:flex;flex-wrap:wrap;gap:.5rem;">
                        <x-filament::button type="submit">ذخیره‌ی زمان‌بندی</x-filament::button>
                    </div>
                </form>
            </div>
        @elseif ($tab === 'destinations')
            <div style="display:grid;gap:1rem;" data-destinations-tab>
                @if ($this->sftpAlert() !== null)
                    <div style="border:2px solid #dc2626;border-radius:.5rem;padding:.75rem 1rem;color:#dc2626;font-weight:700;" data-sftp-alert>
                        {{ $this->sftpAlert() }}
                        <div style="margin-top:.5rem;"><x-filament::button wire:click="acceptSftpFingerprint" color="danger" size="sm">پذیرفتن اثرانگشت جدید</x-filament::button></div>
                    </div>
                @endif

                @if (($pendingFingerprint = $this->pendingSftpFingerprint()) !== null)
                    <div style="border:2px solid #d97706;border-radius:.5rem;padding:.75rem 1rem;" data-sftp-pending>
                        <strong>اثرانگشت کلید سرور SFTP منتظر تأیید شماست:</strong>
                        <div dir="ltr" style="font-family:monospace;margin:.35rem 0;word-break:break-all;">{{ $pendingFingerprint }}</div>
                        <div style="font-size:.85rem;">آن را با خروجی <code dir="ltr">ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</code> روی سرور مقصد مقایسه کنید. تا تأیید، هیچ رمز یا کلیدی به آن سرور فرستاده نمی‌شود.</div>
                        <div style="margin-top:.5rem;"><x-filament::button wire:click="confirmSftpFingerprint('{{ $pendingFingerprint }}')" color="warning" size="sm">تأیید اثرانگشت</x-filament::button></div>
                    </div>
                @endif

                <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;" data-destination-table>
                    <legend style="font-weight:700;padding:0 .5rem;">هر پشتیبان کجا ذخیره می‌شود؟</legend>
                    <table style="width:100%;border-collapse:collapse;font-size:.9rem;">
                        <thead><tr style="text-align:right;"><th style="padding:.3rem;">نوع پشتیبان</th><th style="padding:.3rem;">مقصد</th><th style="padding:.3rem;">نگهداری</th></tr></thead>
                        <tbody>
                            @foreach ($this->destinationTable() as $row)
                                <tr style="border-top:1px solid rgba(128,128,128,.2);{{ $row['active'] ? '' : 'opacity:.55;' }}" data-dest-row>
                                    <td style="padding:.3rem;"><strong>{{ $row['label'] }}</strong>@unless ($row['active']) <span style="font-size:.8rem;">(خاموش)</span> @endunless</td>
                                    <td style="padding:.3rem;">{{ $row['where'] }}</td>
                                    <td style="padding:.3rem;">{{ $row['keep'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </fieldset>

                <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;" data-destination-list>
                    <legend style="font-weight:700;padding:0 .5rem;">مقصدهای بیرونی (خارج از این سرور)</legend>
                    @forelse ($this->destinationList() as $row)
                        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.5rem;padding:.4rem 0;border-top:1px solid rgba(128,128,128,.15);{{ $row['enabled'] ? '' : 'opacity:.6;' }}" data-destination="{{ $row['key'] }}">
                            <div>
                                <strong>{{ $row['label'] }}</strong>
                                <span style="font-size:.85rem;">— {{ $row['enabled'] ? 'فعال' : 'غیرفعال' }} — شامل: {{ $row['targets'] }}</span>
                                <div style="font-size:.85rem;color:{{ $row['last_ok'] === null ? 'inherit' : ($row['last_ok'] ? '#16a34a' : '#dc2626') }};">آخرین ارسال: {{ $row['last'] }}@unless ($row['driver']) — پکیج نصب نیست @endunless</div>
                            </div>
                            <div style="display:flex;flex-wrap:wrap;gap:.4rem;">
                                <x-filament::button size="sm" color="gray" wire:click="testDestination('{{ $row['key'] }}')">تست اتصال</x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('editDestination', { destination: '{{ $row['key'] }}' })">ویرایش</x-filament::button>
                                @if ($row['key'] === 'sftp')
                                    <x-filament::button size="sm" color="gray" wire:click="mountAction('generateSftpKey')" data-generate-key>ساخت جفت کلید SSH</x-filament::button>
                                @endif
                                <x-filament::button size="sm" color="danger" wire:click="mountAction('removeDestination', { destination: '{{ $row['key'] }}' })">حذف</x-filament::button>
                            </div>
                            @if ($row['key'] === 'sftp' && ($publicKey = $this->sftpPublicKey()) !== null)
                                <div style="flex-basis:100%;font-size:.85rem;" data-sftp-public-key>
                                    کلید عمومی (این را در فایل <code dir="ltr">~/.ssh/authorized_keys</code> کاربر بکاپ روی سرور مقصد بگذارید؛ کلید خصوصی فقط رمزنگاری‌شده روی همین سرور است):
                                    <textarea readonly dir="ltr" rows="2" onclick="this.select()" style="width:100%;font-family:monospace;font-size:.8rem;padding:.4rem;border:1px solid rgba(128,128,128,.4);border-radius:.4rem;margin-top:.25rem;">{{ $publicKey }}</textarea>
                                </div>
                            @endif
                        </div>
                    @empty
                        <p style="opacity:.8;">هنوز مقصدی اضافه نشده؛ پشتیبان‌ها فقط روی همین سرور می‌مانند.</p>
                    @endforelse
                    @if (count($this->availableDestinationTypes()) > 0)
                        <div style="margin-top:.5rem;"><x-filament::button wire:click="mountAction('editDestination')" data-add-destination>افزودن مقصد</x-filament::button></div>
                    @endif
                </fieldset>
            </div>
        @elseif ($tab === 'restore')
            <div style="display:grid;gap:1rem;" data-restore-tab>
                <p style="opacity:.85;">
                    بازگردانی، داده‌ی فعلی را با محتوای پشتیبان جایگزین می‌کند: <strong>دیتابیس</strong> همیشه برمی‌گردد و در پشتیبان
                    «کامل» یا «تغییرات»، <strong>همه‌ی فایل‌ها</strong> (تصویرها، رسانه‌ها، لوگو و…) هم برمی‌گردند.
                    پیش از شروع، سایت یک <strong>پشتیبان ایمنی</strong> می‌گیرد و اگر بازگردانی خراب شود همان برمی‌گردد.
                    اجرا در صف است؛ worker صف باید روشن باشد. پشتیبان خراب بازگردانده نمی‌شود.
                </p>

                <fieldset wire:poll.15s style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
                    <legend style="font-weight:700;padding:0 .5rem;">پشتیبان‌های قابل بازگردانی</legend>
                    @forelse ($this->backups() as $backup)
                        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;padding:.5rem 0;border-bottom:1px solid rgba(128,128,128,.15);" data-restore-row="{{ $backup['name'] }}">
                            <div>
                                <strong dir="ltr">{{ $backup['name'] }}</strong>
                                <div style="opacity:.75;font-size:.85rem;">
                                    {{ $backup['type_label'] }} — {{ $backup['date'] }} — <span dir="ltr">{{ $backup['size'] }}</span>
                                    @if ($backup['base'] !== null) — بر پایه‌ی کامل: <span dir="ltr">{{ $backup['base'] }}</span> @endif
                                </div>
                                <div style="font-size:.85rem;" data-restore-health="{{ $backup['health'] }}">
                                    سلامت: <strong style="color:{{ $backup['health'] === 'healthy' ? '#16a34a' : ($backup['health'] === 'damaged' ? '#dc2626' : 'inherit') }};">{{ $backup['health_label'] }}</strong>
                                </div>
                            </div>
                            <x-filament::button wire:click="startRestore('{{ $backup['name'] }}')" color="danger" size="sm">
                                {{ $backup['legacy'] || $backup['type'] === 'db' ? 'بازگردانی دیتابیس' : 'بازگردانی کامل' }}
                            </x-filament::button>
                        </div>
                    @empty
                        <p style="opacity:.8;">پشتیبانی ثبت نشده است. از دکمه‌های بالای صفحه، فایل یا مسیر سرور را اضافه کنید.</p>
                    @endforelse
                </fieldset>

                @if ($restoreTarget !== '')
                    <fieldset style="border:2px solid #dc2626;border-radius:.5rem;padding:.75rem 1rem;display:grid;gap:.75rem;">
                        <legend style="font-weight:700;padding:0 .5rem;color:#dc2626;">تأیید بازگردانی</legend>
                        <p style="color:#dc2626;font-weight:700;">هشدار: بازگردانی، داده‌ی فعلی را جایگزین می‌کند.</p>
                        <p>
                            @if ($restoreSet !== null && ! $restoreSet['legacy'] && $restoreSet['type'] !== 'db')
                                <strong>دیتابیس و همه‌ی فایل‌ها</strong> (تصویرها و رسانه‌ها) از پشتیبان <strong dir="ltr">{{ $restoreTarget }}</strong> برگردانده می‌شود.
                                هر خبر، نظر و تغییری که بعد از آن پشتیبان ثبت شده از دیتابیس برمی‌گردد. فایل‌های فعلی که در پشتیبان نیستند پاک نمی‌شوند.
                                نسخه‌های گم‌شده‌ی WebP از روی اصل تصویر ساخته می‌شود، و فهرست خبرها و ایندکس جستجو تازه می‌شود.
                            @else
                                فقط <strong>دیتابیس</strong> از پشتیبان <strong dir="ltr">{{ $restoreTarget }}</strong> برگردانده می‌شود و هر چه بعد از آن ثبت شده از دیتابیس برمی‌گردد (فایل‌های رسانه دست نمی‌خورند).
                            @endif
                            قبل از شروع، یک پشتیبان ایمنی تازه ساخته می‌شود و اگر کار خراب شود، همان برگردانده می‌شود. پشتیبان خراب بازگردانده نمی‌شود.
                        </p>
                        <label style="display:grid;gap:.25rem;max-width:22rem;">
                            <span>برای ادامه، کلمه‌ی «بازگردانی» را تایپ کنید</span>
                            <input type="text" wire:model="confirmWord" autocomplete="off" style="padding:.5rem;border:1px solid rgba(128,128,128,.4);border-radius:.5rem;">
                        </label>
                        <div style="display:flex;gap:.5rem;">
                            <x-filament::button wire:click="confirmRestore" color="danger">شروع بازگردانی</x-filament::button>
                            <x-filament::button wire:click="cancelRestore" color="gray">انصراف</x-filament::button>
                        </div>
                    </fieldset>
                @endif

                @if ($report !== null)
                    <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;" data-last-restore>
                        <legend style="font-weight:700;padding:0 .5rem;">گزارش آخرین بازگردانی</legend>
                        <div style="display:grid;gap:.25rem;">
                            <div>پشتیبان: <strong dir="ltr">{{ $report['backup'] }}</strong> — مدت: {{ $report['duration_seconds'] }} ثانیه</div>
                            <div>تعداد خبر: <strong>{{ $report['news'] }}</strong> — تعداد رسانه: <strong>{{ $report['media'] }}</strong></div>
                            <div>فایل بازگردانده‌شده: {{ $report['files']['restored'] ?? 0 }}، بدون تغییر: {{ $report['files']['skipped_same'] ?? 0 }}، ناموفق: {{ count($report['files']['failed'] ?? []) }}</div>
                            <div>خبرهایی که فایل تصویرشان پیدا نشد: <strong>{{ $report['missing_news_images']['count'] ?? 0 }}</strong>
                                @if (! empty($report['missing_news_images']['ids'])) (شناسه: <span dir="ltr">{{ implode(', ', array_slice($report['missing_news_images']['ids'], 0, 10)) }}</span>) @endif
                            </div>
                            <div>ساخت دوباره‌ی WebP در صف: {{ $report['regeneration_queued'] ?? 0 }}</div>
                        </div>
                    </fieldset>
                @endif
            </div>
        @else
        <p style="opacity:.8;">
            پشتیبان <strong>کامل</strong> (دیتابیس + همه‌ی تصویرها و رسانه‌ها، لوگو و واترمارک) و پشتیبان <strong>فقط دیتابیس</strong> طبق «زمان‌بندی» (تب کناری) خودکار گرفته می‌شود.
            از هر نوع فقط به‌اندازه‌ی مدت نگهداری تنظیم‌شده نگه داشته می‌شود. فقط وقتی در تب «مقصدها» مقصدی فعال باشد نسخه‌ای خارج از این سرور هم می‌ماند؛ وگرنه حتماً دانلود و جای دیگری هم نگه دارید.
            پشتیبان‌گیری، بررسی سلامت و بازگردانی در صف اجرا می‌شوند؛ باید worker صف روشن باشد.
        </p>

        <div style="display:flex;flex-wrap:wrap;gap:.5rem;">
            <x-filament::button wire:click="backupNow('full')" wire:loading.attr="disabled">پشتیبان کامل همین حالا</x-filament::button>
            <x-filament::button wire:click="backupNow('db')" wire:loading.attr="disabled" color="gray">فقط دیتابیس همین حالا</x-filament::button>
            @if ($this->scheduleMode() === 'weekly_diff')
                <x-filament::button wire:click="backupNow('diff')" wire:loading.attr="disabled" color="gray">تغییرات همین حالا</x-filament::button>
            @endif
        </div>

        <fieldset wire:poll.15s style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
            <legend style="font-weight:700;padding:0 .5rem;">پشتیبان‌ها</legend>
            @forelse ($this->backups() as $backup)
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;padding:.5rem 0;border-bottom:1px solid rgba(128,128,128,.15);" data-backup="{{ $backup['name'] }}">
                    <div>
                        <strong dir="ltr">{{ $backup['name'] }}</strong>
                        <div style="opacity:.75;font-size:.85rem;">
                            {{ $backup['type_label'] }} — {{ $backup['date'] }} — <span dir="ltr">{{ $backup['size'] }}</span>
                            @if (count($backup['parts']) > 1) — {{ count($backup['parts']) }} تکه @endif
                            @if ($backup['news'] !== null) — {{ $backup['news'] }} خبر، {{ $backup['media'] }} رسانه، {{ $backup['files'] }} فایل @endif
                        </div>
                        @if ($backup['base'] !== null)
                            <div style="font-size:.85rem;opacity:.8;">بر پایه‌ی کامل: <span dir="ltr">{{ $backup['base'] }}</span></div>
                        @endif
                        <div style="font-size:.85rem;margin-top:.15rem;" data-offsite>
                            مقصد: <strong>محلی</strong>
                            @forelse ($backup['offsite'] as $row)
                                — <span data-offsite-row="{{ $row['label'] }}" style="color:{{ $row['ok'] ? '#16a34a' : '#dc2626' }};">{{ $row['label'] }}: {{ $row['text'] }}</span>
                            @empty
                                (کپی بیرونی نشده)
                            @endforelse
                        </div>
                        <div style="font-size:.85rem;margin-top:.15rem;" data-health="{{ $backup['health'] }}">
                            سلامت:
                            <strong style="color:{{ $backup['health'] === 'healthy' ? '#16a34a' : ($backup['health'] === 'damaged' ? '#dc2626' : 'inherit') }};">{{ $backup['health_label'] }}</strong>
                            @foreach ($backup['problems'] as $problem)
                                <div style="opacity:.8;">• {{ $problem }}</div>
                            @endforeach
                        </div>
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:.5rem;">
                        @if (count($backup['parts']) > 1)
                            @foreach ($backup['parts'] as $part)
                                <x-filament::button tag="a" :href="route('filament.admin.backups.download', ['name' => $backup['name'], 'part' => $part])" color="gray" size="sm">دانلود تکه {{ $loop->iteration }}</x-filament::button>
                            @endforeach
                        @else
                            <x-filament::button tag="a" :href="route('filament.admin.backups.download', ['name' => $backup['name'], 'part' => $backup['parts'][0] ?? null])" color="gray" size="sm">دانلود</x-filament::button>
                        @endif
                        @unless ($backup['legacy'])
                            <x-filament::button wire:click="verify('{{ $backup['name'] }}')" color="gray" size="sm">بررسی سلامت</x-filament::button>
                        @endunless
                        <x-filament::button wire:click="startRestore('{{ $backup['name'] }}')" color="danger" size="sm">{{ $backup['legacy'] || $backup['type'] === 'db' ? 'بازگردانی دیتابیس' : 'بازگردانی کامل' }}</x-filament::button>
                    </div>
                </div>
            @empty
                <p style="opacity:.8;">هنوز پشتیبانی ساخته نشده است.</p>
            @endforelse
        </fieldset>

        @endif
    </div>
    <x-filament-actions::modals />
</x-filament-panels::page>
