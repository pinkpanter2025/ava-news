<?php

namespace App\Services\Backup;

use App\Services\SettingService;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;
use League\Flysystem\PhpseclibV3\ConnectionProvider;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use RuntimeException;
use Throwable;

/**
 * مقصد SFTP پشتیبان: اتصال، بررسی اثرانگشت کلید سرور (host fingerprint)، ساخت جفت‌کلید و ساخت دیسک.
 *
 * اثرانگشت (SHA256:…): «تست اتصال» اول فقط کلید سرور را می‌گیرد و اثرانگشتش را «در انتظار تأیید» نشان می‌دهد؛
 * <b>هیچ رمز یا کلیدی تا تأیید مدیر کل به آن سرور فرستاده نمی‌شود</b> (ممکن است سرور جعلی باشد). بعد از تأیید ذخیره می‌شود و
 * از آن پس هر اتصال پیش از ورود آن را می‌سنجد؛ اگر عوض شده بود قطع می‌شود، هشدار ثبت می‌شود و ارسال‌ها متوقف می‌ماند
 * تا مدیر کل صراحتاً اثرانگشت جدید را بپذیرد (acceptNewFingerprint).
 * رمز و کلید خصوصی فقط از SftpSecrets (رمزنگاری‌شده در دیتابیس، بیرون از مسیر وب) خوانده می‌شود و در هیچ پیام یا لاگی نمی‌آید.
 */
class SftpDestination
{
    /** کلید تنظیم هشدار تغییر اثرانگشت (متن فارسی یا خالی) */
    public const ALERT_KEY = 'backup_sftp_alert';

    private const TIMEOUT = 15;

    /** @var (callable(string, int, int): SFTP)|null فقط برای آزمایش: جای SFTP واقعی */
    private $clientFactory;

    /** @var (callable(SFTP): FilesystemAdapter)|null فقط برای آزمایش: جای ساخت دیسک Flysystem */
    private $diskFactory;

    /**
     * @param  (callable(string, int, int): SFTP)|null  $clientFactory
     * @param  (callable(SFTP): FilesystemAdapter)|null  $diskFactory
     */
    public function __construct(
        private readonly BackupSchedule $schedule,
        private readonly SftpSecrets $secrets,
        private readonly SettingService $settings,
        ?callable $clientFactory = null,
        ?callable $diskFactory = null,
    ) {
        $this->clientFactory = $clientFactory;
        $this->diskFactory = $diskFactory;
    }

