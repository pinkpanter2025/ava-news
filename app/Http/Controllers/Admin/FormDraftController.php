<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Drafts\FormDrafts;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ذخیره‌ی پیش‌نویس خودکار فرم (هر ۳۰ ثانیه، و با sendBeacon هنگام بستن تب یا قطع اینترنت).
 * فقط برای خود کاربر واردشده ذخیره می‌شود؛ کلید فرم فهرست سفید دارد و حجم سقف دارد.
 */
class FormDraftController extends Controller
{
    public function __construct(private readonly FormDrafts $drafts) {}

    public function store(Request $request): JsonResponse
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 401);

        $key = (string) $request->input('key');
        $raw = $request->input('data');
        $data = is_string($raw) ? json_decode($raw, true) : $raw;

        abort_unless(FormDrafts::isValidKey($key) && is_array($data), 422);
        abort_unless($this->drafts->canUseKey($user, $key), 403);

        $draft = $this->drafts->save($user, $key, $data);

        return response()->json(['ok' => true, 'saved_at' => $draft->saved_at->getTimestamp()], 200, ['Cache-Control' => 'no-store']);
    }
}
