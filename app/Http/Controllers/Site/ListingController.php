<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Seo\PageMeta;
use App\Services\Seo\SeoContext;
use App\Services\Seo\StructuredData;
use App\Services\Site\ListingPageData;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** صفحه‌های فهرستی: دسته، برچسب، نویسنده، جستجو و آرشیو (همه یک کامپوننت React) */
class ListingController extends Controller
{
    public function __construct(private readonly ListingPageData $listings, private readonly SeoContext $seo, private readonly StructuredData $structured, private readonly PageMeta $meta) {}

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

    public function search(Request $request): SymfonyResponse
    {
        $term = $request->query('q');
        $page = $this->render($this->listings->search(is_string($term) ? $term : '', $this->page($request), $this->locale(), $request->getPathInfo()));

        // جستجو بدون SSR ساخته می‌شود (ResilientSsrGateway)، پس متای robots در HTML اولیه نیست؛ همان دستور با هدر می‌رود
        $response = $page->toResponse($request);
        $response->headers->set('X-Robots-Tag', 'noindex, follow');

        return $response;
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
        $this->addBreadcrumb($data);
        $this->addMeta($data);

        return Inertia::render('site/listing', $data);
    }

    /**
     * مسیر صفحه برای دسته، برچسب و نویسنده: خانه ‹ (والد) ‹ خود صفحه.
     *
     * @param  array<string, mixed>  $data
     */
    private function addBreadcrumb(array $data): void
    {
        if (! in_array($data['kind'] ?? null, ['category', 'tag', 'author'], true)) {
            return;
        }

        $locale = $this->locale();
        $crumbs = [['name' => $locale === 'en' ? 'Home' : 'خانه', 'url' => $locale === 'en' ? '/en' : '/']];
        if (is_array($data['parent'] ?? null)) {
            $crumbs[] = ['name' => (string) $data['parent']['name'], 'url' => (string) $data['parent']['url']];
        }
        $crumbs[] = ['name' => (string) $data['heading'], 'url' => null];

        $this->seo->addJsonLd(...$this->structured->breadcrumb($crumbs));
    }

    /**
     * متای فهرست‌ها: دسته، برچسب و نویسنده الگوی خودشان را می‌گیرند؛ جستجو، آرشیو و چندرسانه‌ای عنوان خودشان را دارند.
     *
     * @param  array<string, mixed>  $data
     */
    private function addMeta(array $data): void
    {
        $kind = $data['kind'] ?? null;
        $locale = $this->locale();
        $meta = [];

        if (in_array($kind, ['category', 'tag', 'author'], true)) {
            $heading = (string) $data['heading'];
            $meta = [
                'kind' => $kind,
                'tokens' => ['title' => $heading, 'description' => $this->meta->defaultDescription((string) $kind, $heading, $locale)],
                'alternates' => $data['alternates'] ?? null,
                'feed_category' => $kind === 'category' ? ($data['feed'] ?? null) : null,
            ];
        }
        // آرشیوِ تاریخِ بدون خبر صفحه‌ی خالی است و ایندکس نمی‌شود
        if ($kind === 'archive' && ($data['items'] ?? []) === []) {
            $meta['noindex'] = true;
        }

        // آرشیو و چندرسانه‌ای فیلترشده URL یکتا دارند؛ canonical باید پارامترهای محتوایی را نگه دارد.
        if (in_array($kind, ['archive', 'multimedia'], true)) {
            $params = [];
            foreach (['date', 'type', 'page'] as $name) {
                $value = request()->query($name);
                if (is_string($value) && $value !== '') {
                    $params[$name] = $value;
                }
            }
            $meta['canonical'] = url(request()->path().($params === [] ? '' : '?'.http_build_query($params)));
        }

        if ($meta !== [] || in_array($kind, ['archive', 'multimedia'], true)) {
            $this->meta->set($meta);
        }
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
