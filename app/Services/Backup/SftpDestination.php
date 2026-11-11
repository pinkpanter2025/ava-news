<?php

namespace App\Services\Backup;

use App\Services\SettingService;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;
use League\Flysystem\PhpseclibV3\ConnectionProvider;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use RuntimeException;
use Throwable;

/**
 * مقصد SFTP پشتیبان: اتصال، بررسی اثرانگشت کلید سرور (host fingerprint) و ساخت دیسک.
 *
 * اثرانگشت (SHA256:…) بار اول که «تست اتصال» موفق شد ذخیره می‌شود (اعتماد در اولین اتصال)؛ بعد از آن هر اتصال اول
 * اثرانگشت را می‌سنجد و اگر عوض شده بود (مثلاً سرور جعلی یا مرد میانی) <b>پیش از ورود و فرستادن هر داده‌ای</b> قطع می‌شود،
 * هشدار ثبت می‌شود و ارسال‌ها متوقف می‌ماند تا مدیر کل صراحتاً اثرانگشت جدید را بپذیرد (acceptNewFingerprint).
 * رمز و کلید خصوصی فقط از SftpSecrets (رمزنگاری‌شده) خوانده می‌شود و در هیچ پیام یا لاگی نمی‌آید.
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
        $this->schedule->save(['destinations' => ['sftp' => ['host_fingerprint' => '']]]);
        $this->settings->set(self::ALERT_KEY, '');
    }

    /**
     * دیسک آماده برای نوشتن (اتصال همین حالا برقرار و اثرانگشت سنجیده می‌شود).
     *
     * @throws RuntimeException پیام فارسی (بدون رمز)
     */
    public function disk(): FilesystemAdapter
    {
        return $this->makeDisk($this->connect()['client']);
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
     * «تست اتصال»: یک فایل کوچک می‌نویسد، می‌خواند و پاک می‌کند. بار اول اثرانگشت سرور را هم ذخیره می‌کند.
     *
     * @return array{ok: bool, error: string|null, fingerprint: string|null, learned: bool}
     */
    public function test(): array
    {
        try {
            $connection = $this->connect();
            $learned = false;

            // اثرانگشت هنوز ذخیره نشده: همین الان (اولین اتصال موفق) ذخیره می‌شود
            if ($this->schedule->destination('sftp')['host_fingerprint'] === '') {
                $this->schedule->save(['destinations' => ['sftp' => ['host_fingerprint' => $connection['fingerprint']]]]);
                $learned = true;
            }

            $disk = $this->makeDisk($connection['client']);
            $probe = 'ava-connection-test-'.bin2hex(random_bytes(4)).'.txt';

            $disk->put($probe, 'ok');
            $read = (string) $disk->get($probe);
            $disk->delete($probe);

            if ($read !== 'ok') {
                throw new RuntimeException('فایل آزمایشی درست خوانده نشد.');
            }

            return ['ok' => true, 'error' => null, 'fingerprint' => $connection['fingerprint'], 'learned' => $learned];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => $this->safeMessage($exception), 'fingerprint' => null, 'learned' => false];
        }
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

        $client = $this->clientFactory !== null
            ? ($this->clientFactory)((string) $settings['host'], (int) $settings['port'], self::TIMEOUT)
            : new SFTP((string) $settings['host'], (int) $settings['port'], self::TIMEOUT);

        try {
            $publicKey = $client->getServerPublicHostKey();
        } catch (Throwable) {
            throw new RuntimeException('اتصال به سرور SFTP برقرار نشد.');
        }
        if (! is_string($publicKey)) {
            throw new RuntimeException('اتصال به سرور SFTP برقرار نشد.');
        }

        $fingerprint = self::fingerprintOf($publicKey);
        $stored = (string) $settings['host_fingerprint'];

        // پیش از ورود: اثرانگشت عوض شده یعنی ممکن است سرور دیگری باشد؛ هیچ رمزی فرستاده نمی‌شود
        if ($stored !== '' && ! hash_equals($stored, $fingerprint)) {
            $this->settings->set(self::ALERT_KEY, 'اثرانگشت کلید سرور SFTP عوض شد؛ ارسال پشتیبان متوقف است. اگر تغییر سرور را خودتان کرده‌اید، در تب زمان‌بندی «پذیرفتن اثرانگشت جدید» را بزنید.');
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
            throw new RuntimeException('ورود به سرور SFTP با این نام کاربری و رمز یا کلید ممکن نشد.');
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
