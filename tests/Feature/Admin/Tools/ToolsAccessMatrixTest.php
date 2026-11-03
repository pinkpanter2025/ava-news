<?php

namespace Tests\Feature\Admin\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** جدول دسترسی ابزارهای قدم ۶ برای هر نقش، و نمایش منوهای «ابزارها» */
class ToolsAccessMatrixTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const EDITOR_PERMISSIONS = ['prices.view', 'prices.update', 'seo.view', 'seo.recalculate', 'redirects.view', 'redirects.manage'];

    private const CHIEF_ONLY = ['rss.view', 'rss.manage'];

    private const SUPER_ONLY = ['ai.manage'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    /** @return list<string> */
    private function all(): array
    {
        return [...self::EDITOR_PERMISSIONS, ...self::CHIEF_ONLY, ...self::SUPER_ONLY];
    }

    public function test_permissions_exist_on_the_web_guard(): void
    {
        foreach ($this->all() as $name) {
            $this->assertNotNull(Permission::query()->where('name', $name)->where('guard_name', 'web')->first(), $name);
        }
    }

    public function test_each_role_gets_exactly_the_documented_permissions(): void
    {
        $expected = [
            'reporter' => [],
            'editor' => self::EDITOR_PERMISSIONS,
            'chief_editor' => [...self::EDITOR_PERMISSIONS, ...self::CHIEF_ONLY],
            'super_admin' => $this->all(),
        ];

        foreach ($expected as $role => $allowed) {
            $user = $this->makePanelUser($role);

            foreach ($this->all() as $permission) {
                $this->assertSame(in_array($permission, $allowed, true), $user->can($permission), "{$role} / {$permission}");
            }
        }
    }

    public function test_ai_permission_is_given_to_super_admin_only_by_the_database_not_just_by_gate_before(): void
    {
        $this->assertSame(['super_admin'], Permission::findByName('ai.manage', 'web')->roles()->pluck('name')->all());
    }

    /**
     * هر نقش در یک تست جدا (برنامه‌ی تازه): Filament منوی ناوبری را در طول عمر برنامه کش می‌کند و چند ورود پشت‌سرهم در
     * یک تست منوی نقش قبلی را دوباره نشان می‌داد.
     *
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function navigationByRole(): array
    {
        return [
            'editor' => ['editor', ['قیمت بازار', 'منابع قیمت', 'بهینه‌ساز سئو', 'ریدایرکت‌ها', 'خطاهای ۴۰۴'], ['فیدهای RSS', 'خبرهای خام RSS', 'ارائه‌دهنده‌های هوش مصنوعی', 'کارهای هوش مصنوعی', 'تنظیمات هوش مصنوعی']],
            'chief_editor' => ['chief_editor', ['قیمت بازار', 'فیدهای RSS', 'خبرهای خام RSS', 'بهینه‌ساز سئو'], ['ارائه‌دهنده‌های هوش مصنوعی', 'کارهای هوش مصنوعی', 'تنظیمات هوش مصنوعی']],
            'super_admin' => ['super_admin', ['قیمت بازار', 'فیدهای RSS', 'خبرهای خام RSS', 'ارائه‌دهنده‌های هوش مصنوعی', 'کارهای هوش مصنوعی', 'تنظیمات هوش مصنوعی', 'بهینه‌ساز سئو', 'ریدایرکت‌ها', 'خطاهای ۴۰۴'], []],
        ];
    }

    /**
     * @param  list<string>  $see
     * @param  list<string>  $hide
     */
    #[DataProvider('navigationByRole')]
    public function test_the_tools_group_shows_only_what_each_role_may_open(string $role, array $see, array $hide): void
    {
        $html = (string) $this->actingAs($this->makePanelUser($role), 'admin')->get($this->dashboardUrl())->assertOk()->getContent();

        $missing = array_values(array_filter($see, fn (string $label): bool => ! str_contains($html, $label)));
        $leaked = array_values(array_filter($hide, fn (string $label): bool => str_contains($html, $label)));

        $this->assertSame([[], []], [$missing, $leaked], "{$role}: missing / leaked");
    }
}
