<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Laravel's database notification, made tenant-owned.
 *
 * The framework's DatabaseNotification has no tenant column and no global
 * scope. Extending it here rather than using it directly is what lets
 * BelongsToTenant stamp `tenant_id` on write and filter on read, so a query
 * that forgets to go through the authenticated user still cannot cross a
 * tenant boundary.
 *
 * Reached through User::notifications(), which overrides the framework's
 * hardcoded relation. That override is what makes this class the one both the
 * reads and the database channel's writes go through — without it,
 * `$user->notifications()` returns DatabaseNotification and none of this
 * applies.
 */
class Notification extends DatabaseNotification
{
    use BelongsToTenant;

    /**
     * Laravel's table, which this does not rename — the framework writes to it
     * directly through the database channel.
     */
    protected $table = 'notifications';
}
