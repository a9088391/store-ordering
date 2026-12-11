<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EcpayPaymentTest extends TestCase
{
    private ?string $queryBody = null;
    private int $queryStatus = 200;
    private bool $queryTimeout = false;
    private ?\Closure $beforeQueryResponse = null;

    // 顧客由公開 API 取得同一份簽章表單，回應遺失後重送也不產生第二筆付款。
    public function testCheckoutPersistsOneStageFormAndKeepsMockRecoverySeparate(): void
    {
        // 先建立本人訂單並封鎖真實外呼，取得首次持久化表單供後續重送比對。
        $id = $this->order();
        Http::preventStrayRequests();
        $first = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.payment.provider', 'ecpay')
            ->assertJsonPath('checkout.environment', 'stage')
            ->assertJsonPath('checkout.fields.ChoosePayment', 'Credit')
            ->assertJsonPath('checkout.fields.EncryptType', '1')
            ->json();
        $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->assertExactJson($first);
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9]{20}$/', $first['checkout']['fields']['MerchantTradeNo']);
        $this->assertSame("http://localhost/?order=$id", $first['checkout']['fields']['ClientBackURL']);
        $this->assertSame(0, $this->artisan('store-ordering:recover-payments'));
        Http::assertNothingSent();
        $this->postJson("/api/orders/$id/cancel")->assertConflict();
        $this->assertDatabaseCount('payment_intents', 1);
        $this->assertDatabaseCount('shipments', 0);
    }

    // 可信查單才完成付款，重查與重送終局不重複扣貨、歷程或建立出貨。
    public function testTrustedQuerySettlesStockAndShipmentOnce(): void
    {
        // 由本人原單取得 Stage 表單識別，只以合成可信查單完成付款。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '1');
        $paid = $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.shipment.status', 'pending')
            ->assertJsonCount(3, 'data.history')
            ->assertJsonCount(3, 'data.stockLedger')
            ->json();
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertExactJson($paid);
        $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->assertJsonPath('checkout', null);
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 10]);
        $this->assertDatabaseCount('shipments', 1);
        Http::assertSentCount(2);
    }

    // 公開通知沒有 session；有效通知只觸發綁定查單，重送只產生一次終局。
    public function testNotificationRequiresTrustedMatchingQueryAndRejectsSimulation(): void
    {
        // 先取得原交易及合成可信回應，以相同通知比較模擬連通與實際結算流程。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '1');
        $body = $this->notification($checkout, ['SimulatePaid' => '1']);
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        Http::assertNothingSent();
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');

        // 真實成功通知遇到同交易尚未付款時保留未知，要求供應商重送而不提前 ACK。
        $pending = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json();
        $this->fakeQuery($checkout, '0');
        $body = $this->notification($checkout);
        $this
            ->notify($body)
            ->assertStatus(503)
            ->assertContent('0|RETRY');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertExactJson($pending);
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $this->assertDatabaseCount('shipments', 0);
        $this->fakeQuery($checkout, '1');
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.shipment.status', 'pending')
            ->assertJsonCount(3, 'data.history');
        $this->assertDatabaseCount('shipments', 1);
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 10]);
    }

    // 查單前必須存在原付款；各種未知結果和晚到的 pending 都保留原終局與庫存。
    public function testUnknownAndExplicitFailurePreserveReservationUntilTrustedTerminal(): void
    {
        // 先確認未建立付款不能查單，再沿原表單逐一替換未知或不可信的結果。
        $id = $this->order();
        Http::preventStrayRequests();
        $this->postJson("/api/orders/$id/ecpay/query")->assertConflict();
        $this->assertDatabaseCount('payment_intents', 0);
        Http::assertNothingSent();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        foreach (
            [
                ['TradeStatus' => '0'], ['TradeStatus' => '9'], ['MerchantID' => '999'],
                ['MerchantTradeNo' => 'DifferentTrade000001'], ['TradeAmt' => '91'], ['TradeNo' => ''],
            ] as $changes
        ) {
            $this->fakeQuery($checkout, '1', $changes);
            $this
                ->postJson("/api/orders/$id/ecpay/query")
                ->assertOk()
                ->assertJsonPath('data.status', 'processing');
            $this->assertDatabaseCount('shipments', 0);
            $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        }
        $this->fakeQuery($checkout, '10200095');
        $failed = $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.shipment', null)
            ->assertJsonCount(3, 'data.history')
            ->assertJsonCount(2, 'data.stockLedger')
            ->json();
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertExactJson($failed);
        $this->fakeQuery($checkout, '1');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.anomalies.1.reason', 'terminal_conflict');
        $this->assertDatabaseCount('shipments', 0);
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        $this->fakeQuery($checkout, '0');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');
    }

    // 供應商不回應、HTTP 錯誤、錯 MAC 或歧義資料都不能推定付款失敗。
    public function testTransportAndMalformedResponsesKeepOriginalPayment(): void
    {
        // 保存合法查單本文，再改變傳輸狀態或原始位元組，避免更換原交易識別。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '1');
        $validBody = $this->queryBody;
        foreach (
            ['unbound-not-found', $validBody . '&TradeStatus=10200095',
            str_replace('CheckMacValue=', 'CheckMacValue=BAD', $validBody)] as $body
        ) {
            $this->queryBody = $body;
            $this
                ->postJson("/api/orders/$id/ecpay/query")
                ->assertOk()
                ->assertJsonPath('data.status', 'processing');
        }
        $transportFailures = [404 => 'payment_not_found', 503 => 'service_unavailable', 302 => 'service_unavailable'];
        foreach ($transportFailures as $status => $reason) {
            $this->queryStatus = $status;
            $this
                ->postJson("/api/orders/$id/ecpay/query")
                ->assertOk()
                ->assertJsonPath('data.status', 'processing')
                ->assertJsonPath('data.payment.pendingReason', $reason);
        }
        $this->queryStatus = 200;
        $this->queryTimeout = true;
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.payment.pendingReason', 'service_unavailable');
        $this->assertDatabaseCount('payment_anomalies', 1);
        $this->assertDatabaseCount('shipments', 0);
        $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->assertJsonPath('checkout.fields', $checkout);
    }

    // 無效或歧義 callback 在驗簽及綁定前拒絕，不外呼也不改訂單。
    public function testInvalidNotificationNeverQueriesOrChangesBusinessState(): void
    {
        // 建立原表單但禁止外呼，讓非法通知是否越過驗證邊界可被直接辨識。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        Http::preventStrayRequests();
        $body = $this->notification($checkout);
        foreach (
            [
                $body . '&TradeAmt=90',
                $this->notification($checkout, ['tradeamt' => '90']),
                $body . '&TradeAmt%5B%5D=90',
                $body . '&Trade.Amt=90', $body . '&TradeAmt=%zz',
                str_replace('CheckMacValue=', 'CheckMacValue=BAD', $body),
                $this->notification($checkout, ['MerchantID' => '999']),
                $this->notification($checkout, ['MerchantTradeNo' => 'UnknownTrade00000001']),
            ] as $invalid
        ) {
            $this
                ->notify($invalid)
                ->assertStatus(400)
                ->assertContent('0|INVALID');
        }
        Http::assertNothingSent();
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonCount(0, 'data.anomalies');
        $this->assertDatabaseCount('shipments', 0);
    }

    // 已驗簽且定位原意圖的錯金額及既有交易編號衝突，拒絕前各留一筆有界稽核。
    public function testBoundNotificationMismatchesAreAuditedWithoutQueryOrSettlement(): void
    {
        // 先由可信 pending 查單固定供應商序號，保存原詳情及外呼數作為拒絕基準。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '0');
        $this->postJson("/api/orders/$id/ecpay/query")->assertOk();
        $before = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json('data');
        $sent = Http::recorded()->count();

        // 已知原單才可歸屬異常；重送不能增加紀錄，也不能改變待確認原因或保留。
        foreach (
            ['amount_mismatch' => ['TradeAmt' => '91'],
            'payment_id_mismatch' => ['TradeNo' => 'anotherProviderTrade']] as $reason => $changes
        ) {
            $body = $this->notification($checkout, $changes);
            $this
                ->notify($body)
                ->assertStatus(400)
                ->assertContent('0|INVALID');
            $this
                ->notify($body)
                ->assertStatus(400)
                ->assertContent('0|INVALID');
            $this->assertDatabaseCount('shipments', 0);
            $this->assertDatabaseHas('payment_anomalies', ['order_id' => $id, 'reason' => $reason]);
        }
        $after = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->json('data');
        unset($before['anomalies'], $after['anomalies']);
        $this->assertSame($before, $after);
        $this->assertDatabaseCount('payment_anomalies', 2);
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        Http::assertSentCount($sent);
    }

    // Stage 必須明確啟用；URL 的單一 query 或 fragment 也不符合獨立回呼契約。
    public function testConfigurationAndOwnershipFailBeforeCreatingAnIntent(): void
    {
        // 保留尚未發起付款的本人單，逐一核對設定及所有權拒絕先於持久化意圖。
        $id = $this->order();
        foreach (
            [
                'https://callback.example.test/api/ecpay/notifications?x=1',
                'https://callback.example.test/api/ecpay/notifications#fragment',
                'http://callback.example.test/api/ecpay/notifications',
                'https://callback.example.test/api/Ecpay/notifications',
            ] as $url
        ) {
            config(['services.ecpay.return_url' => $url]);
            $this->postJson("/api/orders/$id/ecpay/checkout")->assertStatus(503);
        }
        config(['services.ecpay.return_url' => 'https://callback.example.test/api/ecpay/notifications']);
        $this->authenticate(5);
        $this->postJson("/api/orders/$id/ecpay/checkout")->assertNotFound();
        $this->postJson("/api/orders/$id/ecpay/query")->assertNotFound();
        $this->authenticate(4);
        config(['services.ecpay.enabled' => false]);
        $this->postJson("/api/orders/$id/ecpay/checkout")->assertStatus(503);
        $this->assertDatabaseCount('payment_intents', 0);
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_payment');
    }

    // 先綁定的綠界交易不可被替換；paid 的相反失敗與晚到 pending 都不能反轉終局。
    public function testProviderBindingAndPaidTerminalCannotBeReplaced(): void
    {
        // 先用可信 pending 綁定原供應商交易，再測試替換序號及晚到終局的拒絕。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '0');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $this->fakeQuery($checkout, '1', ['TradeNo' => 'otherProviderTrade']);
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $this->fakeQuery($checkout, '1');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
        $this->fakeQuery($checkout, '10200095');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
        $this->fakeQuery($checkout, '0');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 10]);
        $this->assertDatabaseCount('shipments', 1);
        $this->assertDatabaseCount('order_history', 3);
        $this->assertDatabaseCount('payment_anomalies', 2);
    }

    // 顯式拒絕通知須和可信失敗相符；成功通知不能套用 failed，錯 MAC 查單也不能結案。
    public function testCallbackFailureRequiresMatchingTrustedTerminal(): void
    {
        // 先建立原付款並提供可信失敗，確認通知聲稱成功時仍不能誤套用。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '10200095');
        $this
            ->notify($this
            ->notification($checkout))
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $this->queryBody = str_replace('CheckMacValue=', 'CheckMacValue=BAD', $this->queryBody);
        $body = $this->notification($checkout, ['RtnCode' => '10100254']);
        $this
            ->notify($body)
            ->assertStatus(503)
            ->assertContent('0|RETRY');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $this->fakeQuery($checkout, '10200095');
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.shipment', null)
            ->assertJsonCount(3, 'data.history');
        $this->assertDatabaseCount('shipments', 0);
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
    }

    // 正常通知可省略 SimulatePaid，可信查單仍是唯一付款依據。
    public function testNormalNotificationWithoutSimulationFieldStillRequiresQuery(): void
    {
        // 以原交易產生省略 SimulatePaid 的正常通知，仍要求走可信查單後才結算。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '1');
        $this
            ->notify($this->notification($checkout, ['SimulatePaid' => null]))
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
        Http::assertSentCount(1);
    }

    // 已綁別單的供應商交易是無效觀察，不能讓唯一約束變成 500 或部分扣貨。
    public function testProviderTradeNumberBoundToAnotherOrderHasNoBusinessEffects(): void
    {
        // 先讓原單綁定供應商序號，再建立另一原單觀察相同序號的衝突處理。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '0');
        $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $other = $this
            ->postJson('/api/orders', [
                'operationKey' => 'stage-other', 'items' => [['productId' => 1, 'quantity' => 2]],
                'recipient' => ['name' => '合成收件人', 'address' => '測試地址'],
            ])
            ->assertCreated()
            ->json('data.id');
        $otherCheckout = $this
            ->postJson("/api/orders/$other/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->assertNotSame($checkout['MerchantTradeNo'], $otherCheckout['MerchantTradeNo']);
        $this->fakeQuery($otherCheckout, '1');
        $this
            ->postJson("/api/orders/$other/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.payment.pendingReason', 'invalid_response');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        $this->assertDatabaseCount('shipments', 0);
        $this->assertDatabaseCount('stock_ledger', 2);
    }

    // 成功通知查單期間若人工查詢先完成付款，晚到的 pending 應 ACK 且不補寫衝突或改終局。
    public function testLatePendingCallbackRechecksTerminalAfterProviderQuery(): void
    {
        // 保存原交易的 pending 本文，準備在回呼外呼期間插入公開人工查單。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '0');
        $pendingBody = $this->queryBody;

        // 在 callback 已讀意圖且尚未套用查單的外呼邊界，讓公開人工查單先提交 paid。
        $this->beforeQueryResponse = function () use ($id, $checkout, $pendingBody): void {
            $this->fakeQuery($checkout, '1');
            $this
                ->postJson("/api/orders/$id/ecpay/query")
                ->assertOk()
                ->assertJsonPath('data.status', 'paid');
            $this->queryBody = $pendingBody;
        };
        $this
            ->notify($this
            ->notification($checkout))
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.shipment.status', 'pending')
            ->assertJsonCount(0, 'data.anomalies');
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 10]);
        $this->assertDatabaseCount('order_history', 3);
        $this->assertDatabaseCount('shipments', 1);
    }

    // 回呼外呼期間若可信人工查詢先綁定另一供應商序號，鎖內重核必須拒絕而不能沿舊快照結案。
    public function testCallbackBindingIsRecheckedAfterProviderQuery(): void
    {
        // 保存原回呼將取得的可信結果，準備在交付前先由人工查單建立不同綁定。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '1');
        $callbackResult = $this->queryBody;

        // 受控交錯透過真正人工查單綁定另一序號，之後才交付 callback 原先的可信查單。
        $this->beforeQueryResponse = function () use ($id, $checkout, $callbackResult): void {
            $this->fakeQuery($checkout, '0', ['TradeNo' => 'anotherProviderTrade']);
            $this
                ->postJson("/api/orders/$id/ecpay/query")
                ->assertOk()
                ->assertJsonPath('data.status', 'processing');
            $this->queryBody = $callbackResult;
        };
        $this
            ->notify($this
            ->notification($checkout))
            ->assertStatus(400)
            ->assertContent('0|INVALID');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.anomalies.0.reason', 'payment_id_mismatch');
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        $this->assertDatabaseCount('stock_ledger', 1);
        $this->assertDatabaseCount('shipments', 0);
    }

    // 尚未綁定時，通知和查單供應商序號不同仍是原有錯綁定，不能被成功/pending 重試特例放行。
    public function testDifferentProviderPendingResultDoesNotEnterSuccessRetryBranch(): void
    {
        // 以原表單產生不同供應商序號的 pending 查單，隔離成功通知重試特例的條件。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '0', ['TradeNo' => 'anotherProviderTrade']);
        $this
            ->notify($this
            ->notification($checkout))
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.anomalies.0.reason', 'callback_mismatch');
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        $this->assertDatabaseCount('shipments', 0);
    }

    // 已失敗單收到成功通知但可信查單仍為 pending 時，保留終局並去重記錄既有不一致。
    public function testFailedOrderPendingSuccessCallbackRetainsMismatchAudit(): void
    {
        // 先透過可信查單形成 failed 終局，保存詳情後再送出相反的成功通知。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '10200095');
        $before = $this
            ->postJson("/api/orders/$id/ecpay/query")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->json('data');

        // 成功通知不能略過 failed 的異常處理，重送也不能再釋放或新增同原因。
        $this->fakeQuery($checkout, '0');
        $body = $this->notification($checkout);
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $after = $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.anomalies.0.reason', 'callback_mismatch')
            ->json('data');
        unset($before['anomalies'], $after['anomalies']);
        $this->assertSame($before, $after);
        $this->assertDatabaseCount('payment_anomalies', 1);
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        $this->assertDatabaseCount('shipments', 0);
    }

    // 回呼外呼期間若另一人工查詢已結算 failed，鎖內重核仍須沿原有不一致稽核處理。
    public function testLatePendingCallbackAuditsFailureCommittedDuringQuery(): void
    {
        // 保存原交易的 pending 回應，準備在回呼等待時先提交可信 failed 終局。
        $id = $this->order();
        $checkout = $this
            ->postJson("/api/orders/$id/ecpay/checkout")
            ->assertOk()
            ->json('checkout.fields');
        $this->fakeQuery($checkout, '0');
        $pendingBody = $this->queryBody;

        // 以公開人工查詢先提交可信失敗，讓 callback 的 pending 在終局之後才回來。
        $this->beforeQueryResponse = function () use ($id, $checkout, $pendingBody): void {
            $this->fakeQuery($checkout, '10200095');
            $this
                ->postJson("/api/orders/$id/ecpay/query")
                ->assertOk()
                ->assertJsonPath('data.status', 'failed');
            $this->queryBody = $pendingBody;
        };
        $body = $this->notification($checkout);
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->notify($body)
            ->assertOk()
            ->assertContent('1|OK');
        $this
            ->getJson("/api/orders/$id")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.shipment', null)
            ->assertJsonPath('data.anomalies.0.reason', 'callback_mismatch')
            ->assertJsonCount(3, 'data.history')
            ->assertJsonCount(2, 'data.stockLedger');
        $this->assertDatabaseCount('payment_anomalies', 1);
        $this->assertDatabaseHas('store_inventory', ['product_id' => 1, 'on_hand' => 12]);
        $this->assertDatabaseCount('shipments', 0);
    }

    // 所有 callback 都以原始 form bytes 呼叫，以涵蓋 PHP 會正規化掉的歧義欄位。
    private function notify(string $body): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/api/ecpay/notifications', server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], content: $body);
    }

    // 固定正確綁定的合成通知；非預期欄位也必須一起簽章。
    private function notification(array $checkout, array $changes = []): string
    {
        $fields = array_replace([
            'MerchantID' => '3002607', 'MerchantTradeNo' => $checkout['MerchantTradeNo'],
            'TradeNo' => '26000000000000000001', 'TradeAmt' => '90', 'RtnCode' => '1', 'SimulatePaid' => '0',
        ], $changes);
        // 省略值為 null 的通知欄位，用來覆蓋供應商合法未傳欄位的情況。
        $fields = array_filter($fields, static fn ($value): bool => $value !== null);
        $fields['CheckMacValue'] = \App\Payments\EcpayProtocol::mac($fields, 'synthetic-key', 'synthetic-iv');

        return http_build_query($fields);
    }

    // 固定回應欄位取自官方查單契約；合成簽章不作為演算法正確性的獨立證據。
    private function fakeQuery(array $checkout, string $status, array $changes = []): void
    {
        $fields = array_replace([
            'MerchantID' => '3002607', 'MerchantTradeNo' => $checkout['MerchantTradeNo'],
            'TradeNo' => '26000000000000000001', 'TradeAmt' => '90', 'TradeStatus' => $status,
        ], $changes);
        $fields['CheckMacValue'] = \App\Payments\EcpayProtocol::mac($fields, 'synthetic-key', 'synthetic-iv');
        if ($this->queryBody === null) {
            // 只註冊一個可更新回應的 stub，避免先前 fake 遮蔽後續狀態。
            Http::fake([\App\Payments\EcpayProtocol::QUERY_URL => function ($request, array $options) {
                // 直接檢查真正外呼邊界：只有測試 fixture 的外層交易，沒有業務交易跨過網路。
                $this->assertSame(1, DB::transactionLevel());
                $this->assertSame(false, $options['allow_redirects']);
                $this->assertSame(true, $options['verify']);
                $this->assertSame(3, $options['timeout']);
                $this->assertSame('POST', $request->method());
                $this->assertSame('application/x-www-form-urlencoded', $request->header('Content-Type')[0]);
                $this->assertSame('3002607', $request['MerchantID']);
                if ($this->queryTimeout) {
                    throw new \Illuminate\Http\Client\ConnectionException('Synthetic timeout');
                }

                // 可控制的交錯點只用於重現外呼期間另一公開查單已提交終局。
                if ($this->beforeQueryResponse !== null) {
                    $beforeResponse = $this->beforeQueryResponse;
                    $this->beforeQueryResponse = null;
                    $beforeResponse();
                }

                return Http::response($this->queryBody, $this->queryStatus);
            }]);
        }
        // 以本次指定的合成結果更新 stub 本文，原查單綁定及簽章欄位保持可核對。
        $this->queryBody = http_build_query($fields);
    }

    // 固定合成憑證經設定注入，避免把 Stage 共用密鑰存進原始碼或測試輸出。
    private function order(): int
    {
        config(['services.ecpay' => [
            'enabled' => true, 'merchant_id' => '3002607', 'hash_key' => 'synthetic-key',
            'hash_iv' => 'synthetic-iv', 'return_url' => 'https://callback.example.test/api/ecpay/notifications',
        ], 'app.url' => 'http://localhost']);
        // 建立只供隔離交易使用的顧客、出貨點及庫存，不接觸外部 Stage。
        DB::table('stores')->insert(['id' => 1, 'name' => '台北門市']);
        DB::table('users')->insert([
            ['id' => 4, 'name' => '測試顧客', 'email' => 'a@example.test', 'role' => 'customer',
                'store_id' => null, 'password' => 'unused'],
            ['id' => 5, 'name' => '其他顧客', 'email' => 'b@example.test', 'role' => 'customer',
                'store_id' => null, 'password' => 'unused'],
        ]);
        DB::table('products')->insert(['id' => 1, 'name' => '咖啡', 'price' => 45]);
        DB::table('store_inventory')->insert(['store_id' => 1, 'product_id' => 1, 'on_hand' => 12]);
        // 以本人角色經建單入口保存收件快照與保留，回傳後續測試的原訂單。
        $this->authenticate(4);

        return $this
            ->postJson('/api/orders', [
                'operationKey' => 'stage-order', 'items' => [['productId' => 1, 'quantity' => 2]],
                'recipient' => ['name' => '合成收件人', 'address' => '測試地址'],
            ])
            ->assertCreated()
            ->json('data.id');
    }

    // 保留真實 session 期限與角色檢查，只有框架測試預設的 CSRF 例外仍待實際 HTTP 補驗。
    private function authenticate(int $id): void
    {
        $this->actingAs(User::query()->findOrFail($id))
            ->withSession(['authenticated_at' => time(), 'last_activity_at' => time()]);
    }
}
