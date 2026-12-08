<?php

namespace Tests\Feature\Backup;

use App\Filament\Pages\BackupManagement;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\OffsiteCopier;
use App\Services\Backup\SftpDestination;
use App\Services\Backup\SftpSecrets;
use App\Services\SettingService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Livewire\Livewire;
use Mockery;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Net\SFTP;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** مقصدهای بیرونی (S3، FTP، SFTP): تیک هر نوع، نتیجه‌ی هر مقصد کنار پشتیبان، SFTP با اثرانگشت و رمزنگاری، جدول شفاف مقصد */
class BackupDestinationsTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    /** یک کلید عمومی ssh-ed25519 ثابت (فقط برای محاسبه‌ی اثرانگشت؛ کلید خصوصی وجود ندارد) */
    private const HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

    private const OTHER_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIB3dQkzF5mWk2r3yH8mYp1oP0m0o9xYb2Y6Hj1s8QdAa';

    private BackupSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake(BackupCatalog::DISK);
        $this->schedule = app(BackupSchedule::class);
    }

    private function putBackup(string $type, string $stamp, ?string $base = null): string
    {
        $name = "ava-news-{$type}-{$stamp}";
        $disk = Storage::disk(BackupCatalog::DISK);
        $disk->put(BackupCatalog::DIRECTORY."/{$name}.zip", 'zip-'.$name);
        $disk->put(BackupCatalog::DIRECTORY."/{$name}.manifest.json", '{}');
        $disk->put(BackupCatalog::DIRECTORY."/{$name}.health.json", json_encode(['status' => 'healthy', 'checked_at' => now()->toIso8601String(), 'problems' => []]));
        $disk->put(BackupCatalog::DIRECTORY."/{$name}.meta.json", json_encode(['name' => $name, 'type' => $type, 'created_at' => now()->toIso8601String(), 'parts' => ["{$name}.zip"], 'counts' => []] + ($base !== null ? ['base' => $base] : [])));

        return $name;
    }

    // ---- تیک هر نوع و مقصد ----

    public function test_each_backup_type_is_copied_only_to_its_ticked_enabled_destinations_and_results_are_recorded(): void
    {
        Storage::fake('s3');
        Storage::fake('ftp');
        $this->schedule->save([
            'destinations' => ['s3' => ['enabled' => true, 'path' => 'a'], 'ftp' => ['enabled' => true, 'path' => 'b']],
            'db' => ['offsite' => ['s3' => true, 'ftp' => false, 'sftp' => false]],
            'full' => ['offsite' => ['s3' => false, 'ftp' => true, 'sftp' => false]],
        ]);
        $db = $this->putBackup('db', '2026-11-10-03-00-00');
        $full = $this->putBackup('full', '2026-11-10-02-30-00');

        $this->assertSame(['s3'], $this->schedule->targetsFor('db'));
        $this->assertSame(['ftp'], $this->schedule->targetsFor('full'));

        $this->assertTrue(app(OffsiteCopier::class)->copy($db));
        $this->assertTrue(app(OffsiteCopier::class)->copy($full));

        $this->assertTrue(Storage::disk('s3')->exists("a/{$db}.zip"));
        $this->assertFalse(Storage::disk('ftp')->exists("b/{$db}.zip"));
        $this->assertTrue(Storage::disk('ftp')->exists("b/{$full}.zip"));
        $this->assertFalse(Storage::disk('s3')->exists("a/{$full}.zip"));
        // فایل نتیجه‌ی ارسال فقط محلی است
        $this->assertSame([], array_filter(Storage::disk('s3')->allFiles(), fn (string $path): bool => str_ends_with($path, '.offsite.json')));

        $set = app(BackupCatalog::class)->find($db);
        $this->assertTrue($set['offsite']['s3']['ok']);
        $this->assertArrayNotHasKey('ftp', $set['offsite']);
    }

    public function test_a_failing_destination_is_recorded_per_backup_without_stopping_others(): void
    {
        Storage::fake('s3');
        // پکیج FTP نصب است ولی اتصال env تنظیم نیست؛ نوشتن ناموفق می‌شود
        $this->schedule->save(['destinations' => ['s3' => ['enabled' => true, 'path' => 'a'], 'ftp' => ['enabled' => true, 'path' => 'b']]]);
        $name = $this->putBackup('db', '2026-11-10-03-00-00');

        $this->assertFalse(app(OffsiteCopier::class)->copy($name));

        $offsite = app(BackupCatalog::class)->find($name)['offsite'];
        $this->assertTrue($offsite['s3']['ok']);
        $this->assertFalse($offsite['ftp']['ok']);
        $this->assertNotEmpty($offsite['ftp']['error']);
        $this->assertTrue(Storage::disk('s3')->exists("a/{$name}.zip"));
    }

    public function test_sftp_destination_directory_is_created_before_backup_upload(): void
    {
        $this->configureSftp(['host_fingerprint' => SftpDestination::fingerprintOf(self::HOST_KEY)]);
        $client = Mockery::mock(SFTP::class);
        $client->shouldReceive('getServerPublicHostKey')->once()->andReturn(self::HOST_KEY);
        $client->shouldReceive('login')->once()->andReturnTrue();
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('makeDirectory')->once()->with('');
        $destination = new SftpDestination(
            $this->schedule,
            app(SftpSecrets::class),
            app(SettingService::class),
            fn (string $host, int $port, int $timeout): SFTP => $client,
            fn () => $disk,
        );

        $destination->disk();
    }

    public function test_nothing_is_copied_when_no_destination_is_enabled_or_ticked(): void
    {
        Storage::fake('s3');
        $name = $this->putBackup('full', '2026-11-10-02-30-00');

        $this->assertTrue(app(OffsiteCopier::class)->copy($name));
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame([], app(BackupCatalog::class)->find($name)['offsite']);

        $this->schedule->save(['destinations' => ['s3' => ['enabled' => true]], 'full' => ['offsite' => ['s3' => false]]]);
        $this->assertSame([], $this->schedule->targetsFor('full'));
    }

    public function test_old_single_destination_setting_is_converted_to_the_new_structure(): void
    {
        app(SettingService::class)->set(BackupSchedule::KEY, ['offsite' => ['enabled' => true, 'disk' => 'ftp', 'path' => 'old/path', 'keep_mode' => 'days', 'keep_days' => 10]]);

        $ftp = $this->schedule->destination('ftp');
        $this->assertTrue($ftp['enabled']);
        $this->assertSame('old/path', $ftp['path']);
        $this->assertSame(10, $ftp['keep_days']);
        $this->assertFalse($this->schedule->destination('s3')['enabled']);
        // پشتیبان‌های قدیمی بعد از تبدیل همچنان به همان مقصد می‌روند
        $this->assertSame(['ftp'], $this->schedule->targetsFor('full'));
    }

    // ---- SFTP: رمزنگاری و اثرانگشت ----

    public function test_fingerprint_uses_the_standard_openssh_sha256_format(): void
    {
        // sha256 بدنه‌ی base64 کلید، با base64 بدون = و پیشوند SHA256:
        $expected = 'SHA256:'.rtrim(base64_encode(hash('sha256', base64_decode(explode(' ', self::HOST_KEY)[1]), true)), '=');

        $this->assertSame($expected, SftpDestination::fingerprintOf(self::HOST_KEY));
        $this->assertMatchesRegularExpression('/^SHA256:[A-Za-z0-9+\/]{43}$/', $expected);
        $this->expectException(\RuntimeException::class);
        SftpDestination::fingerprintOf('ssh-ed25519 not-base64!!');
    }

    public function test_sftp_secrets_are_encrypted_at_rest_never_returned_and_empty_means_unchanged(): void
    {
        $secrets = app(SftpSecrets::class);
        $secrets->set('password', 'very-secret-password');
        $secrets->set('private_key', "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----");

        $raw = json_encode(DB::table('settings')->get());
        $this->assertStringNotContainsString('very-secret-password', $raw);
        $this->assertStringNotContainsString('BEGIN OPENSSH', $raw);
        $this->assertSame('very-secret-password', $secrets->get('password'));
        $this->assertSame(['password' => true, 'private_key' => true, 'passphrase' => false], $secrets->status());

        $secrets->set('password', '');
        $secrets->set('password', null);
        $this->assertSame('very-secret-password', $secrets->get('password'), 'مقدار خالی بدون تغییر است');

        $secrets->forget('password');
        $this->assertNull($secrets->get('password'));
        $this->assertNull($secrets->get('unknown'));
    }

    /** @return SftpDestination مقصد با کلاینت ساختگی که کلید و نتیجه‌ی ورود را برمی‌گرداند */
    private function destination(string $hostKey, bool $loginOk = true, ?array &$calls = null, ?string &$root = null): SftpDestination
    {
        $calls = ['login' => 0, 'connect' => 0, 'credential' => null];
        $client = Mockery::mock(SFTP::class);
        $client->shouldReceive('getServerPublicHostKey')->andReturn($hostKey);
        $client->shouldReceive('login')->andReturnUsing(function (string $user, mixed $credential) use (&$calls, $loginOk): bool {
            $calls['login']++;
            $calls['credential'] = $credential;

            return $loginOk;
        });
        $root = storage_path('framework/testing/sftp-'.bin2hex(random_bytes(3)));
        mkdir($root, 0777, true);
        $adapter = new LocalFilesystemAdapter($root);

        return new SftpDestination(
            $this->schedule,
            app(SftpSecrets::class),
            app(SettingService::class),
            function () use ($client, &$calls) {
                $calls['connect']++;

                return $client;
            },
            fn () => new FilesystemAdapter(new Filesystem($adapter), $adapter),
        );
    }

    private function configureSftp(array $override = []): void
    {
        $this->schedule->save(['destinations' => ['sftp' => $override + ['enabled' => true, 'host' => 'backup.example.com', 'port' => 22, 'username' => 'backup', 'auth_type' => 'password', 'path' => '/srv/backups']]]);
        app(SftpSecrets::class)->set('password', 'pw-123456');
    }

    public function test_first_connection_test_only_shows_the_fingerprint_and_sends_no_secret_until_the_admin_confirms(): void
    {
        $this->configureSftp();
        $expected = SftpDestination::fingerprintOf(self::HOST_KEY);

        $first = $this->destination(self::HOST_KEY, calls: $calls)->test();
        $this->assertFalse($first['ok']);
        $this->assertTrue($first['needs_confirmation']);
        $this->assertSame($expected, $first['fingerprint']);
        $this->assertSame(0, $calls['login'], 'پیش از تأیید هیچ رمزی فرستاده نمی‌شود');
        $this->assertSame('', $this->schedule->destination('sftp')['host_fingerprint']);
        $this->assertSame($expected, $this->schedule->destination('sftp')['pending_fingerprint']);

        // ارسال پشتیبان هم تا تأیید متوقف است
        $name = $this->putBackup('db', '2026-11-10-03-00-00');
        $this->app->instance(SftpDestination::class, $this->destination(self::HOST_KEY));
        $this->assertFalse(app(OffsiteCopier::class)->copy($name));

        // تأیید فقط با همان مقدارِ نمایش‌داده‌شده
        $this->assertFalse($this->destination(self::HOST_KEY)->confirmFingerprint(SftpDestination::fingerprintOf(self::OTHER_KEY)));
        $this->assertTrue($this->destination(self::HOST_KEY)->confirmFingerprint($expected));
        $this->assertSame($expected, $this->schedule->destination('sftp')['host_fingerprint']);
        $this->assertSame('', $this->schedule->destination('sftp')['pending_fingerprint']);

        // بعد از تأیید: ورود، ساخت پوشه، نوشتن، خواندن و پاک کردن؛ چیزی روی مقصد نمی‌ماند
        $second = $this->destination(self::HOST_KEY, calls: $calls, root: $root)->test();
        $this->assertTrue($second['ok']);
        $this->assertFalse($second['needs_confirmation']);
        $this->assertSame(1, $calls['login']);
        $this->assertSame(['.', '..'], scandir($root), 'پوشه و فایل آزمایشی پاک شده‌اند');
    }

    public function test_generated_key_pair_keeps_the_private_key_encrypted_and_logs_in_with_it(): void
    {
        $this->configureSftp(['auth_type' => 'password', 'host_fingerprint' => SftpDestination::fingerprintOf(self::HOST_KEY)]);
        app(SftpSecrets::class)->set('passphrase', 'old-pass');

        $publicKey = $this->destination(self::HOST_KEY)->generateKeyPair();

        $this->assertMatchesRegularExpression('/^ssh-ed25519 [A-Za-z0-9+\/=]+ ava-news-backup$/', $publicKey);
        $sftp = $this->schedule->destination('sftp');
        $this->assertSame(['key', $publicKey], [$sftp['auth_type'], $sftp['public_key']]);
        $private = (string) app(SftpSecrets::class)->get('private_key');
        $this->assertStringContainsString('OPENSSH PRIVATE KEY', $private);
        $this->assertNull(app(SftpSecrets::class)->get('passphrase'));
        // کلید خصوصی فقط رمزنگاری‌شده در دیتابیس است و در هیچ فایل عمومی یا لاگ نیست
        $this->assertStringNotContainsString('OPENSSH PRIVATE KEY', json_encode(DB::table('settings')->get()));
        $this->assertStringNotContainsString(substr(trim(explode("\n", trim($private))[1]), 0, 30), json_encode(DB::table('activity_log')->get()));

        // ورود با همان کلید ساخته‌شده انجام می‌شود (کلید عمومی‌اش همان است که نمایش داده شد)
        $this->destination(self::HOST_KEY, calls: $calls)->test();
        $this->assertSame(1, $calls['login']);
        $this->assertInstanceOf(PrivateKey::class, $calls['credential']);
        $this->assertSame(explode(' ', $publicKey)[1], explode(' ', trim($calls['credential']->getPublicKey()->toString('OpenSSH')))[1]);
    }

    public function test_panel_generates_key_shows_public_key_and_confirms_fingerprint(): void
    {
        $this->configureSftp(['added' => true, 'auth_type' => 'key']);
        $this->app->instance(SftpDestination::class, $this->destination(self::HOST_KEY));
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $page = Livewire::test(BackupManagement::class)->call('showTab', 'destinations')
            ->assertSee('ساخت جفت کلید SSH')
            ->callAction('generateSftpKey')
            ->assertNotified('جفت کلید ساخته شد');
        $publicKey = $this->schedule->destination('sftp')['public_key'];
        $page->assertSee($publicKey)->assertDontSee('PRIVATE KEY');

        $page->call('testDestination', 'sftp')->assertNotified('اثرانگشت کلید سرور را تأیید کنید')
            ->assertSee('تأیید اثرانگشت')->assertSee(SftpDestination::fingerprintOf(self::HOST_KEY));
        $page->call('confirmSftpFingerprint', 'SHA256:wrong')->assertNotified('اثرانگشت تأیید نشد');
        $page->call('confirmSftpFingerprint', SftpDestination::fingerprintOf(self::HOST_KEY))->assertNotified('اثرانگشت تأیید و ذخیره شد');
        $this->assertSame(SftpDestination::fingerprintOf(self::HOST_KEY), $this->schedule->destination('sftp')['host_fingerprint']);
        $page->call('testDestination', 'sftp')->assertNotified('اتصال SFTP برقرار است');
    }

    public function test_changed_host_fingerprint_stops_before_login_raises_an_alert_and_blocks_copying_until_accepted(): void
    {
        $this->configureSftp(['host_fingerprint' => SftpDestination::fingerprintOf(self::HOST_KEY)]);

        $result = $this->destination(self::OTHER_KEY, calls: $calls)->test();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('اثرانگشت', (string) $result['error']);
        $this->assertSame(0, $calls['login'], 'هیچ رمزی به سرور مشکوک فرستاده نمی‌شود');
        $this->assertNotNull(app(SftpDestination::class)->alert());

        // با هشدار فعال، حتی کلید درست هم اتصال نمی‌گیرد (تا تأیید مدیر)
        $blocked = $this->destination(self::HOST_KEY, calls: $calls)->test();
        $this->assertFalse($blocked['ok']);
        $this->assertSame(0, $calls['connect']);

        // ارسال پشتیبان به SFTP متوقف می‌ماند و در وضعیت همان پشتیبان ثبت می‌شود
        $name = $this->putBackup('db', '2026-11-10-03-00-00');
        $this->app->instance(SftpDestination::class, $this->destination(self::HOST_KEY));
        $this->assertFalse(app(OffsiteCopier::class)->copy($name));
        $this->assertFalse(app(BackupCatalog::class)->find($name)['offsite']['sftp']['ok']);

        // مدیر کل اثرانگشت جدید را می‌پذیرد؛ دوباره یاد گرفته می‌شود
        $accept = $this->destination(self::OTHER_KEY);
        $accept->acceptNewFingerprint();
        $this->assertNull($accept->alert());
        $this->assertSame('', $this->schedule->destination('sftp')['host_fingerprint']);
        $this->assertTrue($this->destination(self::OTHER_KEY)->test()['needs_confirmation']);
    }

    public function test_sftp_login_failure_and_incomplete_settings_give_safe_persian_errors(): void
    {
        // تنظیم ناقص
        $incomplete = $this->destination(self::HOST_KEY);
        $this->assertFalse($incomplete->configured());
        $this->assertFalse($incomplete->test()['ok']);

        $this->configureSftp(['host_fingerprint' => SftpDestination::fingerprintOf(self::HOST_KEY)]);
        $failed = $this->destination(self::HOST_KEY, loginOk: false)->test();
        $this->assertFalse($failed['ok']);
        $this->assertStringNotContainsString('pw-123456', (string) $failed['error']);
        $this->assertStringContainsString('ورود', (string) $failed['error']);
    }

    public function test_copy_to_sftp_uses_the_pinned_connection_and_records_success(): void
    {
        $this->configureSftp(['host_fingerprint' => SftpDestination::fingerprintOf(self::HOST_KEY)]);
        $this->app->instance(SftpDestination::class, $this->destination(self::HOST_KEY));
        $name = $this->putBackup('full', '2026-11-10-02-30-00');

        $this->assertTrue(app(OffsiteCopier::class)->copy($name));

        $this->assertTrue(app(BackupCatalog::class)->find($name)['offsite']['sftp']['ok']);
    }

    // ---- پنل ----

    public function test_panel_saves_sftp_secrets_encrypted_and_never_shows_them_back(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $form = [
            'type' => 'sftp', 'enabled' => true, 'host' => 'backup.example.com', 'port' => 2222, 'username' => 'backup', 'auth_type' => 'password', 'path' => '/srv/ava',
            'keep_mode' => 'count', 'keep_count' => 5, 'copy_full' => false, 'copy_db' => true, 'copy_diff' => false, 'sftp_password' => 'panel-secret-pw',
        ];

        $component = Livewire::test(BackupManagement::class)
            ->call('showTab', 'destinations')
            ->callAction('editDestination', $form, ['destination' => 'sftp'])
            ->assertHasNoActionErrors();

        $sftp = $this->schedule->destination('sftp');
        $this->assertTrue($sftp['added']);
        $this->assertSame(['backup.example.com', 2222, 'backup', '/srv/ava'], [$sftp['host'], $sftp['port'], $sftp['username'], $sftp['path']]);
        $this->assertSame('panel-secret-pw', app(SftpSecrets::class)->get('password'));
        $this->assertStringNotContainsString('panel-secret-pw', json_encode(DB::table('settings')->get()));
        $this->assertStringNotContainsString('panel-secret-pw', json_encode(DB::table('activity_log')->get()));
        $component->assertDontSee('panel-secret-pw');
        // تیک‌های «کپی به این مقصد» داخل همین فرم‌اند
        $this->assertSame(['sftp'], $this->schedule->targetsFor('db'));
        $this->assertSame([], $this->schedule->targetsFor('full'));

        // ویرایش دوباره با فیلد خالی رمز را عوض نمی‌کند
        $component->callAction('editDestination', ['sftp_password' => null] + $form, ['destination' => 'sftp']);
        $this->assertSame('panel-secret-pw', app(SftpSecrets::class)->get('password'));

        // حذف مقصد: از فهرست می‌رود، غیرفعال می‌شود و رمز پاک می‌شود
        $component->callAction('removeDestination', arguments: ['destination' => 'sftp']);
        $this->assertFalse($this->schedule->destination('sftp')['added']);
        $this->assertFalse($this->schedule->destination('sftp')['enabled']);
        $this->assertNull(app(SftpSecrets::class)->get('password'));
    }

    public function test_destination_list_is_compact_with_add_button_and_type_first_form(): void
    {
        Storage::fake('s3');
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $page = Livewire::test(BackupManagement::class)->call('showTab', 'destinations');

        // هنوز مقصدی نیست: پیام خالی و دکمه‌ی افزودن (هر سه نوع در دسترس)
        $this->assertSame([], $page->instance()->destinationList());
        $page->assertSee('هنوز مقصدی اضافه نشده')->assertSee('افزودن مقصد');
        $this->assertSame(['s3', 'ftp', 'sftp'], array_keys($page->instance()->availableDestinationTypes()));

        // افزودن S3: فقط فیلدهای S3 (بدون میزبان/رمز SFTP) لازم است
        $page->callAction('editDestination', ['type' => 's3', 'enabled' => true, 'path' => 'bk', 'keep_mode' => 'days', 'keep_days' => 30, 'copy_full' => true, 'copy_db' => false, 'copy_diff' => false])
            ->assertHasNoActionErrors();

        $list = $page->instance()->destinationList();
        $this->assertCount(1, $list);
        $this->assertSame(['s3', 'S3', true, 'کامل'], [$list[0]['key'], $list[0]['label'], $list[0]['enabled'], $list[0]['targets']]);
        $this->assertSame('هنوز ارسالی نشده', $list[0]['last']);
        $this->assertSame(['ftp', 'sftp'], array_keys($page->instance()->availableDestinationTypes()));
        $this->assertSame(30, $this->schedule->destination('s3')['keep_days']);

        // پس از ارسال، آخرین وضعیت در فهرست می‌آید
        $name = $this->putBackup('full', '2026-11-10-02-30-00');
        app(OffsiteCopier::class)->copy($name);
        $this->assertSame('موفق', explode(' — ', Livewire::test(BackupManagement::class)->instance()->destinationList()[0]['last'])[0]);

        // نوع اتصال الزامی و فقط از نوع‌های موجود
        $page->callAction('editDestination', ['type' => 'dropbox', 'enabled' => true])->assertHasActionErrors(['type']);
    }

    public function test_panel_shows_destination_table_per_backup_destination_status_and_fingerprint_alert(): void
    {
        Storage::fake('s3');
        $this->schedule->save(['destinations' => ['s3' => ['enabled' => true, 'path' => 'a']], 'db' => ['offsite' => ['s3' => true, 'ftp' => false, 'sftp' => false]], 'full' => ['offsite' => ['s3' => false, 'ftp' => false, 'sftp' => false]]]);
        $name = $this->putBackup('db', '2026-11-10-03-00-00');
        app(OffsiteCopier::class)->copy($name);
        app(SettingService::class)->set(SftpDestination::ALERT_KEY, 'اثرانگشت کلید سرور SFTP عوض شد؛ آزمایش.');
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $page = Livewire::test(BackupManagement::class);
        $rows = collect($page->instance()->destinationTable())->keyBy('label');

        $this->assertSame('محلی + S3', $rows['دیتابیس (فقط دیتابیس)']['where']);
        $this->assertSame('فقط محلی (روی همین سرور)', $rows['کامل (دیتابیس + رسانه و فایل‌ها)']['where']);
        $this->assertStringContainsString('نسخه', $rows['دیتابیس (فقط دیتابیس)']['keep']);

        $page->assertSee($name)->assertSee('S3: ارسال شد');
        $page->call('showTab', 'destinations')->assertSee('هر پشتیبان کجا ذخیره می‌شود؟')->assertSee('اثرانگشت کلید سرور SFTP عوض شد')->assertSee('پذیرفتن اثرانگشت جدید');
    }

    public function test_only_super_admin_can_run_destination_tests_and_fingerprint_actions(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->get(BackupManagement::getUrl())->assertForbidden();

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Storage::fake('s3');
        $this->schedule->save(['destinations' => ['s3' => ['enabled' => true, 'path' => 'probe']]]);

        Livewire::test(BackupManagement::class)->call('testDestination', 's3')->assertNotified('اتصال S3 برقرار است');
        $this->assertSame([], Storage::disk('s3')->allFiles('probe'), 'فایل آزمایشی پاک می‌شود');
        Livewire::test(BackupManagement::class)->call('testDestination', 'dropbox')->assertForbidden();
    }

    public function test_drivers_for_all_three_destinations_are_installed_without_a_programmer(): void
    {
        $this->assertSame(['s3' => true, 'ftp' => true, 'sftp' => true], OffsiteCopier::driversInstalled());
    }
}
