<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Site\ListingPageData;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه‌های فهرستی: دسته، برچسب، نویسنده، جستجو و آرشیو (همه یک کامپوننت React) */
class ListingController extends Controller
{
    public function __construct(private readonly ListingPageData $listings) {}

    public function category(Request $request, string $slug): Response
    {
        return $this->render($this->listings->category($slug, $this->page($request), $this->locale(), $request->getPathInfo()));
    }

    public function tag(Request $request, string $slug): Response
    {
        return $this->render($this->listings->tag($slug, $this->page($request), $this->locale(), $request->getPathInfo()));
    }

    public function author(Request $request, string $username): Response
    {
        return $this->render($this->listings->author($username, $this->page($request), $this->locale(), $request->getPathInfo()));
    }

    public function search(Request $request): Response
    {
        $term = $request->query('q');

        return $this->render($this->listings->search(is_string($term) ? $term : '', $this->page($request), $this->locale(), $request->getPathInfo()));
    }

    public function multimedia(Request $request): Response
    {
        $type = $request->query('type');

        return $this->render($this->listings->multimedia(is_string($type) ? $type : null, $this->page($request), $this->locale(), $request->getPathInfo()));
    }

    public function archive(Request $request): Response
    {
        $date = $request->query('date');

        return $this->render($this->listings->archive(is_string($date) ? $date : null, $this->page($request), $this->locale(), $request->getPathInfo()));
    }

    /**
     * @param  array<string, mixed>|null  $data  null یعنی موجودیت پیدا نشد
     */
    private function render(?array $data): Response
    {
        abort_if($data === null, 404);

        return Inertia::render('site/listing', $data);
    }

    private function page(Request $request): int
    {
        return max(1, min(1000, $request->integer('page', 1)));
    }

    private function locale(): string
    {
        return app()->getLocale() === 'en' ? 'en' : 'fa';
    }
}
