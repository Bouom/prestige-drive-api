<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * Base class for the platform notifications.
 *
 * Extending this instead of Notification sends every channel of the
 * notification through the queue, so `$user->notify(...)` never blocks the
 * request on SMTP. Requires a running worker (`php artisan queue:work`).
 */
abstract class QueuedNotification extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * Delivery attempts before the notification is moved to `failed_jobs`.
     */
    public $tries = 3;

    /**
     * Seconds to wait between attempts.
     *
     * @var array<int, int>
     */
    public $backoff = [60, 300];
}
