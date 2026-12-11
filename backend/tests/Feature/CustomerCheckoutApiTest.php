<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class CustomerCheckoutApiTest extends TestCase
{
    // 從既有 HTTP 建單入口驗證顧客固定出貨點、收件快照及同店本人隔離。
    public function testCustomerCheckoutUsesFixedStoreAndPrivateOwnership(): void
    {
        // 建立本人顧客與另一顧客共用出貨點的資料，讓本人隔離不被門市範圍取代。
        $this->fixture();
        $this->authenticate(4);
        $draft = $this->draft('customer-checkout');
        $id = $this
            ->postJson('/api/orders', $draft)
            ->assertCreated()
            ->assertJsonPath('data.storeId', 1)
            ->assertJsonPath('data.total', 90)
            ->assertJsonPath('data.status', 'awaiting_payment')
            ->assertJsonPath('data.recipient', $draft['recipient'])
            ->json('data.id');
        $this
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->getJson("/api/orders/$id")->assertOk();

        // 同一出貨點的另一顧客不能讀取或取消，也不能以門市權限取代所有權。
        $this->authenticate(5);
        $this
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson("/api/orders/$id")->assertNotFound();
        $this->postJson("/api/orders/$id/cancel")->assertNotFound();
        $this->getJson('/api/orders?storeId=1')->assertNotFound();
        $this
            ->getJson('/api/stores')
            ->assertOk()
            ->assertExactJson(['data' => []]);
        $this->getJson('/api/stores/1/inventory')->assertNotFound();
        $this->getJson('/api/mock-payments')->assertForbidden();
    }

    // 同鍵重送保留原快照，收件人或商品不同都不得另占庫存；取消只釋放一次。
    public function testReplaySnapshotAndCancellationStayAtomic(): void
    {
        // 經公開入口建立多品項顧客單，保存完整回應作為重送及取消後的比對基準。
        $this->fixture();
        $this->authenticate(4);
        $draft = $this->draft('replay');
        $draft['items'][] = ['productId' => 2, 'quantity' => 1];
        $created = $this
            ->postJson('/api/orders', $draft)
            ->assertCreated()
            ->assertJsonPath('data.total', 150)
            ->assertJsonCount(2, 'data.items')
            ->json();
        $id = $created['data']['id'];
        DB::table('products')
            ->where('id', 1)
            ->update(['price' => 99, 'name' => '改名商品']);
        $this
            ->postJson('/api/orders', $draft)
            ->assertOk()
            ->assertExactJson($created);
        $reordered = $draft;
        $reordered['items'] = array_reverse($draft['items']);
        $this
            ->postJson('/api/orders', $reordered)
            ->assertOk()
            ->assertExactJson($created);

        // 原值保留空白作操作鍵與收件快照比較，內容不同時不能變更原單。
        foreach (['name', 'address'] as $field) {
            $changed = $draft;
            $changed['recipient'][$field] .= ' ';
            $this
                ->postJson('/api/orders', $changed)
                ->assertConflict()
                ->assertJsonPath('code', 'OPERATION_KEY_CONFLICT');
        }
        $changed = $draft;
        $changed['items'][0]['quantity'] = 3;
        $this
            ->postJson('/api/orders', $changed)
            ->assertConflict()
            ->assertJsonPath('code', 'OPERATION_KEY_CONFLICT');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($created);
        $cancelled = $this
            ->postJson("/api/orders/$id/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonCount(2, 'data.history')
            ->assertJsonCount(4, 'data.stockLedger')
            ->json();
        $this
            ->postJson("/api/orders/$id/cancel")
            ->assertOk()
            ->assertExactJson($cancelled);
        $this
            ->postJson('/api/orders', $draft)
            ->assertOk()
            ->assertExactJson($cancelled);
        $this->authenticate(2);
        $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->assertJsonPath('data.0.available', 12);
        $this->assertDatabaseCount('orders', 1);
    }

    // 缺貨拒絕整筆；兩顧客先後取最後一件時僅一筆保留，取消後可重新購買。
    public function testShortageNeverCreatesPartialReservations(): void
    {
        // 刻意讓第二品項不足，確認失敗不留下第一品項的部分保留。
        $this->fixture();
        $this->authenticate(4);
        $draft = $this->draft('shortage');
        $draft['items'][] = ['productId' => 2, 'quantity' => 2];
        $this
            ->postJson('/api/orders', $draft)
            ->assertConflict()
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('order_history', 0);
        $this->assertDatabaseCount('stock_ledger', 0);

        // 改為單一最後庫存商品，第二個身分失敗後不得留下另一筆訂單。
        $draft['items'] = [['productId' => 2, 'quantity' => 1]];
        $id = $this
            ->postJson('/api/orders', $draft)
            ->assertCreated()
            ->json('data.id');
        $this->authenticate(5);
        $this
            ->postJson('/api/orders', $draft)
            ->assertConflict()
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->authenticate(4);
        $this->postJson("/api/orders/$id/cancel")->assertOk();
        $this->authenticate(5);
        $otherId = $this
            ->postJson('/api/orders', $draft)
            ->assertCreated()
            ->assertJsonPath('data.storeId', 1)
            ->json('data.id');
        $this
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this
            ->getJson("/api/orders/$otherId")
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_payment');
        $this->authenticate(1);
        $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->assertJsonPath('data.0.available', 12)
            ->assertJsonPath('data.1.available', 0);
        $this
            ->getJson('/api/stores/2/inventory')
            ->assertOk()
            ->assertJsonPath('data.0.available', 4);
        $this->authenticate(5);
        $this
            ->postJson("/api/orders/$otherId/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this
            ->getJson("/api/orders/$otherId")
            ->assertOk()
            ->assertJsonCount(2, 'data.stockLedger');
    }

    // 在期限前及恰好期限的真實取消入口驗證到期、重送與背景工作不重複釋放。
    public function testExpiryDeadlineAndRepeatedWorkerReleaseOnce(): void
    {
        // 由真實建單取得期限，再把資料庫牆鐘移到恰好到期時操作取消。
        $this->fixture();
        $this->authenticate(4);
        $this->setDatabaseClock('2026-12-05 00:00:00+00');
        $draft = $this->draft('expiry');
        $id = $this
            ->postJson('/api/orders', $draft)
            ->assertCreated()
            ->json('data.id');
        $this->setDatabaseClock('2026-12-05 00:15:00+00');
        $this
            ->postJson("/api/orders/$id/cancel")
            ->assertConflict()
            ->assertJsonPath('code', 'ORDER_STATE_CONFLICT');
        Artisan::call('store-ordering:expire-orders');
        Artisan::call('store-ordering:expire-orders');
        $expired = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonCount(2, 'data.history')
            ->assertJsonCount(2, 'data.stockLedger')
            ->json();
        $this
            ->postJson('/api/orders', $draft)
            ->assertOk()
            ->assertExactJson($expired);
        $this->postJson("/api/orders/$id/cancel")->assertConflict();
        $this->authenticate(2);
        $this
            ->getJson('/api/stores/1/inventory')
            ->assertOk()
            ->assertJsonPath('data.0.available', 12);
    }

    // 舊模擬付款對所有顧客與顧客訂單關閉，營運角色仍可使用舊單流程。
    public function testMockPaymentCannotActOnCustomerCheckoutForAnyRole(): void
    {
        // 分別建立舊門市單與顧客單，對照兩種付款入口的角色及訂單類型邊界。
        $this->fixture();
        $this->authenticate(2);
        $legacy = $this
            ->postJson('/api/orders', [
                'operationKey' => 'legacy', 'storeId' => 1, 'items' => [['productId' => 1, 'quantity' => 1]],
            ])
            ->assertCreated()
            ->assertJsonMissingPath('data.recipient')
            ->json('data.id');
        $this->authenticate(4);
        $customer = $this
            ->postJson('/api/orders', $this->draft('no-mock'))
            ->assertCreated()
            ->json('data.id');
        Http::preventStrayRequests()->fake();

        // 所有人在兩個付款入口都不能替顧客單產生意圖或遠端請求。
        foreach ([4, 5, 2, 1] as $actor) {
            $this->authenticate($actor);
            foreach (['payment', 'payment/query'] as $operation) {
                $this->postJson("/api/orders/$customer/$operation")->assertNotFound();
                if ($actor === 4 || $actor === 5) {
                    $this->postJson("/api/orders/$legacy/$operation")->assertNotFound();
                }
            }
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('payment_intents', 0);
        $this
            ->getJson("/api/orders/$customer")
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_payment')
            ->assertJsonCount(1, 'data.history')
            ->assertJsonCount(1, 'data.stockLedger');
        $this
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    // 保留原始 JSON 型別，拒絕任意出貨點、價格與收件快照格式，且不產生任何保留。
    public function testStrictCustomerInputBoundsHaveNoBusinessEffects(): void
    {
        // 先取得有效顧客草稿，逐欄改成非法輸入以隔離驗證失敗原因。
        $this->fixture();
        $this->authenticate(4);
        $draft = $this->draft('invalid');
        // 列出非法欄位組合，再按收件欄位與數值型別展開拒絕案例。
        $invalid = [
            ['storeId' => 1] + $draft,
            ['price' => 1] + $draft,
            ['recipient' => null] + $draft,
            ['recipient' => []] + $draft,
            ['recipient' => ['name' => '測試']] + $draft,
            ['recipient' => ['name' => '測試', 'address' => '地址', 'phone' => '123']] + $draft,
            ['items' => []] + $draft,
            ['items' => array_fill(0, 101, ['productId' => 1, 'quantity' => 1])] + $draft,
            ['items' => [['productId' => 1, 'quantity' => 1], ['productId' => 1, 'quantity' => 1]]] + $draft,
            ['items' => [['productId' => 999, 'quantity' => 1]]] + $draft,
            ['operationKey' => ''] + $draft,
            ['operationKey' => true] + $draft,
        ];
        foreach (['name' => 100, 'address' => 500] as $field => $limit) {
            foreach ([null, false, 123, '', '　 ', "a\nb", str_repeat('測', $limit + 1)] as $value) {
                $changed = $draft;
                $changed['recipient'][$field] = $value;
                $invalid[] = $changed;
            }
        }
        foreach (['productId', 'quantity'] as $field) {
            foreach (['1', false, 1.0, 0, -1, 9007199254740992] as $value) {
                $changed = $draft;
                $changed['items'][0][$field] = $value;
                $invalid[] = $changed;
            }
        }
        // 直接送原始 JSON，保留浮點與整數差異並確認每次都被欄位驗證拒絕。
        foreach ($invalid as $body) {
            $raw = json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $this
                ->call('POST', '/api/orders', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)
                ->assertUnprocessable()
                ->assertJsonPath('code', 'VALIDATION_FAILED');
        }
        // 另外核對破損與超限本文，失敗後不得留下訂單或庫存異動。
        $this->call('POST', '/api/orders', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{')
            ->assertUnprocessable();
        $this->call('POST', '/api/orders', [], [], [], ['CONTENT_TYPE' => 'application/json'], str_repeat(' ', 65537))
            ->assertStatus(413);
        $this
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('stock_ledger', 0);

        // 合法 Unicode 邊界按字數計算且原值保留，避免把位元組上限當成字數。
        $draft['recipient'] = ['name' => str_repeat('測', 100), 'address' => str_repeat('址', 500)];
        $this
            ->postJson('/api/orders', $draft)
            ->assertCreated()
            ->assertJsonPath('data.recipient', $draft['recipient']);
    }

    // 草稿範圍隨同一帳號資料列保持穩定，但不同顧客或重建的資料列不能取回舊草稿。
    public function testCustomerDraftScopeFollowsTheAccountLifetime(): void
    {
        // 建立顧客帳號並走真實登入，讓草稿範圍確實取自帳號資料列生命週期。
        $this->fixture();
        $password = 'synthetic-draft-password';
        DB::table('users')
            ->whereIn('id', [4, 5])
            ->update([
                'password' => Hash::make($password), 'created_at' => '2026-12-05 00:00:00+00',
            ]);
        $credentials = ['email' => 'customer1@example.test', 'password' => $password];
        $scope = $this
            ->postJson('/api/login', $credentials)
            ->assertOk()
            ->json('user.draftScope');
        self::assertIsString($scope);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $scope);
        $this
            ->getJson('/api/session')
            ->assertOk()
            ->assertJsonPath('user.draftScope', $scope);
        $this
            ->postJson('/api/login', $credentials)
            ->assertOk()
            ->assertJsonPath('user.draftScope', $scope);

        // 即使建立時間相同，不同顧客仍須分離；重用同一識別但建立時間不同也要換範圍。
        $other = $this
            ->postJson('/api/login', [
                'email' => 'customer2@example.test', 'password' => $password,
            ])
            ->assertOk()
            ->json('user.draftScope');
        self::assertNotSame($scope, $other);
        DB::table('users')
            ->where('id', 4)
            ->update(['created_at' => '2026-12-05 00:01:00+00']);
        $renewed = $this
            ->postJson('/api/login', $credentials)
            ->assertOk()
            ->json('user.draftScope');
        self::assertIsString($renewed);
        self::assertNotSame($scope, $renewed);
    }

    // 合成資料只供隔離測試；顧客無門市角色，兩店庫存刻意不同以辨識誤用。
    private function fixture(): void
    {
        DB::table('stores')->insert([['id' => 1, 'name' => '台北門市'], ['id' => 2, 'name' => '台中門市']]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => '總部', 'email' => 'hq@example.test', 'role' => 'headquarters',
                'store_id' => null, 'password' => 'unused'],
            ['id' => 2, 'name' => '店員', 'email' => 'staff@example.test', 'role' => 'staff',
                'store_id' => 1, 'password' => 'unused'],
            ['id' => 4, 'name' => '顧客一', 'email' => 'customer1@example.test', 'role' => 'customer',
                'store_id' => null, 'password' => 'unused'],
            ['id' => 5, 'name' => '顧客二', 'email' => 'customer2@example.test', 'role' => 'customer',
                'store_id' => null, 'password' => 'unused'],
        ]);
        // 商品單價及兩店可售量刻意不同，讓錯誤計價或跨店讀取容易辨識。
        DB::table('products')->insert([
            ['id' => 1, 'name' => '濾掛咖啡', 'price' => 45], ['id' => 2, 'name' => '餅乾', 'price' => 60],
        ]);
        DB::table('store_inventory')->insert([
            ['store_id' => 1, 'product_id' => 1, 'on_hand' => 12],
            ['store_id' => 1, 'product_id' => 2, 'on_hand' => 1],
            ['store_id' => 2, 'product_id' => 1, 'on_hand' => 4],
        ]);
    }

    // 所有訂單都經既有公開入口建立，不直接插入訂單狀態。
    private function draft(string $key): array
    {
        return ['operationKey' => $key, 'items' => [['productId' => 1, 'quantity' => 2]],
            'recipient' => ['name' => '合成顧客', 'address' => '測試市示範路一號']];
    }

    // 使用真實 guard 與有效期限，保留其餘 API 授權與驗證。
    private function authenticate(int $id): void
    {
        $this->actingAs(User::query()->findOrFail($id))
            ->withSession(['authenticated_at' => time(), 'last_activity_at' => time()]);
    }
}
