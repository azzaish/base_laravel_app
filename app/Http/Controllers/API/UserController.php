<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\SendPushNotificationJob;
use App\Models\API\UserDeviceToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class UserController extends Controller
{
    public function userInfo(Request $request)
    {
        $user = $request->user();

        $result = [
            'success' => true,
            'data' => [
                'name' => $user->name,
                'email' => $user->email,
                'last_login' => $user->last_login,
                'login_status' => $user->login_status,
            ],
        ];

        Log::channel('auth_daily')->info('User info result sent', [
            'username' => $user->email,
            'status' => 200,
            'result' => $result,
        ]);

        return response()->json($result);
    }

    public function registerDeviceToken(Request $request)
    {
        $validated = $request->validate([
            'username' => ['required', 'email'],
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['nullable', 'string', 'in:android'],
        ]);

        $user = $request->user();

        if (strtolower($validated['username']) !== strtolower($user->email)) {
            return response()->json([
                'success' => false,
                'error_message' => 'username mismatch with authenticated user',
            ], 403);
        }

        Log::channel('auth_daily')->info('Register device token request received', [
            'user_id' => $user->id,
            'username' => strtolower($validated['username']),
            'platform' => $validated['platform'] ?? 'android',
            'ip' => $request->ip(),
        ]);

        UserDeviceToken::updateOrCreate(
            ['device_token' => $validated['token']],
            [
                'user_id' => $user->id,
                'platform' => $validated['platform'] ?? 'android',
                'is_active' => true,
                'last_used_at' => now(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'device token registered',
        ]);
    }

    public function sendTestPush(Request $request)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:500'],
            'data' => ['nullable', 'array'],
        ]);

        $user = $request->user();

        Log::channel('auth_daily')->info('Send test push request received', [
            'user_id' => $user->id,
            'title' => $validated['title'],
            'ip' => $request->ip(),
        ]);

        SendPushNotificationJob::dispatch(
            $user->id,
            $validated['title'],
            $validated['body'],
            $validated['data'] ?? []
        );

        return response()->json([
            'success' => true,
            'message' => 'push notification queued',
        ]);
    }
}
