<?php

namespace App\Policies;

use App\Models\RssFeed;
use App\Models\User;

/** فیدهای RSS (rss.*)؛ سردبیر و مدیر کل */
class RssFeedPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('rss.view');
    }

    public function view(User $user, RssFeed $feed): bool
    {
        return $user->can('rss.view');
    }

    public function create(User $user): bool
    {
        return $user->can('rss.manage');
    }

    public function update(User $user, RssFeed $feed): bool
    {
        return $user->can('rss.manage');
    }

    public function delete(User $user, RssFeed $feed): bool
    {
        return $user->can('rss.manage');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('rss.manage');
    }
}
