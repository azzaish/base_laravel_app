<?php

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/verify-mfa', [AuthController::class, 'verifyMfa']);
Route::post('/resend-mfa-token', [AuthController::class, 'resendMfaToken']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);
Route::post('/reset-password-auto', [AuthController::class, 'resetPasswordAuto']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user-info', [UserController::class, 'userInfo']);
    Route::post('/push/register-token', [UserController::class, 'registerDeviceToken']);
    Route::post('/push/send-test', [UserController::class, 'sendTestPush']);

    Route::get('/user', function (Request $request) {
        return $request->user();
    });
});
