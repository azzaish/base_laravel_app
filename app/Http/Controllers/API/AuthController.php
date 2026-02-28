<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\SendEmailNotificationJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\API\EmailNotification;
use App\Models\API\ServerConfiguration;
use App\Models\API\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class AuthController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | REGISTER
    |--------------------------------------------------------------------------
    */

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower($validated['email']);
        $password = $this->normalizeIncomingPassword($validated['password']);

        Log::channel('auth_daily')->info('Registration attempt', [
            'email' => $email,
            'ip' => $request->ip(),
        ]);

        return DB::transaction(function () use ($validated, $email, $password) {

            $user = User::create([
                'name'         => $validated['name'],
                'email'        => $email,
                'password'     => $password,
                'login_status' => false,
                'mfa_token'    => null,
                'last_login'   => null,
            ]);

            $notification = EmailNotification::create([
                'user_id' => $user->id,
                'to_email' => $user->email,
                'subject' => 'Welcome to Our Application',
                'body' => "Hi {$user->name}, your registration is successful.",
                'status' => 'pending',
                'metadata' => ['type' => 'registration'],
            ]);

            SendEmailNotificationJob::dispatch($notification->id)->afterCommit();

            return response()->json([
                'success' => true,
                'data' => [
                    'name'  => $user->name,
                    'email' => $user->email,
                ],
            ], 201);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | LOGIN
    |--------------------------------------------------------------------------
    */

    public function login(Request $request)
    {
        $validated = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower($validated['username']);
        $inputPassword = $this->normalizeIncomingPassword($validated['password']);

        Log::channel('auth_daily')->info('Login attempt', [
            'email' => $email,
            'ip' => $request->ip(),
        ]);

        $user = User::where('email', $email)->first();

        if (! $user) {
            return $this->authFail('Invalid credentials', 401);
        }

        if (! $this->verifyPassword($user, $inputPassword)) {
            return $this->authFail('Invalid credentials', 401);
        }

        $config = $this->getServerConfig();
        $maxIdleTimeout = (int) ($config?->max_idle_timeout ?? 5);

        if ($this->sessionExpired($user, $maxIdleTimeout)) {
            $this->invalidateUserSession($user);
        }

        if ($user->login_status) {
            return $this->authFail('User already logged in', 409);
        }

        if ($config?->mfa_active) {
            return $this->handleMfaFlow($user);
        }

        return $this->issueToken($user);
    }

    /*
    |--------------------------------------------------------------------------
    | VERIFY MFA
    |--------------------------------------------------------------------------
    */

    public function verifyMfa(Request $request)
    {
        $validated = $request->validate([
            'username' => ['required', 'email'],
            'token'    => ['required', 'digits:6'],
        ]);

        $email = strtolower($validated['username']);

        $user = User::where('email', $email)->first();

        if (! $user || ! $user->mfa_token) {
            return $this->authFail('Invalid MFA request', 400);
        }

        if (! hash_equals((string)$user->mfa_token, (string)$validated['token'])) {
            return $this->authFail('Invalid MFA token', 401);
        }

        return $this->issueToken($user, true);
    }

    /*
    |--------------------------------------------------------------------------
    | RESEND MFA TOKEN
    |--------------------------------------------------------------------------
    */

    public function resendMfaToken(Request $request)
    {
        $validated = $request->validate([
            'username' => ['required', 'email'],
        ]);

        $email = strtolower($validated['username']);

        Log::channel('auth_daily')->info('Resend MFA token request received', [
            'email' => $email,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $config = $this->getServerConfig();
        if (! $config?->mfa_active) {
            return $this->authFail('MFA is not active', 400);
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            return $this->authFail('username not found', 404);
        }

        return $this->handleMfaFlow($user);
    }

    /*
    |--------------------------------------------------------------------------
    | LOGOUT
    |--------------------------------------------------------------------------
    */

    public function logout(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return $this->authFail('No active session', 400);
        }

        DB::transaction(function () use ($user, $request) {

            $user->update([
                'login_status' => false,
                'mfa_token' => null,
            ]);

            DB::table('sessions')->where('user_id', $user->id)->delete();
            $request->user()->currentAccessToken()?->delete();
        });

        return response()->json(['success' => true]);
    }

    /*
    |--------------------------------------------------------------------------
    | RESET PASSWORD
    |--------------------------------------------------------------------------
    */

    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'username' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower($validated['username']);
        $newPassword = $this->normalizeIncomingPassword($validated['password']);

        Log::channel('auth_daily')->info('Reset password request received', [
            'email' => $email,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $user = User::where('email', $email)->first();

        if (! $user) {
            $result = $this->authFail('username not found', 404);

            Log::channel('auth_daily')->warning('Reset password result sent', [
                'email' => $email,
                'status' => 404,
                'result' => ['success' => false, 'error_message' => 'username not found'],
            ]);

            return $result;
        }

        DB::transaction(function () use ($user, $newPassword): void {
            $user->update([
                'password' => $newPassword,
                'mfa_token' => null,
                'login_status' => false,
            ]);

            DB::table('sessions')->where('user_id', $user->id)->delete();

            DB::table('personal_access_tokens')
                ->where('tokenable_id', $user->id)
                ->where('tokenable_type', User::class)
                ->delete();

            $notification = EmailNotification::create([
                'user_id' => $user->id,
                'to_email' => $user->email,
                'subject' => 'Password Reset Successful',
                'body' => "Hi {$user->name}, your password has been reset successfully.",
                'status' => 'pending',
                'metadata' => ['type' => 'reset_password'],
            ]);

            SendEmailNotificationJob::dispatch($notification->id)->afterCommit();
        });

        Log::channel('auth_daily')->info('Reset password result sent', [
            'email' => $email,
            'status' => 200,
            'result' => ['success' => true],
        ]);

        return response()->json(['success' => true]);
    }

    /*
    |--------------------------------------------------------------------------
    | RESET PASSWORD (AUTO GENERATE)
    |--------------------------------------------------------------------------
    */

    public function resetPasswordAuto(Request $request)
    {
        $validated = $request->validate([
            'username' => ['required', 'email'],
        ]);

        $email = strtolower($validated['username']);

        Log::channel('auth_daily')->info('Auto reset password request received', [
            'email' => $email,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $user = User::where('email', $email)->first();

        if (! $user) {
            $result = $this->authFail('username not found', 404);

            Log::channel('auth_daily')->warning('Auto reset password result sent', [
                'email' => $email,
                'status' => 404,
                'result' => ['success' => false, 'error_message' => 'username not found'],
            ]);

            return $result;
        }

        $generatedPassword = strtolower(bin2hex(random_bytes(4)));

        DB::transaction(function () use ($user, $generatedPassword): void {
            $user->update([
                'password' => $generatedPassword,
                'mfa_token' => null,
                'login_status' => false,
            ]);

            DB::table('sessions')->where('user_id', $user->id)->delete();

            DB::table('personal_access_tokens')
                ->where('tokenable_id', $user->id)
                ->where('tokenable_type', User::class)
                ->delete();

            $notification = EmailNotification::create([
                'user_id' => $user->id,
                'to_email' => $user->email,
                'subject' => 'Your New Temporary Password',
                'body' => "Hi {$user->name}, your new temporary password is: {$generatedPassword}",
                'status' => 'pending',
                'metadata' => ['type' => 'reset_password_auto'],
            ]);

            SendEmailNotificationJob::dispatch($notification->id)->afterCommit();
        });

        Log::channel('auth_daily')->info('Auto reset password result sent', [
            'email' => $email,
            'status' => 200,
            'result' => ['success' => true],
        ]);

        return response()->json(['success' => true]);
    }

    /*
    |--------------------------------------------------------------------------
    | PRIVATE HELPERS
    |--------------------------------------------------------------------------
    */

    private function verifyPassword(User $user, string $inputPassword): bool
    {
        $stored = (string) $user->password;

        // Legacy raw MD5
        if (preg_match('/^[a-f0-9]{32}$/i', $stored)) {
            $valid = hash_equals(strtolower($stored), $inputPassword);

            // Auto-upgrade to bcrypt if valid
            if ($valid) {
                $user->update([
                    'password' => Hash::make($inputPassword),
                ]);
            }

            return $valid;
        }

        return Hash::check($inputPassword, $stored);
    }

    private function getServerConfig(): ?ServerConfiguration
    {
        return Cache::remember(
            'server_config_latest',
            60,
            fn () => ServerConfiguration::latest('id')->first()
        );
    }

    private function sessionExpired(User $user, int $timeout): bool
    {
        if (! $user->login_status || ! $user->last_login) {
            return false;
        }

        return now()->greaterThan(
            $user->last_login->copy()->addMinutes($timeout)
        );
    }

    private function invalidateUserSession(User $user): void
    {
        $user->update(['login_status' => false]);

        DB::table('sessions')->where('user_id', $user->id)->delete();

        DB::table('personal_access_tokens')
            ->where('tokenable_id', $user->id)
            ->where('tokenable_type', User::class)
            ->delete();
    }

    private function handleMfaFlow(User $user)
    {
        return DB::transaction(function () use ($user) {
            $token = (string) random_int(100000, 999999);

            $user->update(['mfa_token' => $token]);

            $notification = EmailNotification::create([
                'user_id' => $user->id,
                'to_email' => $user->email,
                'subject' => 'Your MFA Verification Code',
                'body' => "Your MFA code is: {$token}",
                'status' => 'pending',
                'metadata' => ['type' => 'mfa'],
            ]);

            SendEmailNotificationJob::dispatch($notification->id)->afterCommit();

            return response()->json([
                'success' => true,
                'mfa_active' => true,
            ]);
        });
    }

    private function issueToken(User $user, bool $isMfa = false)
    {
        return DB::transaction(function () use ($user, $isMfa) {

            $user->update([
                'login_status' => true,
                'last_login' => now(),
                'mfa_token' => null,
            ]);

            DB::table('personal_access_tokens')
                ->where('tokenable_id', $user->id)
                ->where('tokenable_type', User::class)
                ->delete();

            $token = $user->createToken('api-token')->plainTextToken;

            $pushData = [
                'event' => 'login_success',
                'mfa_verified' => $isMfa ? 'true' : 'false',
            ];

            Log::channel('auth_daily')->debug('Queueing login success push notification', [
                'user_id' => $user->id,
                'title' => 'Login Successful',
                'is_mfa' => $isMfa,
                'data' => $pushData,
            ]);

            SendPushNotificationJob::dispatch(
                $user->id,
                'Login Successful',
                $isMfa
                    ? 'You have successfully logged in after MFA verification.'
                    : 'You have successfully logged in.',
                $pushData
            )->afterCommit();

            return response()->json([
                'success' => true,
                'access_token' => $token,
                'token_type' => 'Bearer',
            ]);
        });
    }

    private function authFail(string $message, int $status)
    {
        return response()->json([
            'success' => false,
            'error_message' => $message,
        ], $status);
    }

    private function normalizeIncomingPassword(string $password): string
    {
        return preg_match('/^[a-f0-9]{32}$/i', $password)
            ? strtolower($password)
            : $password;
    }
}
