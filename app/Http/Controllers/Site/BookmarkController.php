<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Bookmark;
use App\Models\User;
use App\Services\Site\ArticlePageData;
use App\Services\Site\ListingPageData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** ذخیره‌ی خبر برای عضو و صفحه‌ی «ذخیره‌های من» */
class BookmarkController extends Controller
{
    /** ذخیره یا برداشتن ذخیره‌ی یک خبر (فقط خبر قابل‌نمایش سایت) */
    public function toggle(Request $request, int $id, ArticlePageData $pages): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $news = $pages->find($id, 'fa');
        abort_if($news === null, 404);

        $existing = Bookmark::query()->where('user_id', $user->id)->where('news_id', $news->id)->first();

        if ($existing !== null) {
            $existing->delete();
        } else {
            // قید یکتای (user_id, news_id) از ذخیره‌ی تکراری در دو درخواست هم‌زمان جلوگیری می‌کند
            Bookmark::query()->firstOrCreate(['user_id' => $user->id, 'news_id' => $news->id]);
        }

        return back();
    }

    public function index(Request $request, ListingPageData $listings): Response
    {
        /** @var User $user */
        $user = $request->user();
        $page = max(1, min(1000, $request->integer('page', 1)));

        return Inertia::render('site/listing', $listings->saved($user, $page, 'fa', $request->getPathInfo()));
    }
}
