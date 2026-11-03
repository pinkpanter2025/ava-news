<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Auth\MyProfile;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use ReflectionClass;
use Tests\TestCase;

/**
 * بازبینی خودکار کل پنل: هر منبع و صفحه باید فارسی باشد و دسترسی‌اش محافظت شده باشد.
 * چرا تست: وقتی بخش تازه‌ای اضافه می‌شود و برچسب فارسی یا policy یادش می‌رود، همین‌جا قرمز می‌شود.
 */
class PanelAuditTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        app()->setLocale('fa');
    }

    private function isPersian(?string $text): bool
    {
        return $text !== null && preg_match('/\p{Arabic}/u', $text) === 1;
    }

    /** @return list<class-string<resource>> */
    private function resources(): array
    {
        return array_values(Filament::getPanel('admin')->getResources());
    }

    /** @return list<class-string<Page>> */
    private function pages(): array
    {
        return array_values(array_filter(
            Filament::getPanel('admin')->getPages(),
            fn (string $page): bool => ! in_array($page, [Dashboard::class, MyProfile::class], true) && is_subclass_of($page, Page::class),
        ));
    }

    public function test_every_resource_has_persian_labels_and_group(): void
    {
        $this->assertNotEmpty($this->resources());

        foreach ($this->resources() as $resource) {
            $this->assertTrue($this->isPersian($resource::getNavigationLabel()), "{$resource}: navigationLabel");
            $this->assertTrue($this->isPersian($resource::getModelLabel()), "{$resource}: modelLabel");
            $this->assertTrue($this->isPersian($resource::getPluralModelLabel()), "{$resource}: pluralModelLabel");

            // منبعی که در منو نیست (مثل صف تأیید زیرمجموعه‌ی اخبار) گروه ندارد؛ اگر دارد باید فارسی باشد
            $group = $resource::getNavigationGroup();
            $this->assertTrue($group === null || $this->isPersian((string) $group), "{$resource}: navigationGroup");
        }
    }

    public function test_every_custom_page_has_persian_title_and_group(): void
    {
        $this->assertNotEmpty($this->pages());

        foreach ($this->pages() as $page) {
            $this->assertTrue($this->isPersian($page::getNavigationLabel()), "{$page}: navigationLabel");
            $this->assertTrue($this->isPersian((string) $page::getNavigationGroup()), "{$page}: navigationGroup");
            $this->assertTrue($this->isPersian((string) (new $page)->getTitle()), "{$page}: title");
        }
    }

    public function test_every_resource_model_is_protected_by_a_policy(): void
    {
        foreach ($this->resources() as $resource) {
            $model = $resource::getModel();
            $policy = Gate::getPolicyFor($model);

            $this->assertNotNull($policy, "{$model}: بدون policy");
            $this->assertTrue(method_exists($policy, 'viewAny'), "{$model}: viewAny ندارد");
        }
    }

    public function test_every_custom_page_checks_access_itself(): void
    {
        foreach ($this->pages() as $page) {
            $declaring = (new ReflectionClass($page))->getMethod('canAccess')->getDeclaringClass()->getName();

            $this->assertSame($page, $declaring, "{$page}: canAccess ندارد (برای همه باز می‌شود)");
        }
    }

    public function test_panel_is_persian_and_right_to_left(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $html = $this->get($this->dashboardUrl())->assertOk()->getContent();

        $this->assertStringContainsString('lang="fa"', (string) $html);
        $this->assertStringContainsString('dir="rtl"', (string) $html);
        $this->assertStringContainsString('vazirmatn', strtolower((string) $html));
        // هیچ فونت یا سرویس گوگل
        $this->assertDoesNotMatchRegularExpression('/fonts\.(googleapis|gstatic)\.com|google-analytics|recaptcha/i', (string) $html);
    }
}
