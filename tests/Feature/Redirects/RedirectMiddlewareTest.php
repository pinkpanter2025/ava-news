<?php

namespace Tests\Feature\Redirects;

use App\Models\NotFoundLog;
use App\Models\Redirect;
use App\Services\Redirects\NotFoundLogger;
use App\Services\Redirects\RedirectResolver;
use App\Support\RedirectPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** middleware ریدایرکت و ثبت ۴۰۴: تطبیق مسیر، query، فارسی، کش، محافظ‌های لاگ */
class RedirectMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // callbackهای defer (شمارنده و لاگ ۴۰۴) در تست‌ها بلافاصله اجرا شوند
        $this->withoutDefer();
    }

    private function redirect(string $from, string $to, int $status = 301): Redirect
    {
        return Redirect::create(['from_path' => $from, 'to_path' => $to, 'status_code' => $status]);
    }

    // ---- ریدایرکت ----

    public function test_301_redirect_is_applied_and_counts_hits(): void
    {
        $redirect = $this->redirect('/old-page', '/new-page');

        $this->get('/old-page')->assertStatus(301)->assertRedirect(url('/new-page'));
        $this->get('/old-page')->assertStatus(301);

        $this->assertSame(2, $redirect->fresh()?->hits);
    }

    public function test_302_status_is_respected(): void
    {
        $this->redirect('/temp', '/elsewhere', 302);

        $this->get('/temp')->assertStatus(302)->assertRedirect(url('/elsewhere'));
    }

    public function test_head_requests_are_redirected_but_posts_are_not(): void
    {
        $this->redirect('/old-page', '/new-page');

        $this->head('/old-page')->assertStatus(301);
        $this->assertNotSame(301, $this->post('/old-page')->getStatusCode());
        $this->assertNotSame(301, $this->put('/old-page')->getStatusCode());
    }

    public function test_trailing_slash_and_duplicate_slashes_match(): void
    {
        $this->redirect('/old-page', '/new-page');

        $this->get('/old-page/')->assertStatus(301);
        $this->get('//old-page')->assertStatus(301);
    }

    public function test_original_query_is_kept_unless_the_target_has_its_own(): void
    {
        $this->redirect('/old-page', '/new-page');
        $this->redirect('/old-two', '/new-two?ref=fixed');

        $this->get('/old-page?utm_source=x&a=1')->assertRedirect(url('/new-page').'?a=1&utm_source=x'); // Symfony کلیدهای query را مرتب می‌کند
        $this->get('/old-two?utm_source=x')->assertRedirect(url('/new-two').'?ref=fixed');
    }

    public function test_persian_paths_match_and_the_location_header_is_percent_encoded(): void
    {
        $this->redirect('/news/5/درباره-ما', '/news/5/درباره-تو');

        $response = $this->get('/news/5/'.rawurlencode('درباره-ما'));

        $response->assertStatus(301);
        $location = (string) $response->headers->get('Location');
        $this->assertSame(url('/news/5').'/'.rawurlencode('درباره-تو'), $location);
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $location);
    }

    public function test_external_targets_are_used_as_they_are(): void
    {
        $this->redirect('/go', 'https://example.org/page?x=1');

        $this->get('/go?ignored=1')->assertStatus(301)->assertRedirect('https://example.org/page?x=1');
    }

    public function test_redirect_wins_over_an_existing_route(): void
    {
        $this->redirect('/dashboard', '/somewhere');

        $this->get('/dashboard')->assertStatus(301)->assertRedirect(url('/somewhere'));
    }

    public function test_reserved_paths_are_never_redirected_even_if_a_row_exists(): void
    {
        $this->redirect('/storage/x.jpg', '/evil');
        $this->redirect('/up', '/evil');

        $this->assertNotSame(301, $this->get('/storage/x.jpg')->getStatusCode());
        $this->assertNotSame(301, $this->get('/up')->getStatusCode());
    }

    public function test_new_and_changed_redirects_apply_immediately_despite_the_cache(): void
    {
        $this->get('/soon')->assertNotFound();

        $redirect = $this->redirect('/soon', '/first');
        $this->get('/soon')->assertRedirect(url('/first'));

        $redirect->update(['to_path' => '/second']);
        $this->get('/soon')->assertRedirect(url('/second'));

        $redirect->delete();
        $this->get('/soon')->assertNotFound();
    }

    public function test_lookup_falls_back_to_the_database_when_there_are_too_many_redirects(): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < RedirectResolver::MAX_CACHED + 1; $i++) {
            $rows[] = ['from_path' => "/bulk/{$i}", 'to_path' => '/target', 'status_code' => 301, 'hits' => 0, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('redirects')->insert($chunk);
        }

        $this->get('/bulk/4999')->assertStatus(301)->assertRedirect(url('/target'));
        $this->get('/bulk/5000')->assertStatus(301);
        $this->get('/bulk/99999')->assertNotFound();
    }

    public function test_a_failing_lookup_never_breaks_the_site(): void
    {
        $this->mock(RedirectResolver::class)->shouldReceive('find')->andThrow(new \RuntimeException('cache down'));

        $this->get('/')->assertOk();
    }

    // ---- ثبت ۴۰۴ ----

    public function test_404_paths_are_logged_with_a_counter(): void
    {
        $this->get('/no-such-page')->assertNotFound();
        $this->get('/no-such-page')->assertNotFound();
        $this->get('/another/missing')->assertNotFound();

        $log = NotFoundLog::query()->where('path', '/no-such-page')->firstOrFail();
        $this->assertSame(2, $log->hits);
        $this->assertSame(1, NotFoundLog::query()->where('path', '/another/missing')->firstOrFail()->hits);
    }

    public function test_query_strings_are_not_part_of_the_logged_path(): void
    {
        $this->get('/missing?a=1&session=secret')->assertNotFound();
        $this->get('/missing?b=2')->assertNotFound();

        $this->assertSame(['/missing'], NotFoundLog::query()->pluck('path')->all());
        $this->assertSame(2, NotFoundLog::query()->firstOrFail()->hits);
    }

    public function test_persian_404_paths_are_stored_decoded(): void
    {
        $this->get('/news/9/'.rawurlencode('خبر-گمشده'))->assertNotFound();

        $this->assertSame(['/news/9/خبر-گمشده'], NotFoundLog::query()->pluck('path')->all());
    }

    public function test_successful_pages_redirects_posts_and_json_are_not_logged(): void
    {
        $this->redirect('/old-page', '/new-page');

        $this->get('/')->assertOk();
        $this->get('/old-page')->assertStatus(301);
        $this->post('/missing-post');
        $this->getJson('/missing-json')->assertNotFound();

        $this->assertSame(0, NotFoundLog::query()->count());
    }

    public function test_system_prefixes_and_the_secret_panel_path_are_never_logged(): void
    {
        $panel = (string) config('admin.path');

        foreach (['/storage/nothing.jpg', '/livewire/xyz', '/build/assets/x.js', '/captcha/none', '/up/x', '/'.$panel.'/missing', '/'.$panel] as $path) {
            $this->get($path);
        }

        $this->assertSame(0, NotFoundLog::query()->count());
        $this->assertSame(0, NotFoundLog::query()->where('path', 'like', '%'.$panel.'%')->count());
    }

    public function test_overlong_and_invalid_paths_are_not_stored(): void
    {
        $this->get('/'.str_repeat('a', RedirectPath::MAX_LENGTH + 10))->assertNotFound();
        // بایت نامعتبر یا نویسه‌ی کنترلی: خود هسته درخواست را مخدوش می‌داند (۴۰۰)؛ در هر حال چیزی ثبت نمی‌شود
        $this->get('/bad-bytes-%FF%FE');
        $this->get('/ctrl-%00-char');

        $this->assertSame(0, NotFoundLog::query()->count());
    }

    public function test_row_cap_stops_new_paths_but_existing_ones_still_count(): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < NotFoundLogger::MAX_ROWS; $i++) {
            $rows[] = ['path' => "/scan/{$i}", 'hits' => 1, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('not_found_logs')->insert($chunk);
        }

        $this->get('/brand-new-missing')->assertNotFound();
        $this->get('/scan/10')->assertNotFound();

        $this->assertSame(NotFoundLogger::MAX_ROWS, NotFoundLog::query()->count());
        $this->assertNull(NotFoundLog::query()->where('path', '/brand-new-missing')->first());
        $this->assertSame(2, NotFoundLog::query()->where('path', '/scan/10')->firstOrFail()->hits);
    }

    public function test_path_normalization_helper(): void
    {
        $this->assertSame('/a/b', RedirectPath::normalize('a//b/'));
        $this->assertSame('/a/b', RedirectPath::normalize('/a/b?x=1#top'));
        $this->assertSame('/a/b', RedirectPath::normalize('https://example.com/a/b/?q=1'));
        $this->assertSame('/خبر/۱', RedirectPath::normalize(rawurlencode('/خبر/۱')));
        $this->assertSame('/', RedirectPath::normalize(''));
        $this->assertSame('/news/1/'.rawurlencode('نام'), RedirectPath::encode('/news/1/نام'));
        $this->assertTrue(RedirectPath::isReserved('/Storage/x'));
        $this->assertTrue(RedirectPath::isReserved('/'.config('admin.path').'/anything'));
        $this->assertFalse(RedirectPath::isReserved('/storagefoo'));
    }
}
