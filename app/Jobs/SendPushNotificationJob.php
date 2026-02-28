<?php

namespace App\Jobs;

use App\Models\API\User;
use App\Models\API\UserDeviceToken;
use App\Services\Push\FcmPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPushNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public int $userId,
        public string $title,
        public string $body,
        public array $data = []
    ) {
    }

    public function handle(FcmPushService $pushService): void
    {
        $user = User::find($this->userId);

        if (! $user) {
            return;
        }

        $tokens = UserDeviceToken::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->cursor();

        foreach ($tokens as $token) {
            try {
                $result = $pushService->sendToToken(
                    $token->device_token,
                    $this->title,
                    $this->body,
                    $this->data
                );

                $token->last_used_at = now();

                if (! $result['success']) {
                    $error = $result['response']['error']['status'] ?? ($result['response']['error']['message'] ?? null);

                    if (in_array($error, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                        $token->is_active = false;
                    }

                    Log::channel('auth_daily')->warning('Push notification send failed', [
                        'user_id' => $user->id,
                        'device_token_id' => $token->id,
                        'error' => $error,
                        'status' => $result['status'],
                        'response' => $result['response'],
                    ]);
                } else {
                    Log::channel('auth_daily')->info('Push notification sent', [
                        'user_id' => $user->id,
                        'device_token_id' => $token->id,
                    ]);
                }

                $token->save();
            } catch (Throwable $exception) {
                Log::channel('auth_daily')->error('Push notification job token processing error', [
                    'user_id' => $user->id,
                    'device_token_id' => $token->id,
                    'error_message' => $exception->getMessage(),
                ]);
            }
        }
    }
}
