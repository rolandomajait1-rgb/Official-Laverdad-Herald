<?php

namespace App\Policies;

use App\Models\Article;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ArticlePolicy
{
    use HandlesAuthorization;

    /**
     * Published articles are readable by any authenticated user. Private articles
     * are readable only by staff or their owning author.
     */
    public function view(User $user, Article $article): bool
    {
        if ($article->status === 'published' || $user->isAdmin() || $user->isModerator()) {
            return true;
        }

        return $user->hasRole(User::ROLE_AUTHOR)
            && $article->author
            && $article->author->user_id === $user->id;
    }

    /**
     * Determine whether the user can update the model.
     *
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function update(User $user, Article $article)
    {
        // Admins can update any article
        if ($user->isAdmin()) {
            return true;
        }

        // Moderators can update any article
        if ($user->isModerator()) {
            return true;
        }

        // Users with author records can update their own articles
        if ($user->hasRole(User::ROLE_AUTHOR)
            && $article->author
            && $article->author->user_id === $user->id) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether the user can delete the model.
     *
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function delete(User $user, Article $article)
    {
        return $user->isAdmin()
            || ($user->isModerator() && $article->status === 'draft');
    }
}
