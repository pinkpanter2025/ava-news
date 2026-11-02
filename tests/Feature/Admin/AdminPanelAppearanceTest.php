<?php

namespace Tests\Feature\Admin;

use App\Services\SettingService;
use Filament\Enums\ThemeMode;
use Filament\Facades\Filament;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelAppearanceTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    public function test_default_theme_mode_is_light(): void
    {
        $this->assertSame(ThemeMode::Light, Filament::getPanel('admin')->getDefaultThemeMode());

        $this->actingAs($this->makePanelUser('editor'), 'admin')
            ->get($this->dashboardUrl())
            ->assertOk()
            ->assertSee('--default-theme-mode: light', false);
    }

    public function test_filament_info_widget_is_not_on_the_dashboard(): void
    {
        $widgets = Filament::getPanel('admin')->getWidgets();

        $this->assertNotContains(FilamentInfoWidget::class, $widgets);
        $this->assertContains(AccountWidget::class, $widgets);

        $this->actingAs($this->makePanelUser('editor'), 'admin')
            ->get($this->dashboardUrl())
            ->assertOk()
            ->assertDontSee('filamentphp.com', false);
    }

    public function test_logo_is_shown_on_login_page_with_two_colored_name(): void
    {
        $this->get($this->loginUrl())
            ->assertOk()
            ->assertSee('ava-logo__bar', false)
            ->assertSee('<span class="ava-logo__first">آوا</span>', false)
            ->assertSee('<span class="ava-logo__rest">نیوز</span>', false);
    }

    public function test_logo_escapes_the_site_name_and_colors_a_single_word_name_fully(): void
    {
        app(SettingService::class)->set('site_name', ['fa' => '<script>alert(1)</script>', 'en' => 'Ava']);

        $this->get($this->loginUrl())
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('<span class="ava-logo__first">&lt;script&gt;', false)
            ->assertDontSee('<span class="ava-logo__rest">', false);
    }
}
