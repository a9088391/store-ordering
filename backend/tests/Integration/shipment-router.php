<?php

declare(strict_types=1);

use App\Payments\EcpayProtocol;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArgvInput;

require '/app/vendor/autoload.php';

// 此路由只供第 11 票本機隔離驗收；schema 必須先由受控 harness 建立，不可回落 public。
$schema = getenv('SHIPMENT_FIXTURE_SCHEMA');
if (!is_string($schema) || preg_match('/\Ashipment_http_[a-f0-9]{12}\z/', $schema) !== 1) {
    throw new LogicException('Refusing unknown shipment fixture schema.');
}

// 原映像 build 資產交回 builtin server，實體路徑限定 public/build，API 永遠走 Laravel。
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $asset = is_string($path) ? realpath('/app/public' . $path) : false;
    if (
        $asset !== false
        && str_starts_with($asset, '/app/public/build/')
        && is_file($asset)
    ) {
        return false;
    }
}

$app = require '/app/bootstrap/app.php';

// 設定載入後才指定獨立 schema、cookie 及合成供應商，不改原映像或 Stage 設定。
$app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($schema): void {
    // 先核對設定仍指向本案隔離資料庫，避免 fixture 覆寫展示環境設定。
    $config = $app->make('config');
    if ($config->get('database.connections.pgsql.database') !== 'store_ordering_test') {
        throw new LogicException('Refusing non-test shipment fixture database.');
    }
    // 通過目標檢查後才指定獨立 schema、cookie 與合成供應商，保留原映像不變。
    $config->set('database.connections.pgsql.search_path', $schema);
    $config->set('session.cookie', 'shipment11_fixture_session');
    $config->set('services.ecpay', [
        'enabled' => true,
        'merchant_id' => '3002607',
        'hash_key' => 'synthetic-key',
        'hash_iv' => 'synthetic-iv',
        'return_url' => 'https://callback.example.test/api/ecpay/notifications',
    ]);
});

// CLI 遷移及所有 HTTP 業務請求都核對實際目標，僅在該 schema 內讀取原付款識別。
$app->booted(static function () use ($schema): void {
    $target = DB::selectOne('SELECT current_database() AS name, current_schema() AS schema');
    if ($target->name !== 'store_ordering_test' || $target->schema !== $schema) {
        throw new LogicException('Wrong shipment HTTP fixture target.');
    }

    // 禁止任何真實外呼；唯一可替換的是官方固定查單 URL，其他目的地立即失敗。
    Http::preventStrayRequests();
    // 只在固定查單邊界產生合成可信結果，並核對請求及業務交易已結束。
    Http::fake([EcpayProtocol::QUERY_URL => static function (ClientRequest $outbound) {
        $trade = $outbound['MerchantTradeNo'];
        if (
            $outbound->method() !== 'POST'
            || $outbound['MerchantID'] !== '3002607'
            || !is_string($trade)
            || DB::transactionLevel() !== 0
        ) {
            return Http::response('fixture rejected', 500);
        }

        // 必須是本 schema 經正式 checkout 建立的 ECPay 意圖，不替不存在的交易造付款。
        $intent = DB::table('payment_intents')
            ->where('provider', 'ecpay')
            ->where('merchant_trade_no', $trade)
            ->first();
        if ($intent === null) {
            return Http::response('fixture rejected', 500);
        }

        // 預設可信成功；需驗付款待確認或失敗時，harness 可用本地檔按原交易指定結果。
        $providerFile = __DIR__ . '/provider.json';
        $configuration = is_file($providerFile)
            ? json_decode(file_get_contents($providerFile), true, flags: JSON_THROW_ON_ERROR)
            : [];
        $result = $configuration['results'][$trade] ?? 'paid';
        $status = match ($result) {
            'pending' => '0',
            'paid' => '1',
            'failed' => '10200095',
            default => throw new LogicException('Unknown shipment fixture payment result.'),
        };
        // 沿本 schema 的原意圖組成簽章回應，成功或失敗仍交正式付款流程套用。
        $fields = [
            'MerchantID' => '3002607',
            'MerchantTradeNo' => $trade,
            'TradeAmt' => (string) $intent->amount,
            'TradeNo' => substr(hash('sha256', $trade), 0, 20),
            'TradeStatus' => $status,
        ];
        $fields['CheckMacValue'] = EcpayProtocol::mac($fields, 'synthetic-key', 'synthetic-iv');

        return Http::response(http_build_query($fields));
    }]);
});

// CLI 沿原 Artisan 命令播種及遷移，HTTP 沿完整 middleware 驗收 session 與 CSRF。
if (PHP_SAPI === 'cli') {
    exit($app->handleCommand(new ArgvInput(['artisan', ...array_slice($argv, 1)])));
}
$app->handleRequest(Request::capture());
