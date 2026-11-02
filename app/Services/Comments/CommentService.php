<?php

namespace App\Services\Comments;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Content\ContentSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * تأیید، رد و پاسخ رسمی «آوا نیوز» به نظرها.
 *
 * چرا سرویس مرکزی: دکمه‌ی تکی، عملیات گروهی و پاسخ همه از اینجا می‌گذرند تا قواعد (دسترسی، فقط نظر تأییدشده،
 * فقط یک سطح پاسخ) با دستکاری درخواست Livewire دور زده نشود. هر نظر جدا با save() ذخیره می‌شود
 * تا observer (پاک‌شدن شمارنده و کش خبر) برای هر نظر اجرا شود.
 */
class CommentService
{
    public function __construct(private readonly ContentSanitizer $sanitizer) {}

    /**
     * @throws AdminActionException
     */
    public function approve(Comment $comment, User $actor): Comment
    {
        return $this->changeStatus($comment, CommentStatus::Approved, $actor);
    }

    /**
     * @throws AdminActionException
     */
    public function reject(Comment $comment, User $actor): Comment
    {
        return $this->changeStatus($comment, CommentStatus::Rejected, $actor);
    }

    /**
     * تأیید یا رد گروهی؛ نظر ممنوع (مثلاً حذف‌شده) بقیه را متوقف نمی‌کند.
     *
     * @param  iterable<Comment>  $comments
     * @return array{changed: int, unchanged: int, failed: int}
     */
    public function moderateMany(iterable $comments, CommentStatus $status, User $actor): array
    {
        $result = ['changed' => 0, 'unchanged' => 0, 'failed' => 0];

        foreach ($comments as $comment) {
            try {
                if ($comment->status === $status) {
                    $result['unchanged']++;

                    continue;
                }

                $this->changeStatus($comment, $status, $actor);
                $result['changed']++;
            } catch (AdminActionException) {
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * پاسخ رسمی «آوا نیوز»: نظر جدید تأییدشده با parent_id و is_staff_reply.
     * user_id کاربر پاسخ‌دهنده (داخلی) است و guest_name خالی می‌ماند؛ نام نمایشی ثابت در Comment::displayName است.
     *
     * @throws AdminActionException
     */
    public function reply(Comment $parent, string $body, User $actor): Comment
    {
        $this->assertCanReply($parent, $actor);

        $text = $this->sanitizer->multilineText($body);
        if ($text === '') {
            throw new AdminActionException('متن پاسخ نمی‌تواند خالی باشد.');
        }
        if (mb_strlen($text) > Comment::MAX_BODY_LENGTH) {
            throw new AdminActionException('متن پاسخ حداکثر '.Comment::MAX_BODY_LENGTH.' نویسه می‌تواند باشد.');
        }

        return DB::transaction(function () use ($parent, $text, $actor): Comment {
            $reply = new Comment;
            $reply->news_id = $parent->news_id;
            $reply->parent_id = $parent->getKey();
            $reply->user_id = $actor->getKey();
            $reply->body = $text;
            $reply->status = CommentStatus::Approved;
            $reply->is_staff_reply = true;
            $reply->save();

            return $reply;
        });
    }

    /**
     * @throws AdminActionException
     */
    private function changeStatus(Comment $comment, CommentStatus $status, User $actor): Comment
    {
        if (! Gate::forUser($actor)->allows('approve', $comment)) {
            throw new AdminActionException('شما اجازه تغییر وضعیت این نظر را ندارید.');
        }

        $comment->status = $status;
        $comment->save();

        return $comment;
    }

    /**
     * @throws AdminActionException
     */
    private function assertCanReply(Comment $parent, User $actor): void
    {
        if (! $actor->can('comments.reply')) {
            throw new AdminActionException('شما اجازه پاسخ به نظرها را ندارید.');
        }
        if ($parent->trashed()) {
            throw new AdminActionException('به نظر حذف‌شده نمی‌شود پاسخ داد.');
        }
        if ($parent->parent_id !== null) {
            throw new AdminActionException('به پاسخ نمی‌شود پاسخ داد؛ فقط نظرهای سطح اول پاسخ می‌گیرند.');
        }
        if ($parent->status !== CommentStatus::Approved) {
            throw new AdminActionException('فقط به نظر تأییدشده می‌شود پاسخ داد.');
        }
    }
}
