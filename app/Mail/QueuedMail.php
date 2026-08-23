<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Base class for every transactional email of the platform.
 *
 * Extending this instead of Mailable pushes the message onto the queue
 * (QUEUE_CONNECTION) rather than opening an SMTP connection inside the
 * request, so ride/payment/verification endpoints answer immediately.
 *
 * A worker must be running for mail to actually leave the application:
 * `php artisan queue:work` (supervisor/systemd in production).
 */
abstract class QueuedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * Delivery attempts before the message is moved to `failed_jobs`.
     */
    public $tries = 3;

    /**
     * Seconds to wait between attempts.
     *
     * @var array<int, int>
     */
    public $backoff = [60, 300];
}
