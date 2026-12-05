<?php

declare(strict_types=1);

use App\Http\Controllers\PaymentNotificationController;
use App\Http\Controllers\EcpayNotificationController;
use Illuminate\Support\Facades\Route;

// 只有訂單應用接收通知；獨立的機器入口只使用驗簽，沒有瀏覽器 session 或 CSRF。
Route::post('/payment-notifications', PaymentNotificationController::class)->middleware('cache.headers:no_store');

// Stage 表單通知是獨立機器協定，不經瀏覽器 session 或 CSRF middleware。
Route::post('/ecpay/notifications', EcpayNotificationController::class)->middleware('cache.headers:no_store');
