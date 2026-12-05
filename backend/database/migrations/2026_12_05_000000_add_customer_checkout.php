<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // 以空值保存舊單原狀；新顧客沒有門市權限，收件快照只屬於該張訂單。
    public function up(): void
    {
        DB::statement("ALTER TABLE users DROP CONSTRAINT users_role_store_check,
            ADD CONSTRAINT users_role_store_check CHECK (
                (role IN ('headquarters', 'customer') AND store_id IS NULL)
                OR (role = 'staff' AND store_id IS NOT NULL))");
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('recipient_name', 100)->nullable();
            $table->string('recipient_address', 500)->nullable();
            $table->index(['created_by', 'created_at', 'id']);
        });
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_recipient_pair_check CHECK (
            (recipient_name IS NULL AND recipient_address IS NULL)
            OR (recipient_name IS NOT NULL AND recipient_address IS NOT NULL))');
    }

    // 有顧客或收件快照時拒絕回滾，避免遺失帳號與訂單契約。
    public function down(): void
    {
        DB::statement('LOCK TABLE users, orders IN ACCESS EXCLUSIVE MODE');
        if (
            DB::table('users')->where('role', 'customer')->exists()
            || DB::table('orders')->whereNotNull('recipient_name')->exists()
        ) {
            throw new LogicException('Cannot roll back customer checkout containing customer data.');
        }

        // 只有未使用的增量才能移除，再還原原有角色限制。
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['created_by', 'created_at', 'id']);
            $table->dropColumn(['recipient_name', 'recipient_address']);
        });
        DB::statement("ALTER TABLE users DROP CONSTRAINT users_role_store_check,
            ADD CONSTRAINT users_role_store_check CHECK (
                (role = 'headquarters' AND store_id IS NULL)
                OR (role = 'staff' AND store_id IS NOT NULL))");
    }
};
