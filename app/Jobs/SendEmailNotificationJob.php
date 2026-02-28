<?php

namespace App\Jobs;

use App\Models\API\EmailNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendEmailNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $emailNotificationId)
    {
    }

    public function handle(): void
    {
        $notification = EmailNotification::find($this->emailNotificationId);

        if (! $notification || $notification->status === 'sent') {
            return;
        }

        $notification->attempts = $notification->attempts + 1;
        $notification->status = 'sending';
        $notification->error_message = null;
        $notification->save();

        try {
            Mail::raw($notification->body, function ($message) use ($notification): void {
                $message->to($notification->to_email)->subject($notification->subject);
            });

            $notification->status = 'sent';
            $notification->sent_at = now();
            $notification->save();

            Log::channel('auth_daily')->info('Email notification sent', [
                'email_notification_id' => $notification->id,
                'to_email' => $notification->to_email,
            ]);
        } catch (Throwable $exception) {
            $notification->status = 'pending';
            $notification->error_message = $exception->getMessage();
            $notification->save();

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        $notification = EmailNotification::find($this->emailNotificationId);

        if (! $notification || $notification->status === 'sent') {
            return;
        }

        $notification->status = 'failed';
        $notification->error_message = $exception->getMessage();
        $notification->save();

        Log::channel('auth_daily')->error('Email notification failed', [
            'email_notification_id' => $notification->id,
            'to_email' => $notification->to_email,
            'error_message' => $exception->getMessage(),
        ]);
    }
}
