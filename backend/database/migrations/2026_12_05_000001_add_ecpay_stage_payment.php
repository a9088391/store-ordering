<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // 既有意圖預設 mock 並保留識別；Stage 表單快照讓回應遺失後仍恢復相同付款。
    public function up(): void
    {
        Schema::table('payment_intents', function (Blueprint $table): void {
            $table->string('provider')->default('mock');
            $table->string('merchant_trade_no', 20)->nullable()->unique();
            $table->string('provider_trade_no', 20)->nullable()->unique();
            $table->jsonb('checkout_fields')->nullable();
        });
        DB::statement("ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_provider_check CHECK (
            (provider = 'mock' AND merchant_trade_no IS NULL AND provider_trade_no IS NULL AND checkout_fields IS NULL)
            OR (provider = 'ecpay' AND merchant_trade_no IS NOT NULL AND checkout_fields IS NOT NULL
                AND create_pending = false))");

        // 一張訂單只有一筆履約準備；目前不提供出貨派送或狀態變更。
        Schema::create('shipments', function (Blueprint $table): void {
            $table->foreignId('order_id')->primary()->constrained('orders');
            $table->string('status')->default('pending');
            $table->timestampTz('created_at', 6);
        });
        DB::statement("ALTER TABLE shipments ADD CONSTRAINT shipments_status_check CHECK (status = 'pending')");
    }

    // 真實付款及待出貨資料不可由回滾抹去；空的增量才可安全移除。
    public function down(): void
    {
        DB::statement('LOCK TABLE payment_intents, shipments IN ACCESS EXCLUSIVE MODE');
        if (DB::table('payment_intents')->where('provider', 'ecpay')->exists() || DB::table('shipments')->exists()) {
            throw new LogicException('Cannot roll back ECPay payments or shipments containing data.');
        }
        Schema::dropIfExists('shipments');
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT payment_intents_provider_check');
        Schema::table('payment_intents', function (Blueprint $table): void {
            $table->dropColumn(['provider', 'merchant_trade_no', 'provider_trade_no', 'checkout_fields']);
        });
    }
};