    /** اثرانگشت استاندارد OpenSSH (SHA256:…) از کلید عمومی سرور به قالب «نوع base64» */
    public static function fingerprintOf(string $publicKey): string
    {
        $parts = preg_split('/\s+/', trim($publicKey)) ?: [];
        $blob = base64_decode($parts[1] ?? '', true);

        if ($blob === false || $blob === '') {
            throw new RuntimeException('کلید عمومی سرور خوانده نشد.');
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /** میزبان، کاربر و یک رمز یا کلید برای ورود تنظیم شده است؟ */
    public function configured(): bool
    {
        $settings = $this->schedule->destination('sftp');

        return $settings['host'] !== '' && $settings['username'] !== ''
            && $this->secrets->get($settings['auth_type'] === 'key' ? 'private_key' : 'password') !== null;
    }

    /** هشدار تغییر اثرانگشت (null اگر ندارد) */
    public function alert(): ?string
    {
        $alert = $this->settings->get(self::ALERT_KEY);

        return is_string($alert) && $alert !== '' ? $alert : null;
    }

    /** مدیر کل اثرانگشت تازه را می‌پذیرد: اثرانگشت قبلی و هشدار پاک می‌شود و «تست اتصال» بعدی اثرانگشت تازه را ذخیره می‌کند */
    public function acceptNewFingerprint(): void
    {
        $this->schedule->save(['destinations' => ['sftp' => ['host_fingerprint' => '', 'pending_fingerprint' => '']]]);
        $this->settings->set(self::ALERT_KEY, '');
    }

    /**
     * مدیر کل اثرانگشتی را که «تست اتصال» نشان داد تأیید می‌کند؛ فقط همان مقدارِ نمایش‌داده‌شده پذیرفته می‌شود
     * (اگر بین نمایش و تأیید عوض شده بود، رد می‌شود تا تأییدِ چیزی که مدیر ندیده ممکن نباشد).
     */
    public function confirmFingerprint(string $shown): bool
    {
        $pending = (string) $this->schedule->destination('sftp')['pending_fingerprint'];
        if ($pending === '' || ! hash_equals($pending, $shown)) {
            return false;
        }

        $this->schedule->save(['destinations' => ['sftp' => ['host_fingerprint' => $pending, 'pending_fingerprint' => '']]]);
        $this->settings->set(self::ALERT_KEY, '');

        return true;
    }

    /**
     * جفت‌کلید تازه‌ی Ed25519 می‌سازد: کلید خصوصی فقط رمزنگاری‌شده در دیتابیس (بیرون از مسیر وب) می‌ماند و هرگز نمایش داده
     * نمی‌شود؛ کلید عمومی برمی‌گردد تا مدیر آن را در authorized_keys سرور مقصد بگذارد. روش ورود هم «کلید» می‌شود.
     */
    public function generateKeyPair(): string
    {
        $private = EC::createKey('Ed25519');
        $publicKey = trim((string) $private->getPublicKey()->toString('OpenSSH', ['comment' => 'ava-news-backup']));

        $this->secrets->set('private_key', (string) $private->toString('OpenSSH'));
        // کلید تازه رمز ندارد (رمزنگاری‌اش با کلید برنامه است)؛ رمزِ کلید قبلی دیگر معنا ندارد
        $this->secrets->forget('passphrase');
        $this->schedule->save(['destinations' => ['sftp' => ['auth_type' => 'key', 'public_key' => $publicKey]]]);

        return $publicKey;
    }

    /**
     * دیسک آماده برای نوشتن (اتصال همین حالا برقرار و اثرانگشت سنجیده می‌شود).
     *
     * @throws RuntimeException پیام فارسی (بدون رمز)
     */
    public function disk(): FilesystemAdapter
    {
        $connection = $this->connect();
        $disk = $this->makeDisk($connection['client']);
        $path = (string) $this->schedule->destination('sftp')['path'];

        if ($path !== '') {
            $disk->makeDirectory('');
        }

        return $disk;
    }

    private function makeDisk(SFTP $client): FilesystemAdapter
    {
        if ($this->diskFactory !== null) {
            return ($this->diskFactory)($client);
        }

        $provider = new class($client) implements ConnectionProvider
        {
            public function __construct(private readonly SFTP $client) {}

            public function provideConnection(): SFTP
            {
                return $this->client;
            }
        };
        $adapter = new SftpAdapter($provider, (string) $this->schedule->destination('sftp')['path']);

        return new FilesystemAdapter(new Filesystem($adapter), $adapter);
    }

    /**
     * «تست اتصال».
     * - اثرانگشت هنوز تأیید نشده: فقط کلید سرور گرفته و «در انتظار تأیید» ذخیره می‌شود (بدون ورود؛ هیچ رمزی فرستاده نمی‌شود).
     * - تأییدشده: ورود، ساخت یک پوشه‌ی آزمایشی، نوشتن، خواندن و پاک کردن یک فایل و سپس خود پوشه.
     *
     * @return array{ok: bool, error: string|null, fingerprint: string|null, needs_confirmation: bool}
     */
    public function test(): array
    {
        try {
            if ($this->schedule->destination('sftp')['host_fingerprint'] === '') {
                $fingerprint = $this->fingerprintOnly();
                $this->schedule->save(['destinations' => ['sftp' => ['pending_fingerprint' => $fingerprint]]]);

                return ['ok' => false, 'error' => null, 'fingerprint' => $fingerprint, 'needs_confirmation' => true];
            }

            $connection = $this->connect();
            $disk = $this->makeDisk($connection['client']);
            $folder = 'ava-connection-test-'.bin2hex(random_bytes(4));
            $probe = $folder.'/probe.txt';

            try {
                $disk->makeDirectory($folder);
                $disk->put($probe, 'ok');
                $read = (string) $disk->get($probe);
            } finally {
                // پاک‌سازی حتی اگر خواندن شکست خورد؛ چیزی آزمایشی روی سرور مقصد نماند
                $disk->delete($probe);
                $disk->deleteDirectory($folder);
            }

            if ($read !== 'ok') {
                throw new RuntimeException('فایل آزمایشی درست خوانده نشد.');
            }

            return ['ok' => true, 'error' => null, 'fingerprint' => $connection['fingerprint'], 'needs_confirmation' => false];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => $this->safeMessage($exception), 'fingerprint' => null, 'needs_confirmation' => false];
        }
    }

    /**
     * فقط کلید سرور را می‌گیرد (بدون ورود).
     *
     * @throws RuntimeException
     */
    private function fingerprintOnly(): string
    {
        $settings = $this->schedule->destination('sftp');
        if ($settings['host'] === '') {
            throw new RuntimeException('میزبان SFTP تنظیم نشده است.');
        }

        return $this->serverFingerprint($this->client($settings));
    }

    /** @param  array<string, mixed>  $settings */
    private function client(array $settings): SFTP
    {
        return $this->clientFactory !== null
            ? ($this->clientFactory)((string) $settings['host'], (int) $settings['port'], self::TIMEOUT)
            : new SFTP((string) $settings['host'], (int) $settings['port'], self::TIMEOUT);
    }

    /** @throws RuntimeException */
    private function serverFingerprint(SFTP $client): string
    {
        try {
            $publicKey = $client->getServerPublicHostKey();
        } catch (Throwable) {
            throw new RuntimeException('اتصال به سرور SFTP برقرار نشد (میزبان، پورت یا فایروال را بررسی کنید).');
        }
        if (! is_string($publicKey)) {
            throw new RuntimeException('اتصال به سرور SFTP برقرار نشد (میزبان، پورت یا فایروال را بررسی کنید).');
        }

        return self::fingerprintOf($publicKey);
    }

    /**
     * @return array{client: SFTP, fingerprint: string}
     *
     * @throws RuntimeException
     */
    private function connect(): array
    {
        $settings = $this->schedule->destination('sftp');

        if (! $this->configured()) {
            throw new RuntimeException('مقصد SFTP کامل تنظیم نشده است (میزبان، نام کاربری و رمز یا کلید).');
        }
        if ($this->alert() !== null) {
            throw new RuntimeException('اثرانگشت کلید سرور SFTP عوض شده بود؛ تا تأیید مدیر کل ارسالی انجام نمی‌شود.');
        }

        $stored = (string) $settings['host_fingerprint'];
        // اثرانگشت تأییدنشده = سرور هنوز شناخته نشده؛ هیچ رمزی فرستاده نمی‌شود
        if ($stored === '') {
            throw new RuntimeException('اثرانگشت کلید سرور SFTP هنوز تأیید نشده؛ اول «تست اتصال» را بزنید و اثرانگشت را تأیید کنید.');
        }

        $client = $this->client($settings);
        $fingerprint = $this->serverFingerprint($client);

        // پیش از ورود: اثرانگشت عوض شده یعنی ممکن است سرور دیگری باشد؛ هیچ رمزی فرستاده نمی‌شود
        if (! hash_equals($stored, $fingerprint)) {
            $this->settings->set(self::ALERT_KEY, 'اثرانگشت کلید سرور SFTP عوض شد؛ ارسال پشتیبان متوقف است. اگر تغییر سرور را خودتان کرده‌اید، در تب مقصدها «پذیرفتن اثرانگشت جدید» را بزنید.');
            report(new RuntimeException('SFTP host fingerprint changed'));

            throw new RuntimeException('اثرانگشت کلید سرور SFTP عوض شده است؛ اتصال و ارسال متوقف شد.');
        }

        $credential = $settings['auth_type'] === 'key'
            ? $this->loadKey()
            : (string) $this->secrets->get('password');

        try {
            $loggedIn = $client->login((string) $settings['username'], $credential);
        } catch (Throwable) {
            $loggedIn = false;
        }
        if ($loggedIn !== true) {
            throw new RuntimeException('ورود به سرور SFTP با این نام کاربری و رمز یا کلید ممکن نشد (Permission denied: کلید عمومی در authorized_keys و دسترسی پوشه را بررسی کنید).');
        }

        return ['client' => $client, 'fingerprint' => $fingerprint];
    }

    private function loadKey(): mixed
    {
        try {
            return PublicKeyLoader::load((string) $this->secrets->get('private_key'), $this->secrets->get('passphrase') ?? '');
        } catch (Throwable) {
            throw new RuntimeException('کلید خصوصی SFTP خوانده نشد (قالب یا رمز کلید را بررسی کنید).');
        }
    }

    /** پیام امن برای پنل: فقط پیام فارسی خودمان؛ جزئیات فنی (که ممکن است میزبان یا مسیر داشته باشد) نمی‌آید */
    private function safeMessage(Throwable $exception): string
    {
        return $exception instanceof RuntimeException ? $exception->getMessage() : 'اتصال SFTP ناموفق بود.';
    }
}
