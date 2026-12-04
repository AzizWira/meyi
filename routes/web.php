<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\PortalController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'portal')->name('home');
Route::view('/login', 'portal')->name('login');
Route::view('/register', 'portal');
Route::view('/forgot-password', 'portal');
Route::get('/preview/{role?}', function (string $role = 'reseller') {
    abort_unless(app()->environment('local'), 404);

    return view('portal', ['preview' => $role]);
});
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:8,1');
Route::post('/auth/otp', [AuthController::class, 'requestOtp'])->middleware('throttle:2,1');
Route::post('/auth/otp/confirm', [AuthController::class, 'confirmOtp'])->middleware('throttle:8,1');
Route::get('/auth/google', [AuthController::class, 'google']);
Route::get('/auth/google/callback', [AuthController::class, 'googleCallback']);
Route::middleware('auth')->group(function (): void {
    Route::get('/app/{path?}', fn () => response()->view('portal')->header('Cache-Control', 'private, no-store'))->where('path', '.*');
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::prefix('portal')->group(function (): void {
        Route::get('/bootstrap', [PortalController::class, 'bootstrap']);
        Route::post('/verification', [PortalController::class, 'verification'])->middleware('throttle:5,1');
        Route::post('/resellers/{id}/decision', [PortalController::class, 'verifyReseller']);
        Route::post('/tickets', [PortalController::class, 'create'])->middleware('throttle:10,1');
        Route::get('/tickets/{id}', [PortalController::class, 'detail']);
        Route::post('/tickets/{id}/decision', [PortalController::class, 'decision']);
        Route::get('/tickets/{id}/proof', [PortalController::class, 'proof']);
        Route::post('/preferences', [PortalController::class, 'preferences']);
        Route::post('/subscriptions', [PortalController::class, 'subscription']);
        Route::post('/catalog', [PortalController::class, 'catalog']);
        Route::post('/notifications/{id}/read', [PortalController::class, 'readNotification']);
    });
});
