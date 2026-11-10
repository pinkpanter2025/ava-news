<?php

namespace Tests\Feature\Security;

use App\Filament\Pages\AiSettings;
use App\Filament\Pages\BackupManagement;
use App\Filament\Pages\FeatureManagement;
use App\Filament\Pages\RolePermissions;
use App\Filament\Pages\SiteSettings;
use App\Filament\Pages\StorageManagement;
use App\Filament\Pages\TextReplacement;
use App\Filament\Resources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/**
 * ماتریس دسترسی نقش‌ها به همه‌ی صفحه‌های پنل (بازبینی امنیتی فاز ۷).
 *
 * هر نقش فقط صفحه‌های کار خودش را باز می‌کند و باقی ۴۰۳ می‌گیرد (باز کردن مستقیم آدرس هم).
 * ستون‌ها: خبرنگار، دبیر، سردبیر، مدیر کل. ۱ = مجاز، ۰ = ممنوع.
 */
class RoleAccessMatrixTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const ROLES = ['reporter', 'editor', 'chief_editor', 'super_admin'];

    /** @return array<string, array{0: class-string, 1: list<int>}> */
    private function matrix(): array
    {
        return [
            'اخبار' => [Resources\News\NewsResource::class, [1, 1, 1, 1]],
            'رسانه' => [Resources\Media\MediaResource::class, [1, 1, 1, 1]],
            'صف تأیید' => [Resources\PendingNews\PendingNewsResource::class, [0, 1, 1, 1]],
            'دسته‌ها' => [Resources\Categories\CategoryResource::class, [0, 1, 1, 1]],
            'برچسب‌ها' => [Resources\Tags\TagResource::class, [0, 1, 1, 1]],
            'اسلایدر' => [Resources\Slider\SliderItemResource::class, [0, 1, 1, 1]],
            'خبر فوری' => [Resources\BreakingNews\BreakingNewsResource::class, [0, 1, 1, 1]],
            'نظرها' => [Resources\Comments\CommentResource::class, [0, 1, 1, 1]],
            'نظرسنجی' => [Resources\Polls\PollResource::class, [0, 1, 1, 1]],
            'پیام تماس' => [Resources\ContactMessages\ContactMessageResource::class, [0, 1, 1, 1]],
            'صفحه‌ها' => [Resources\Pages\PageResource::class, [0, 1, 1, 1]],
            'منوها' => [Resources\Menus\MenuResource::class, [0, 1, 1, 1]],
            'خبرنامه' => [Resources\NewsletterSubscribers\NewsletterSubscriberResource::class, [0, 1, 1, 1]],
            'تبلیغات' => [Resources\AdSlots\AdSlotResource::class, [0, 1, 1, 1]],
            'قیمت بازار' => [Resources\PriceItems\PriceItemResource::class, [0, 1, 1, 1]],
            'بهینه‌ساز سئو' => [Resources\SeoOptimizer\SeoOptimizerResource::class, [0, 1, 1, 1]],
            'ریدایرکت' => [Resources\Redirects\RedirectResource::class, [0, 1, 1, 1]],
            'خطاهای ۴۰۴' => [Resources\NotFoundLogs\NotFoundLogResource::class, [0, 1, 1, 1]],
            'منابع قیمت' => [Resources\PriceSources\PriceSourceResource::class, [0, 1, 1, 1]],
            'RSS' => [Resources\RssFeeds\RssFeedResource::class, [0, 0, 1, 1]],
            'خبرهای خام' => [Resources\RssItems\RssItemResource::class, [0, 0, 1, 1]],
            'کارهای هوش مصنوعی' => [Resources\AiJobs\AiJobResource::class, [0, 0, 0, 1]],
            'لاگ فعالیت' => [Resources\ActivityLogs\ActivityLogResource::class, [0, 0, 1, 1]],
            'کارکنان' => [Resources\Users\StaffUserResource::class, [0, 0, 0, 1]],
            'اعضا' => [Resources\Users\MemberUserResource::class, [0, 0, 0, 1]],
            'مدیریت ویژگی‌ها' => [FeatureManagement::class, [0, 0, 1, 1]],
            'تنظیمات سایت' => [SiteSettings::class, [0, 0, 0, 1]],
            'تنظیمات هوش مصنوعی' => [AiSettings::class, [0, 0, 0, 1]],
            'نقش‌ها' => [RolePermissions::class, [0, 0, 0, 1]],
            'پشتیبان' => [BackupManagement::class, [0, 0, 0, 1]],
            'فضا' => [StorageManagement::class, [0, 0, 0, 1]],
            'جایگزینی متن' => [TextReplacement::class, [0, 0, 0, 1]],
        ];
    }

    public function test_every_role_reaches_only_its_own_panel_pages(): void
    {
        $this->setUpAdminPanel();
        $users = [];
        foreach (self::ROLES as $role) {
            $users[$role] = $this->makePanelUser($role);
        }

        $mismatches = [];
        foreach ($this->matrix() as $label => [$class, $expected]) {
            foreach (self::ROLES as $index => $role) {
                $status = $this->actingAs($users[$role], 'admin')->get($class::getUrl())->getStatusCode();
                $allowed = $status === 200;
                if ($allowed !== (bool) $expected[$index]) {
                    $mismatches[] = "{$label} / {$role}: {$status}";
                }
                // بین درخواست‌ها نشست و ناوبری Filament تازه شود
                $this->app['auth']->forgetGuards();
            }
        }

        $this->assertSame([], $mismatches, implode("\n", $mismatches));
    }

    public function test_members_and_guests_never_reach_the_panel(): void
    {
        $this->setUpAdminPanel();
        $member = $this->makePanelUser('member');

        $this->actingAs($member, 'admin')->get(Resources\News\NewsResource::getUrl())->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->get(Resources\News\NewsResource::getUrl())->assertRedirect();
    }
}
