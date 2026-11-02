<?php

namespace App\Policies;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\User;

/**
 * سطح دسترسی نظرها: comments.view / approve / reply / delete (به دبیر به بالا داده شده؛ خبرنگار هیچ‌کدام را ندارد).
 * قواعد داده‌محور پاسخ (فقط به نظر تأییدشده‌ی سطح اول) اینجا هم هست تا دکمه پنهان شود،
 * ولی مرجع اصلی آن‌ها CommentService است (درخواست دستکاری‌شده را رد می‌کند).
 */
class CommentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('comments.view');
    }

    public function view(User $user, Comment $comment): bool
    {
        return $user->can('comments.view');
    }

    /** تأیید یا رد یک نظر */
    public function approve(User $user, Comment $comment): bool
    {
        return ! $comment->trashed() && $user->can('comments.approve');
    }

    /** تأیید/رد گروهی (دکمه‌ی گروهی) */
    public function approveAny(User $user): bool
    {
        return $user->can('comments.approve');
    }

    /** پاسخ رسمی «آوا نیوز» به این نظر: فقط نظر تأییدشده و سطح اول (پاسخ به پاسخ ممنوع) */
    public function reply(User $user, Comment $comment): bool
    {
        return ! $comment->trashed()
            && $comment->parent_id === null
            && $comment->status === CommentStatus::Approved
            && $user->can('comments.reply');
    }

    public function delete(User $user, Comment $comment): bool
    {
        return ! $comment->trashed() && $user->can('comments.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('comments.delete');
    }
}
