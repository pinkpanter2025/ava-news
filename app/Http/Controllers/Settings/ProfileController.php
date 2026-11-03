<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use App\Support\EmailSwitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** پروفایل عضو سایت: نام و ایمیل، تصویر پروفایل و رمز عبور */
class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('site/profile', [
            'mustVerifyEmail' => EmailSwitch::enabled(),
            'status' => $request->session()->get('status'),
            'avatarUrl' => $user->avatar ? Storage::disk(ImageProcessor::DISK)->url($user->avatar) : null,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->fill($request->validated());

        // ایمیل تازه باید دوباره تأیید شود
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        return to_route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * تصویر پروفایل: از همان پردازشگر تصویر پنل می‌گذرد (نوع واقعی فایل، حجم، حذف EXIF، تبدیل به WebP).
     * فایل قبلی پاک نمی‌شود؛ فقط اتصال عوض می‌شود.
     */
    public function avatar(Request $request, ImageProcessor $images): RedirectResponse
    {
        $request->validate(['avatar' => ['required', 'file', 'max:'.(int) (ImageProcessor::MAX_BYTES / 1024)]]);

        /** @var User $user */
        $user = $request->user();

        try {
            $media = $images->process((string) $request->file('avatar')?->getRealPath(), $user->id);
        } catch (InvalidImageException $exception) {
            throw ValidationException::withMessages(['avatar' => $exception->getMessage()]);
        }

        $user->avatar = $media->path;
        $user->save();

        return to_route('profile.edit')->with('status', 'avatar-updated');
    }

    public function password(PasswordUpdateRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->password = $request->string('password')->toString();
        $user->save();

        return to_route('profile.edit')->with('status', 'password-updated');
    }
}
