<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class SeedDemoCredentialsTest extends TestCase
{
    // 透過真正命令核對憑證驗證與環境保護，不讓 PHPUnit 資料庫被示範播種。
    public function testAccountModesKeepStrictCredentialAndDatabaseGuards(): void
    {
        // 只用本次測試的暫存檔保存合成憑證，finally 清理以免殘留帳號檔。
        $path = tempnam(sys_get_temp_dir(), 'store-ordering-accounts-');
        self::assertNotFalse($path);
        $accounts = [
            'hq@example.test' => 'synthetic-hq-password',
            'taipei@example.test' => 'synthetic-taipei-password',
            'taichung@example.test' => 'synthetic-taichung-password',
            'customer1@example.test' => 'synthetic-customer-one-password',
            'customer2@example.test' => 'synthetic-customer-two-password',
        ];

        try {
            // 五組是一般模式唯一集合；三組只有明示舊檔升級或負載模式才可進入資料庫保護。
            $this->writeFixture($path, $accounts);
            $this->assertGuard($path, [], '請指定本案的 PostgreSQL 展示資料庫。');
            $this->assertGuard(
                $path,
                ['--staff-only' => true],
                '初始帳號檔必須是包含完整有效憑證的 0600 JSON 檔案。'
            );
            $this->writeFixture($path, array_slice($accounts, 0, 3, true));
            $this->assertGuard($path, [], '初始帳號檔必須是包含完整有效憑證的 0600 JSON 檔案。');
            $this->assertGuard($path, ['--upgrade-accounts' => true], '請指定本案的 PostgreSQL 展示資料庫。');
            $this->assertGuard($path, ['--staff-only' => true], '請指定本案的 PostgreSQL 展示資料庫。');
            $this->assertGuard($path, ['--staff-only' => true, '--upgrade-accounts' => true], '負載帳號模式不可同時升級顧客。');

            // 缺帳號、多帳號、錯型別、空密碼與 bcrypt 長度越界都不能被較寬鬆模式放行。
            foreach (
                [
                    array_slice($accounts, 0, 4, true),
                    ['unexpected@example.test' => 'synthetic'] + $accounts,
                    ['customer1@example.test' => null] + $accounts,
                    ['customer1@example.test' => ''] + $accounts,
                    ['customer1@example.test' => str_repeat('a', 73)] + $accounts,
                    ['customer1@example.test' => "a\0b"] + $accounts,
                ] as $invalid
            ) {
                $this->writeFixture($path, $invalid);
                $this->assertGuard(
                    $path,
                    ['--upgrade-accounts' => true],
                    '初始帳號檔必須是包含完整有效憑證的 0600 JSON 檔案。'
                );
            }

            // 連結、過寬權限、非 JSON 與大檔案仍在任何資料庫寫入前被拒絕。
            $this->writeFixture($path, $accounts);
            chmod($path, 0644);
            $this->assertGuard($path, [], '初始帳號檔必須是包含完整有效憑證的 0600 JSON 檔案。');
            chmod($path, 0600);
            foreach (['{', str_repeat(' ', 4097)] as $raw) {
                file_put_contents($path, $raw);
                $this->assertGuard($path, [], '初始帳號檔必須是包含完整有效憑證的 0600 JSON 檔案。');
            }
            symlink($path, $path . '.link');
            $this->assertGuard($path . '.link', [], '初始帳號檔必須是包含完整有效憑證的 0600 JSON 檔案。');
        // 不論拒絕斷言是否成功，都清除本次普通檔與測試連結。
        } finally {
            unlink($path);
            if (is_link($path . '.link')) {
                unlink($path . '.link');
            }
        }
    }

    // 用真正的 0600 普通檔案提供合成密碼，避免測試依賴使用者私密檔。
    private function writeFixture(string $path, array $accounts): void
    {
        file_put_contents($path, json_encode($accounts, JSON_THROW_ON_ERROR));
        chmod($path, 0600);
    }

    // 固定拒絕訊息證明到達的是預期驗證層，不能只以相同失敗狀態遮蔽錯誤。
    private function assertGuard(string $path, array $options, string $message): void
    {
        self::assertSame(1, Artisan::call('store-ordering:seed-demo', ['accounts' => $path] + $options));
        self::assertStringContainsString($message, Artisan::output());
    }
}
