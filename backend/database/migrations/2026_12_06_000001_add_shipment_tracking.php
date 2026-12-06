<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // 保留原待出貨建立時間，以兩個不可重寫的節點記錄依序推進的模擬配送。
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->timestampTz('shipped_at', 6)->nullable();
            $table->timestampTz('delivered_at', 6)->nullable();
        });

        // 狀態與時間須同時成立，避免直接寫入缺少前一節點或倒序的配送資料。
        DB::statement("ALTER TABLE shipments DROP CONSTRAINT shipments_status_check,
            ADD CONSTRAINT shipments_status_check CHECK (
                (status = 'pending' AND shipped_at IS NULL AND delivered_at IS NULL)
                OR (status = 'shipped' AND shipped_at IS NOT NULL AND delivered_at IS NULL
                    AND shipped_at >= created_at)
                OR (status = 'delivered' AND shipped_at IS NOT NULL AND delivered_at IS NOT NULL
                    AND shipped_at >= created_at AND delivered_at >= shipped_at)
            )");
    }

    // 已推進的配送含不可遺失的歷程，先鎖表檢查後才允許移除全空的新增欄位。
    public function down(): void
    {
        DB::statement('LOCK TABLE shipments IN ACCESS EXCLUSIVE MODE');
        if (DB::table('shipments')->where('status', '!=', 'pending')->exists()) {
            throw new LogicException('Cannot roll back shipment tracking containing shipped or delivered data.');
        }

        // 只還原未推進的待出貨結構，原 shipment 主鍵及建立時間保持不變。
        DB::statement("ALTER TABLE shipments DROP CONSTRAINT shipments_status_check,
            ADD CONSTRAINT shipments_status_check CHECK (status = 'pending')");
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropColumn(['shipped_at', 'delivered_at']);
        });
    }
};
