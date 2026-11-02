<?php

namespace Tests\Feature\Admin;

use App\Support\AdminPanelPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminPanelPathTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    public function test_default_filament_paths_return_not_found(): void
    {
        $this->get('/admin')->assertNotFound();
        $this->get('/admin/login')->assertNotFound();
    }

    public function test_panel_login_is_served_only_on_the_secret_path(): void
    {
        $this->setUpAdminPanel();

        $this->assertSame(url(config('admin.path').'/login'), $this->loginUrl());
        $this->get($this->loginUrl())->assertOk();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function guessablePaths(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'placeholder' => ['change-me'],
            'admin' => ['admin'],
            'admin uppercase with slashes' => ['/ADMIN/'],
        ];
    }

    #[DataProvider('guessablePaths')]
    public function test_guessable_paths_disable_the_panel(mixed $path): void
    {
        config(['admin.path' => $path]);

        $this->assertNull(AdminPanelPath::resolve());
    }

    public function test_random_path_is_accepted(): void
    {
        config(['admin.path' => 'k3j9x0q2m5n8b1v4']);

        $this->assertSame('k3j9x0q2m5n8b1v4', AdminPanelPath::resolve());
    }
}
