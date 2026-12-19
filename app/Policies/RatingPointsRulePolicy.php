<?php

namespace App\Policies;

use App\Models\RatingPointsRule;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class RatingPointsRulePolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('view_any_rating::points::rule');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, RatingPointsRule $ratingPointsRule): bool
    {
        return $user->can('view_rating::points::rule');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('create_rating::points::rule');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, RatingPointsRule $ratingPointsRule): bool
    {
        return $user->can('update_rating::points::rule');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, RatingPointsRule $ratingPointsRule): bool
    {
        return $user->can('delete_rating::points::rule');
    }

    /**
     * Determine whether the user can bulk delete.
     */
    public function deleteAny(User $user): bool
    {
        return $user->can('delete_any_rating::points::rule');
    }
}
