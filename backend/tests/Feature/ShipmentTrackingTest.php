<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Payments\EcpayProtocol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ShipmentTrackingTest extends TestCase
{
    // 從真實建單及可信查單取得原出貨，總部依序推進後本人讀到相同的永久歷程。
    public function testHeadquartersShipsAndDeliversExistingPaidShipmentWithoutRepeatedEffects(): void
    {
        // 以公開付款流程形成 pending 出貨，先保存其建立時間作後續物流節點基準。
        $id = $this->paidOrder();
        $pending = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json('data');
        $this->assertSame(['pending'], array_column($pending['shipment']['history'], 'status'));
        $this->assertSame('2026-12-06T01:00:00.000000Z', $pending['shipment']['history'][0]['occurredAt']);

        // 物流只推進原紀錄；付款、訂單歷程及庫存異動必須保持不變。
        $this->authenticate(1);
        $inventory = $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->json();
        $this->setDatabaseClock('2026-12-06 02:00:00+00');
        $shipped = $this
            ->postJson("/api/orders/$id/shipment/ship")
            ->assertOk()
            ->assertJsonPath('data.shipment.status', 'shipped')
            ->json();
        $this->assertSame(['pending', 'shipped'], array_column($shipped['data']['shipment']['history'], 'status'));
        $this->assertSame('2026-12-06T02:00:00.000000Z', $shipped['data']['shipment']['history'][1]['occurredAt']);
        $this->setDatabaseClock('2026-12-06 02:30:00+00');
        $this
            ->postJson("/api/orders/$id/shipment/ship")
            ->assertOk()
            ->assertExactJson($shipped);

        // 遲到的出貨重送不能反轉送達，也不能覆寫最初的出貨及送達時間。
        $this->setDatabaseClock('2026-12-06 03:00:00+00');
        $delivered = $this
            ->postJson("/api/orders/$id/shipment/deliver")
            ->assertOk()
            ->assertJsonPath('data.shipment.status', 'delivered')
            ->json();
        $this->assertSame(
            ['pending', 'shipped', 'delivered'],
            array_column($delivered['data']['shipment']['history'], 'status'),
        );
        $this->assertSame('2026-12-06T03:00:00.000000Z', $delivered['data']['shipment']['history'][2]['occurredAt']);
        $this->setDatabaseClock('2026-12-06 04:00:00+00');
        $this
            ->postJson("/api/orders/$id/shipment/deliver")
            ->assertOk()
            ->assertExactJson($delivered);
        $this
            ->postJson("/api/orders/$id/shipment/ship")
            ->assertOk()
            ->assertExactJson($delivered);
        $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->assertExactJson($inventory);

        // 顧客與總部共享同一份詳情，收件資訊仍取自原單而非操作參數。
        $this->authenticate(4);
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($delivered);
        $this->assertSame(['name' => '合成收件人', 'address' => '測試地址'], $delivered['data']['recipient']);
        foreach (['status', 'payment', 'history', 'stockLedger', 'anomalies'] as $field) {
            $this->assertSame($pending[$field], $delivered['data'][$field]);
        }
        $this->assertDatabaseCount('shipments', 1);
        Http::assertSentCount(1);
    }

    // 所有未成功付款的狀態都禁止兩種物流操作，拒絕時保留原詳情及出貨數量。
    #[DataProvider('nonPaidStates')]
    public function testNonPaidOrdersCannotAdvanceShipment(string $state): void
    {
        // 每種狀態都經原公開付款或取消入口形成，到期則固定在契約的等號邊界。
        $id = $this->order();
        if ($state === 'processing' || $state === 'failed') {
            $this->postJson("/api/orders/$id/ecpay/checkout")->assertOk();
        }
        if ($state === 'failed') {
            $this->settleOrder($id, '10200095');
        }
        if ($state === 'cancelled') {
            $this->postJson("/api/orders/$id/cancel")->assertOk();
        }
        if ($state === 'expired') {
            $this->setDatabaseClock('2026-12-06 00:15:00+00');
            $this->postJson("/api/orders/$id/ecpay/checkout")->assertConflict();
        }

        // 總部雖可讀取全部門市，也不得為未付款或已失效訂單建立出貨。
        $this->authenticate(1);
        $before = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', $state)
            ->json();
        $inventory = $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->json();
        foreach (['ship', 'deliver'] as $operation) {
            $this
                ->postJson("/api/orders/$id/shipment/$operation")
                ->assertConflict()
                ->assertJsonPath('code', 'ORDER_STATE_CONFLICT');
            $this
                ->getJson("/api/orders/$id")
                ->assertOk()
                ->assertExactJson($before);
        }
        $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->assertExactJson($inventory);
        $this->assertDatabaseCount('shipments', 0);
    }

    // 狀態集合取自核准訂單終局與付款待確認契約，不用直接改表製造狀態。
    public static function nonPaidStates(): array
    {
        return [
            ['awaiting_payment'], ['processing'], ['failed'], ['cancelled'], ['expired'],
        ];
    }

    // 必須先出貨才能送達，拒絕略過節點後仍可沿原紀錄正常操作。
    public function testPendingShipmentCannotSkipShipping(): void
    {
        // 取得唯一待出貨紀錄，再以總部角色直接嘗試送達以驗證節點不可略過。
        $id = $this->paidOrder();
        $this->authenticate(1);
        $before = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json();
        $this
            ->postJson("/api/orders/$id/shipment/deliver")
            ->assertConflict()
            ->assertJsonPath('code', 'ORDER_STATE_CONFLICT');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($before);
        $this
            ->postJson("/api/orders/$id/shipment/ship")
            ->assertOk()
            ->assertJsonPath('data.shipment.status', 'shipped')
            ->assertJsonCount(2, 'data.shipment.history');
    }

    // 物流寫入僅限總部；顧客所有權及店員門市範圍仍沿用既有訂單讀取規則。
    public function testShipmentAuthorizationAndDetailIsolationRemainEnforced(): void
    {
        // 保存本人已付款詳情，讓角色拒絕與跨店讀取都能對照未變更的原單。
        $id = $this->paidOrder();
        $detail = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json();

        // 本人、他人及店員皆不能直接呼叫出貨或送達，拒絕後不改動原單。
        foreach ([4, 5, 2, 3] as $actor) {
            $this->authenticate($actor);
            foreach (['ship', 'deliver'] as $operation) {
                $this->postJson("/api/orders/$id/shipment/$operation")->assertForbidden();
            }
        }

        // 同出貨點的其他顧客及跨店店員，查本人原單與不存在單號均得到相同 404。
        foreach ([5, 3] as $actor) {
            $this->authenticate($actor);
            $missing = $this
                ->getJson('/api/orders/999999')
                ->assertNotFound()
                ->json();
            $this
                ->getJson("/api/orders/$id")
                ->assertNotFound()
                ->assertExactJson($missing);
        }
        $this->authenticate(2);
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($detail);
        $this->authenticate(1);
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($detail);

        // 匿名請求必須先登入，不能藉配送入口讀回收件資料。
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach (['ship', 'deliver'] as $operation) {
            $this->postJson("/api/orders/$id/shipment/$operation")->assertUnauthorized();
        }
    }

    // 路徑必須是既有正安全整數，未知或非法識別一律不產生物流副作用。
    public function testShipmentRoutesRejectUnknownAndInvalidOrderIds(): void
    {
        // 先保存合法原單及唯一出貨，再以總部身分逐一嘗試無效路徑。
        $id = $this->paidOrder();
        $this->authenticate(1);
        $before = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json();
        foreach (['999999', 'abc', '9007199254740992', '0'] as $invalid) {
            foreach (['ship', 'deliver'] as $operation) {
                $this->postJson("/api/orders/$invalid/shipment/$operation")->assertNotFound();
            }
        }
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($before);
        $this->assertDatabaseCount('shipments', 1);
    }

    // 原門市 mock 付款不含電商履約準備，即使已付款也不能憑新入口補建出貨。
    public function testPaidMockOrderWithoutShipmentRemainsUnchanged(): void
    {
        $this->order();
        $this->authenticate(2);
        $id = $this
            ->postJson('/api/orders', [
                'operationKey' => 'staff-mock-order', 'storeId' => 1,
                'items' => [['productId' => 1, 'quantity' => 2]],
            ])
            ->assertCreated()
            ->json('data.id');
        // 只替換 mock 服務的外部 HTTP 回覆，仍由真實付款公開入口完成扣庫存。
        Http::preventStrayRequests()->fake([
            'http://mock-payment:8000/api/payments' => static fn ($request) => Http::response([
                'data' => ['status' => 'paid'] + $request->data(),
            ]),
        ]);
        $this
            ->postJson("/api/orders/$id/payment")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
        $this->authenticate(1);
        $before = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json();
        $inventory = $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->json();
        foreach (['ship', 'deliver'] as $operation) {
            $this
                ->postJson("/api/orders/$id/shipment/$operation")
                ->assertConflict()
                ->assertJsonPath('code', 'ORDER_STATE_CONFLICT');
        }
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($before);
        $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->assertExactJson($inventory);
        $this->assertDatabaseCount('shipments', 0);
    }

    // 僅在 guarded PHPUnit 交易還原舊表再升級，證明既有待出貨主鍵與建立時間原樣保留。
    public function testMigrationPreservesExistingPendingShipment(): void
    {
        // 保留未推進的原出貨與完整詳情，在專用測試交易核對增量升降級。
        $id = $this->paidOrder();
        $before = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json();
        $migration = require database_path('migrations/2026_12_06_000001_add_shipment_tracking.php');

        // pending 沒有新增歷程可遺失，允許降回第 10 票結構後再次執行增量遷移。
        $migration->down();
        $this->assertDatabaseCount('shipments', 1);
        $migration->up();
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($before);
        $this->assertDatabaseCount('shipments', 1);
    }

    // 已出貨及已送達含新增持久化歷程，回滾必須拒絕且不可更動任何原節點。
    #[DataProvider('advancedStates')]
    public function testMigrationRefusesRollbackWithAdvancedShipment(string $state): void
    {
        // 先經公開付款與出貨操作形成持久節點，再核對降版拒絕保護原歷程。
        $id = $this->paidOrder();
        $this->authenticate(1);
        $this->postJson("/api/orders/$id/shipment/ship")->assertOk();
        if ($state === 'delivered') {
            $this->postJson("/api/orders/$id/shipment/deliver")->assertOk();
        }
        $before = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json();
        $migration = require database_path('migrations/2026_12_06_000001_add_shipment_tracking.php');

        // 拒絕是資料保護契約，不以刪除出貨或回寫 pending 來讓回滾成功。
        try {
            $migration->down();
            $this->fail('Advanced shipment rollback must be refused.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Cannot roll back shipment tracking containing shipped or delivered data.',
                $exception->getMessage(),
            );
        }
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($before);
        $this->assertDatabaseCount('shipments', 1);
    }

    // 兩個已新增時間的狀態都不可回滾，不能只檢查最終送達。
    public static function advancedStates(): array
    {
        return [['shipped'], ['delivered']];
    }

    // 合成供應商只替換 HTTP 邊界，付款成功仍走既有公開查單及庫存交易。
    private function paidOrder(): int
    {
        $id = $this->order();
        $this->postJson("/api/orders/$id/ecpay/checkout")->assertOk();
        $this->settleOrder($id, '1');

        return $id;
    }

    // 重用原付款表單識別，合成可信成功或失敗回覆，不繞過訂單結果套用流程。
    private function settleOrder(int $id, string $status): void
    {
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $fields = [
            'MerchantID' => '3002607', 'MerchantTradeNo' => $checkout['MerchantTradeNo'],
            'TradeNo' => '26000000000000000001', 'TradeAmt' => '90', 'TradeStatus' => $status,
        ];
        $fields['CheckMacValue'] = EcpayProtocol::mac($fields, 'synthetic-key', 'synthetic-iv');
        Http::preventStrayRequests()->fake([EcpayProtocol::QUERY_URL => Http::response(http_build_query($fields))]);

        // 付款確認時間獨立於建單時間，pending 歷程必須沿用既有出貨建立時間。
        $this->setDatabaseClock('2026-12-06 01:00:00+00');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', $status === '1' ? 'paid' : 'failed');
    }

    // 以最小資料建立可追溯顧客訂單，總部及店員留供角色隔離案例使用。
    private function order(): int
    {
        config(['services.ecpay' => [
            'enabled' => true, 'merchant_id' => '3002607', 'hash_key' => 'synthetic-key',
            'hash_iv' => 'synthetic-iv', 'return_url' => 'https://callback.example.test/api/ecpay/notifications',
        ], 'app.url' => 'http://localhost']);

        // 固定開單時間及兩店帳號，所有可變 fixture 都留在 PHPUnit 自動回滾交易內。
        $this->setDatabaseClock('2026-12-06 00:00:00+00');
        DB::table('stores')->insert([['id' => 1, 'name' => '台北門市'], ['id' => 2, 'name' => '台中門市']]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => '總部', 'email' => 'hq@example.test', 'role' => 'headquarters',
                'store_id' => null, 'password' => 'unused'],
            ['id' => 2, 'name' => '店員', 'email' => 'staff@example.test', 'role' => 'staff',
                'store_id' => 1, 'password' => 'unused'],
            ['id' => 3, 'name' => '其他店員', 'email' => 'staff-other@example.test', 'role' => 'staff',
                'store_id' => 2, 'password' => 'unused'],
            ['id' => 4, 'name' => '顧客', 'email' => 'customer@example.test', 'role' => 'customer',
                'store_id' => null, 'password' => 'unused'],
            ['id' => 5, 'name' => '其他顧客', 'email' => 'other@example.test', 'role' => 'customer',
                'store_id' => null, 'password' => 'unused'],
        ]);
        DB::table('products')->insert(['id' => 1, 'name' => '咖啡', 'price' => 45]);
        DB::table('store_inventory')->insert(['store_id' => 1, 'product_id' => 1, 'on_hand' => 12]);

        // 本人透過建單 API 保存收件資訊及保留庫存，避免直接 SQL 繞過新流程。
        // 使用本人角色送出已備妥的合成資料，保留正式 API 的驗證與庫存交易。
        $this->authenticate(4);

        return $this
            ->postJson('/api/orders', [
                'operationKey' => 'shipment-order', 'items' => [['productId' => 1, 'quantity' => 2]],
                'recipient' => ['name' => '合成收件人', 'address' => '測試地址'],
            ])
            ->assertCreated()
            ->json('data.id');
    }

    // 使用真實角色與會話期限；CSRF 由 Main 在啟用 middleware 的本機 HTTP 補驗。
    private function authenticate(int $id): void
    {
        $this->actingAs(User::query()->findOrFail($id))
            ->withSession(['authenticated_at' => time(), 'last_activity_at' => time()]);
    }
}
