<?php

namespace Tests\Feature\Storage;

use Tests\TestCase;

/** قفل اجرای کد در پوشه آپلودها (Apache) و ردیابی آن در گیت */
class UploadsHardeningTest extends TestCase
{
    private function htaccess(): string
    {
        $path = storage_path('app/public/.htaccess');
        $this->assertFileExists($path, 'فایل .htaccess پوشه آپلودها باید وجود داشته باشد');

        return (string) file_get_contents($path);
    }

    public function test_htaccess_disables_script_execution_in_uploads(): void
    {
        $rules = $this->htaccess();

        $this->assertStringContainsString('php_flag engine off', $rules);
        $this->assertStringContainsString('RemoveHandler .php .phtml .phar', $rules);
        $this->assertStringContainsString('Require all denied', $rules);
        $this->assertMatchesRegularExpression('/FilesMatch.*php.*phtml.*phar/', $rules);
        $this->assertStringContainsString('-Indexes', $rules);
        $this->assertStringContainsString('nosniff', $rules);
    }

    public function test_htaccess_is_tracked_by_git_even_though_uploads_are_ignored(): void
    {
        $gitignore = (string) file_get_contents(storage_path('app/public/.gitignore'));

        $this->assertStringContainsString('!.htaccess', $gitignore);
    }

    public function test_deploy_notes_document_the_nginx_equivalent(): void
    {
        $notes = (string) file_get_contents(base_path('docs/deploy-notes.md'));

        $this->assertStringContainsString('location ^~ /storage/', $notes);
        $this->assertStringContainsString('try_files $uri =404;', $notes);
        $this->assertStringContainsString('phar', $notes);
    }
}
