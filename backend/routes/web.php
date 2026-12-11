<?php

declare(strict_types=1);

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HeadquartersPaymentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\EcpayController;
use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

// 首頁只提供同來源前端容器，私人資料仍須經下方 API 權限檢查。
Route::view('/', 'app');

// 同來源 API 採 web middleware，共享 Laravel session 與 CSRF 驗證。
Route::prefix('api')
    ->middleware('cache.headers:no_store')
    ->group(function (): void {
        // 匿名使用者可先取得 CSRF token，登入與登出回傳同樣的會話格式。
        Route::get('/session', [SessionController::class, 'show']);
        Route::post('/login', [SessionController::class, 'login']);
        Route::post('/logout', [SessionController::class, 'logout']);

        // 商品及門市資訊只對有效登入開放，門市範圍由查詢層檢查。
        Route::middleware('auth')->group(function (): void {
            Route::get('/stores', [CatalogController::class, 'stores']);
            Route::get('/stores/{store}/inventory', [CatalogController::class, 'inventory'])->whereNumber('store');
            Route::get('/products', [CatalogController::class, 'products']);

            // 訂單讀寫沿用現有的身分、會話期限及 CSRF middleware。
            Route::get('/orders', [OrderController::class, 'index']);
            Route::post('/orders', [OrderController::class, 'create']);
            Route::get('/orders/{order}', [OrderController::class, 'show'])->whereNumber('order');
            Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->whereNumber('order');
            Route::post('/orders/{order}/payment', [OrderController::class, 'startPayment'])->whereNumber('order');
            Route::post('/orders/{order}/payment/query', [OrderController::class, 'queryPayment'])
                ->whereNumber('order');

            // 顧客 Stage 操作保留 session 與 CSRF，控制器另核對原單所有權。
            Route::post('/orders/{order}/ecpay/checkout', [EcpayController::class, 'checkout'])->whereNumber('order');
            Route::post('/orders/{order}/ecpay/query', [EcpayController::class, 'query'])->whereNumber('order');

            // 模擬配送沿用 session 與 CSRF，應用邊界逐次檢查總部角色及已付款條件。
            Route::post('/orders/{order}/shipment/ship', [OrderController::class, 'ship'])->whereNumber('order');
            Route::post('/orders/{order}/shipment/deliver', [OrderController::class, 'deliver'])->whereNumber('order');

            // 面板使用同來源登入與 CSRF，控制器在對內外呼前另檢查總部角色。
            Route::get('/mock-payments', [HeadquartersPaymentController::class, 'index']);
            Route::post('/mock-payments/{paymentId}/decision', [HeadquartersPaymentController::class, 'decide'])
                ->whereUuid('paymentId');
            Route::post('/mock-payments/{paymentId}/dispatch', [HeadquartersPaymentController::class, 'dispatch'])
                ->whereUuid('paymentId');
        });
    });
