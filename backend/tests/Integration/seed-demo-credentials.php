<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Assert;

require __DIR__ . '/../../vendor/autoload.php';
// 載入真正命令與資料庫設定，後續先核對隔離目標才允許建立夾具。
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// 同一公開命令覆蓋準備、正式播種與拒絕路徑；只保留非祕密的狀態與固定輸出。
$seedCredentials = function (string $path, array $options, int $expected): void {
    Assert::assertSame($expected, Artisan::call('store-ordering:seed-demo', ['accounts' => $path] + $options));
};

// 避免 PHP stat 快取掩蓋換檔造成的 UID／GID、權限或 inode 改變。
$credentialIdentity = function (string $path): array {
    clearstatcache(true, $path);
    $stat = stat($path);
    Assert::assertNotFalse($stat);

    return [$stat['uid'], $stat['gid'], $stat['mode'] & 0777, $stat['ino']];
};

// 只允許本案隔離站；先指定唯一 schema，所有遷移與播種都不能落入 public。
Assert::assertSame('store_ordering_test', config('database.connections.pgsql.database'));
$schema = 'seed_credentials_' . bin2hex(random_bytes(6));
config(['database.connections.pgsql.search_path' => [$schema, 'pg_catalog']]);
Assert::assertSame('store_ordering_test', DB::scalar('SELECT current_database()'));
$searchPath = str_replace('"', '', DB::scalar('SHOW search_path'));
Assert::assertSame([$schema, 'pg_catalog'], array_map('trim', explode(',', $searchPath)));

// 合成帳密從未進入既有資料；外層交易連同 schema 一起回滾。
$legacy = [
    'hq@example.test' => 'synthetic-hq-password',
    'taipei@example.test' => 'synthetic-taipei-password',
    'taichung@example.test' => 'synthetic-taichung-password',
];
$original = json_encode($legacy, JSON_THROW_ON_ERROR);
$canonical = tempnam(sys_get_temp_dir(), 'seed-canonical-');
$staging = tempnam(sys_get_temp_dir(), 'seed-staging-');
$missing = tempnam(sys_get_temp_dir(), 'seed-missing-');
Assert::assertNotFalse($canonical);
Assert::assertNotFalse($staging);
Assert::assertNotFalse($missing);
foreach ([$canonical, $staging, $missing] as $path) {
    file_put_contents($path, $original);
    Assert::assertTrue(chmod($path, 0600));
    Assert::assertTrue(chown($path, 12345));
    Assert::assertTrue(chgrp($path, 12346));
}
// 外層交易涵蓋 schema、遷移與播種，結束時一起回滾所有合成資料。
DB::beginTransaction();
try {
    DB::statement('CREATE SCHEMA ' . $schema);
    Assert::assertSame($schema, DB::scalar('SELECT current_schema()'));
    Assert::assertSame(0, Artisan::call('migrate', ['--force' => true]));
    $identity = $credentialIdentity($staging);
    Assert::assertSame([12345, 12346, 0600], array_slice($identity, 0, 3));

    // 真正的準備命令必須寫完五組且保留 inode／擁有者；正式檔與顧客資料仍未改動。
    $seedCredentials($staging, ['--upgrade-accounts' => true], 0);
    Assert::assertSame($identity, $credentialIdentity($staging));
    Assert::assertSame($original, file_get_contents($canonical));
    Assert::assertSame(0, DB::table('users')
        ->where('role', 'customer')
        ->count());
    $prepared = json_decode(file_get_contents($staging), true, flags: JSON_THROW_ON_ERROR);
    Assert::assertCount(5, $prepared);
    Assert::assertCount(5, array_unique($prepared));
    Assert::assertSame($legacy, array_intersect_key($prepared, $legacy));

    // 模擬準備中斷的半份暫存檔；拒絕後可從完整正式檔重新準備，無須重設資料。
    file_put_contents($staging, '{');
    $seedCredentials($staging, ['--upgrade-accounts' => true], 1);
    Assert::assertSame($original, file_get_contents($canonical));
    file_put_contents($staging, $original);
    $seedCredentials($staging, ['--upgrade-accounts' => true], 0);
    Assert::assertSame(0, DB::table('users')
        ->where('role', 'customer')
        ->count());
    Assert::assertSame($identity, $credentialIdentity($staging));

    // 發布後才建立顧客；發布與播種之間中斷，重跑仍沿用同一組已保存憑證。
    Assert::assertTrue(rename($staging, $canonical));
    Assert::assertSame($identity, $credentialIdentity($canonical));
    $published = file_get_contents($canonical);
    $seedCredentials($canonical, [], 0);
    Assert::assertSame(5, DB::table('users')->count());
    $passwords = json_decode($published, true, flags: JSON_THROW_ON_ERROR);
    foreach (DB::table('users')->get() as $user) {
        Assert::assertTrue(Hash::check($passwords[$user->email], $user->password));
    }
    $seedCredentials($canonical, ['--upgrade-accounts' => true], 0);
    $seedCredentials($canonical, [], 0);
    Assert::assertSame($published, file_get_contents($canonical));
    Assert::assertSame($identity, $credentialIdentity($canonical));

    // 資料庫已有顧客時，缺少其憑證的舊檔不能重新產生替代密碼。
    $seedCredentials($missing, ['--upgrade-accounts' => true], 1);
    Assert::assertSame($original, file_get_contents($missing));
    Assert::assertSame(5, DB::table('users')->count());
    Assert::assertSame(1, DB::transactionLevel());
    echo "PASS isolated PostgreSQL schema: prepare/publish/seed/retry/missing credentials; "
        . "Linux 12345:12346 0600 inode preserved.\n";
} finally {
    // 先回滾 schema 與資料，再清理本次建立的憑證暫存檔。
    DB::rollBack();
    foreach ([$canonical, $staging, $missing] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
// 最後從資料庫讀回，確認測試 schema 已隨交易移除。
Assert::assertNull(DB::scalar('SELECT schema_name FROM information_schema.schemata WHERE schema_name = ?', [$schema]));
echo "PASS transaction rolled back; fixture schema removed; no public fallback.\n";
