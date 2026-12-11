<?php

declare(strict_types=1);

namespace App\Orders;

use App\Http\Requests\OrderDraft;
use App\Http\Responses\OrderDetailData;
use App\Http\Responses\OrderPaymentData;
use App\Http\Responses\PageData;
use App\Http\Responses\PaymentAnomalyData;
use App\Models\User;
use App\Payments\PaymentData;
use App\Payments\EcpayProtocol;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

final class OrderReservation
{
    private const int MAX_RECOVERY_ATTEMPTS = 3;

    // 開單與庫存讀取在同一門市鎖下處理到期，確保可售量及歷程屬於同一個交易。
    public function inventory(int $storeId, PageData $page): LengthAwarePaginator
    {
        // 取得門市鎖後才取資料庫目前時間，避免排隊前的時間延長有效保留。
        return DB::transaction(function () use ($storeId, $page): LengthAwarePaginator {
            $this->lockStore($storeId);
            $this->expireDueOrders($storeId, $this->databaseNow());

            // 繼續依商品識別排序，零庫存商品仍保留在庫存清單。
            return $this
                ->availableInventory($storeId)
                ->join('products', 'products.id', '=', 'store_inventory.product_id')
                ->addSelect('products.id', 'products.name', 'products.price', 'store_inventory.on_hand')
                ->orderBy('products.id')
                ->paginate($page->perPage, page: $page->page);
        });
    }

    /**
     * 依使用者再依門市鎖定，序列化跨店操作鍵及同門市庫存異動。
     *
     * @return array{OrderDetailData, bool}|OrderConflict 回傳詳情及是否為首次建立，或業務衝突。
     */
    public function create(User $actor, OrderDraft $draft): array|OrderConflict
    {
        // 依原始字串產生固定長度的索引鍵，不正規化大小寫、空白或 Unicode。
        $key = hash('sha256', $draft->operationKey);

        // 所有開單請求以使用者、門市的順序取得鎖，其他庫存操作從門市鎖開始。
        return DB::transaction(function () use ($actor, $draft, $key): array|OrderConflict {
            DB::table('users')
                ->where('id', $actor->id)
                ->lock('FOR NO KEY UPDATE')
                ->first(['id']);
            $this->lockStore($draft->storeId);

            // 操作鍵重送以已保存的明細判斷內容，後續商品價格變更不影響辨識。
            $existing = DB::table('orders')
                ->where('created_by', $actor->id)
                ->where('operation_key', $key)
                ->first();
            if ($existing !== null) {
                if ((int) $existing->store_id !== $draft->storeId) {
                    return OrderConflict::OperationKey;
                }

                // 正規化資料庫的數量型別，使重送比較保留 JSON 整數語意。
                $existingItems = DB::table('order_items')
                    ->where('order_id', $existing->id)
                    ->orderBy('product_id')
                    ->pluck('quantity', 'product_id')
                    ->map(static fn (mixed $quantity): int => (int) $quantity)
                    ->all();

                if (
                    $existingItems !== $draft->items
                    || $existing->recipient_name !== $draft->recipientName
                    || $existing->recipient_address !== $draft->recipientAddress
                ) {
                    return OrderConflict::OperationKey;
                }

                // 確認為有效重送後，才鎖住原單並判斷到期，避免異內容請求改變庫存。
                if ($existing->status === 'awaiting_payment') {
                    $existing = $this->lockOrder((int) $existing->id);
                    $this->settleAwaitingOrder($existing, cancelBeforeDeadline: false);
                }

                return [$this->detail($existing), false];
            }

            // 先驗證商品與金額，格式或溢位錯誤不會造成到期等業務變更。
            [$items, $total] = $this->priceItems($draft->items);

            // 先釋放本店已到期的保留，再以同一交易內的可售量判斷整筆是否有貨。
            $now = $this->databaseNow();
            $this->expireDueOrders($draft->storeId, $now);
            $available = $this
                ->availableInventory($draft->storeId)
                ->whereIn('store_inventory.product_id', array_keys($draft->items))
                ->addSelect('store_inventory.product_id')
                ->get()
                ->keyBy('product_id');
            foreach ($draft->items as $productId => $quantity) {
                if ((int) ($available[$productId]->available ?? 0) < $quantity) {
                    return OrderConflict::Stock;
                }
            }

            // 只有整筆有貨才持久化訂單、快照、初始狀態與每筆保留紀錄。
            $createdAt = $this->sqlTime($now);
            $order = [
                'store_id' => $draft->storeId,
                'created_by' => $actor->id,
                'operation_key' => $key,
                'recipient_name' => $draft->recipientName,
                'recipient_address' => $draft->recipientAddress,
                'status' => 'awaiting_payment',
                'total' => $total,
                'created_at' => $createdAt,
                'expires_at' => $this->sqlTime($now->addMinutes(15)),
            ];
            $orderId = DB::table('orders')->insertGetId($order);
            $this->recordReservation($orderId, $items, $createdAt);

            return [$this->detail((object) (['id' => $orderId] + $order)), true];
        });
    }

    // 詳情與歷程在同一個共享列鎖下讀取，避免讀到轉移前的狀態及轉移後的歷程。
    public function show(User $actor, int $orderId): OrderDetailData
    {
        // 取得共享列鎖後才查詢歷程；狀態更新需要與此鎖互斥的列鎖。
        return DB::transaction(function () use ($actor, $orderId): OrderDetailData {
            $row = $actor
                ->restrictOrders(DB::table('orders'))
                ->where('id', $orderId)
                ->sharedLock()
                ->first();
            if ($row === null) {
                abort(404);
            }

            return $this->detail($row);
        });
    }

    // 沿用付款的門市與訂單鎖序，配送只能推進既有已付款出貨且不異動庫存。
    public function advanceShipment(User $actor, int $orderId, bool $deliver): OrderDetailData|OrderConflict
    {
        abort_unless($actor->role === 'headquarters', 403);
        $storeId = $this->authorizedStoreId($actor, $orderId);

        // 詳情共享鎖與所有配送寫入都經訂單鎖協調，避免並發遺失或混讀節點。
        return DB::transaction(function () use ($storeId, $orderId, $deliver): OrderDetailData|OrderConflict {
            $this->lockStore($storeId);
            $order = $this->lockOrder($orderId);
            $shipment = DB::table('shipments')
                ->where('order_id', $orderId)
                ->first();
            if ($order->status !== 'paid' || $shipment === null) {
                return OrderConflict::State;
            }

            // 不可略過出貨；舊出貨重送或終局重送只讀回目前進度，不重寫時間。
            if ($deliver && $shipment->status === 'pending') {
                return OrderConflict::State;
            }
            if (
                (
                    !$deliver
                    && $shipment->status === 'pending'
                )
                || (
                    $deliver
                    && $shipment->status === 'shipped'
                )
            ) {
                DB::table('shipments')
                    ->where('order_id', $orderId)
                    ->update([
                        'status' => $deliver ? 'delivered' : 'shipped',
                        $deliver ? 'delivered_at' : 'shipped_at' => $this->sqlTime($this->databaseNow()),
                    ]);
            }

            return $this->detail($order);
        });
    }

    // 在門市及訂單鎖下取消，逾期先提交整筆釋放再回報衝突。
    public function cancel(User $actor, int $orderId): OrderDetailData|OrderConflict
    {
        $storeId = $this->authorizedStoreId($actor, $orderId);

        // 先等候門市與訂單鎖，再以資料庫時間判斷截止與當前狀態。
        return DB::transaction(function () use ($storeId, $orderId): OrderDetailData|OrderConflict {
            $this->lockStore($storeId);
            $order = $this->lockOrder($orderId);
            $this->settleAwaitingOrder($order, cancelBeforeDeadline: true);

            // 既有取消結果可重送；其他狀態統一回報衝突。
            return $order->status === 'cancelled' ? $this->detail($order) : OrderConflict::State;
        });
    }

    // 鎖內決定是否能發起付款；回傳外呼資料前先提交狀態、歷程及建立待辦。
    public function preparePayment(User $actor, int $orderId, bool $start): PaymentData|OrderDetailData|OrderConflict
    {
        abort_if($actor->role === 'customer', 404);
        $storeId = $this->authorizedStoreId($actor, $orderId);

        // 與取消及到期使用相同鎖序；逾時的發起請求仍須提交整筆到期釋放。
        return DB::transaction(function () use ($storeId, $orderId, $start): PaymentData|OrderDetailData|OrderConflict {
            $this->lockStore($storeId);
            $order = $this->lockOrder($orderId);
            // 顧客結帳不接入舊模擬金流，即使總部或店員代操作也必須拒絕。
            abort_if($order->recipient_name !== null, 404);
            if ($start && $order->status === 'awaiting_payment') {
                $now = $this->databaseNow();
                $this->settleAwaitingOrder($order, cancelBeforeDeadline: false, now: $now);
                if ($order->status === 'awaiting_payment') {
                    $this->recordPaymentIntent($order, $now);
                }
            }

            // 未曾發起的訂單不能查詢；終局或已確認建立時，重送啟動直接回既有結果。
            if (!in_array($order->status, ['processing', 'paid', 'failed'], true)) {
                return OrderConflict::State;
            }
            $intent = DB::table('payment_intents')
                ->where('order_id', $orderId)
                ->firstOrFail();
            if (
                $start
                && (
                    $order->status !== 'processing'
                    || !$intent->create_pending
                )
            ) {
                return $this->detail($order);
            }

            return PaymentData::fromRow($intent, $order->status === 'processing' ? 'pending' : $order->status);
        });
    }

    // 僅本人顧客可取得 Stage 意圖；重送始終恢復原表單，不在查詢時建立交易。
    public function prepareEcpay(User $actor, int $orderId, bool $start): stdClass|OrderConflict
    {
        abort_unless($actor->role === 'customer', 404);
        $storeId = $this->authorizedStoreId($actor, $orderId);

        // 與取消、到期共用門市及訂單鎖；表單快照和 processing 必須一起提交。
        return DB::transaction(function () use ($storeId, $orderId, $start): stdClass|OrderConflict {
            $this->lockStore($storeId);
            $order = $this->lockOrder($orderId);
            abort_if($order->recipient_name === null, 404);
            if ($start && $order->status === 'awaiting_payment') {
                $now = $this->databaseNow();
                $this->settleAwaitingOrder($order, cancelBeforeDeadline: false, now: $now);
                if ($order->status === 'awaiting_payment') {
                    // 隨機 80-bit 識別不依賴資料庫序號，避免 clone 或 reset 重用供應商交易。
                    $fields = [
                        'MerchantID' => config('services.ecpay.merchant_id'),
                        'MerchantTradeNo' => bin2hex(random_bytes(10)),
                        'MerchantTradeDate' => $now->setTimezone('Asia/Taipei')->format('Y/m/d H:i:s'),
                        'PaymentType' => 'aio', 'TotalAmount' => (string) $order->total,
                        'TradeDesc' => 'Stage test order', 'ItemName' => 'Store order',
                        'ReturnURL' => config('services.ecpay.return_url'),
                        'ClientBackURL' => rtrim(config('app.url'), '/') . '/?order=' . $orderId,
                        'ChoosePayment' => 'Credit', 'EncryptType' => '1',
                    ];
                    $fields['CheckMacValue'] = EcpayProtocol::mac(
                        $fields,
                        config('services.ecpay.hash_key'),
                        config('services.ecpay.hash_iv'),
                    );
                    $this->recordPaymentIntent($order, $now, $fields);
                }
            }
            if (!in_array($order->status, ['processing', 'paid', 'failed'], true)) {
                return OrderConflict::State;
            }
            $intent = DB::table('payment_intents')
                ->where('order_id', $orderId)
                ->firstOrFail();
            abort_unless($intent->provider === 'ecpay', 404);

            return $intent;
        });
    }

    // 已驗簽的通知先沿共同鎖序重讀綁定，避免依鎖外的舊資料漏記或錯歸屬異常。
    public function acceptsEcpayNotification(int $orderId, array $notification): bool
    {
        // 只在鎖外讀取不變的門市歸屬，後續依共同鎖序重讀付款及訂單。
        $storeId = DB::table('orders')
            ->where('id', $orderId)
            ->value('store_id');
        abort_if($storeId === null, 404);

        // 在交易內依門市與訂單鎖重核通知，不依賴控制器鎖外讀到的付款快照。
        return DB::transaction(function () use ($storeId, $orderId, $notification): bool {
            $this->lockStore((int) $storeId);
            $this->lockOrder($orderId);
            $intent = DB::table('payment_intents')
                ->where('order_id', $orderId)
                ->firstOrFail();

            return $this->matchesEcpayNotification($intent, $notification);
        });
    }

    // 呼叫端持有門市及訂單鎖；只對特店及原交易皆可歸屬的金額或供應商序號衝突去重稽核。
    private function matchesEcpayNotification(object $intent, array $notification): bool
    {
        $fields = json_decode($intent->checkout_fields ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (
            $intent->provider !== 'ecpay'
            || $notification['MerchantTradeNo'] !== $intent->merchant_trade_no
            || $notification['MerchantID'] !== ($fields['MerchantID'] ?? null)
        ) {
            return false;
        }

        // 不保存供應商原文；固定原因沿用既有詳情契約，且不改待確認狀態。
        $reason = match (true) {
            ($notification['TradeAmt'] ?? '') !== (string) $intent->amount => 'amount_mismatch',
            $intent->provider_trade_no !== null
                && $notification['TradeNo'] !== $intent->provider_trade_no => 'payment_id_mismatch',
            default => null,
        };
        if ($reason !== null) {
            $this->recordEcpayAnomaly((int) $intent->order_id, $reason);
        }

        return $reason === null;
    }

    /**
     * 可信查單完成後才取得業務鎖；通知綁定、終局及重送判斷共用同一次鎖內快照。
     *
     * @return ?bool 通知回應指示：true 稍後重試、false 已接收、null 綁定無效；人工查詢忽略。
     */
    public function applyEcpayObservation(
        int $orderId,
        ?array $observed,
        ?string $reason,
        ?array $notification = null,
    ): ?bool {
        // 只在鎖外讀取不變的門市歸屬，後續依共同鎖序重讀付款及訂單。
        $storeId = DB::table('orders')
            ->where('id', $orderId)
            ->value('store_id');
        abort_if($storeId === null, 404);
        // 鎖內統一重核通知綁定與查單終局，讓人工查詢及回呼交錯仍沿用同一規則。
        return DB::transaction(function () use ($storeId, $orderId, $observed, $reason, $notification): ?bool {
            // 外呼已結束才開啟業務交易，鎖內再次檢查供應商與通知綁定。
            $this->lockStore((int) $storeId);
            $order = $this->lockOrder($orderId);
            $intent = DB::table('payment_intents')
                ->where('order_id', $orderId)
                ->firstOrFail();
            abort_unless($intent->provider === 'ecpay', 404);
            if ($notification !== null && !$this->matchesEcpayNotification($intent, $notification)) {
                return null;
            }

            // 保留原查單是否未知，避免後續綁定不符被誤當成可恢復的連線失敗。
            $queryUnavailable = $observed === null;

            // Stage 固定出貨點共用門市鎖，供應商序號只可首次綁定一單，後續不得替換。
            if ($observed !== null) {
                $fields = json_decode($intent->checkout_fields, true, flags: JSON_THROW_ON_ERROR);
                if (
                    $observed['MerchantID'] !== $fields['MerchantID']
                    || $observed['MerchantTradeNo'] !== $intent->merchant_trade_no
                    || $observed['TradeAmt'] !== (string) $intent->amount
                    || (
                        $intent->provider_trade_no !== null
                        && $observed['TradeNo'] !== $intent->provider_trade_no
                    )
                    || DB::table('payment_intents')
                        ->where('provider_trade_no', $observed['TradeNo'])
                        ->where('order_id', '<>', $orderId)
                        ->exists()
                ) {
                    $observed = null;
                    $reason = 'invalid_response';
                }
            }
            // 同交易成功通知僅讓 processing 重試、paid 接收晚到 pending；failed 仍須記錄不一致。
            if ($observed !== null && $notification !== null) {
                if (
                    ($notification['SimulatePaid'] ?? '0') === '0'
                    && $notification['RtnCode'] === '1'
                    && $notification['TradeNo'] === $observed['TradeNo']
                    && $observed['TradeStatus'] === '0'
                    && in_array($order->status, ['processing', 'paid'], true)
                ) {
                    return $order->status === 'processing';
                }

                // 其他通知仍須和可信結果一致，錯交易或相反結果沿用有界異常處理。
                $expected = match ($notification['RtnCode']) {
                    '1' => '1',
                    '10100248', '10100252', '10100254', '10100251', '10100255', '10100256' => '10200095',
                    default => '0',
                };
                if ($notification['TradeNo'] !== $observed['TradeNo'] || $expected !== $observed['TradeStatus']) {
                    $observed = null;
                    $reason = 'callback_mismatch';
                }
            }
            // 無可信結果時只保留固定異常及待確認原因，不套用終局或異動庫存。
            if ($observed === null) {
                if (in_array($reason, ['invalid_response', 'callback_mismatch'], true)) {
                    $this->recordEcpayAnomaly($orderId, $reason);
                }
                if ($order->status === 'processing') {
                    DB::table('payment_intents')
                        ->where('order_id', $orderId)
                        ->update(['pending_reason' => $reason]);
                }
                return $notification !== null && $queryUnavailable;
            }

            // 共用既有扣貨、釋放及終局規則，Stage 的待出貨也在同一交易建立。
            $status = match ($observed['TradeStatus']) {
                '1' => 'paid', '10200095' => 'failed', default => 'pending',
            };
            if ($order->status !== 'processing' && !in_array($status, ['pending', $order->status], true)) {
                $this->recordEcpayAnomaly($orderId, 'terminal_conflict');
                return false;
            }
            // 確認綁定與終局一致後才保存供應商序號，並共用既有結果套用流程。
            DB::table('payment_intents')
                ->where('order_id', $orderId)
                ->update(['provider_trade_no' => $observed['TradeNo']]);
            $this->applyObservedPayment($order, PaymentData::fromRow($intent, $status), null);

            return false;
        });
    }

    // 呼叫端持有門市及訂單鎖；每單每種固定原因最多一筆，不保存原文或無界通知資料。
    private function recordEcpayAnomaly(int $orderId, string $reason): void
    {
        // 在呼叫端持有的訂單鎖內檢查同原因是否已存在，避免重送擴增稽核。
        $events = DB::table('payment_anomalies')
            ->where('order_id', $orderId)
            ->where('reason', $reason);
        if (!$events->exists()) {
            $events->insert([
                'order_id' => $orderId, 'reason' => $reason,
                'occurred_at' => $this->sqlTime($this->databaseNow()),
            ]);
        }
    }

    /**
     * 每次以獨立 SQL 提交占用額度，再交給呼叫端外呼。程序中斷仍保留已占用的額度。
     *
     * @return iterable<array{PaymentData, int, int}> 依序回傳付款、門市識別及嘗試序號。
     */
    public function claimPaymentRecoveries(): iterable
    {
        // 分批讀取候選，先確認門市歸屬，外呼前不鎖定門市或訂單。
        $candidates = $this
            ->recoverablePaymentIntents()
            ->join('orders', 'orders.id', '=', 'payment_intents.order_id')
            ->select('payment_intents.*', 'orders.store_id')
            ->lazyById(100, 'payment_intents.order_id', 'order_id');

        // 同一 SQL 重查資格並增加計數，將下次可領取時間設為資料庫目前時間加一分鐘。
        foreach ($candidates as $intent) {
            $claimed = $this
                ->recoverablePaymentIntents()
                ->where('order_id', $intent->order_id)
                ->where('recovery_attempts', $intent->recovery_attempts)
                ->update([
                    'recovery_attempts' => DB::raw('recovery_attempts + 1'),
                    'next_recovery_at' => DB::raw("clock_timestamp() + interval '1 minute'"),
                ]);
            if ($claimed === 1) {
                yield [
                    PaymentData::fromRow($intent, 'pending'),
                    (int) $intent->store_id,
                    $intent->recovery_attempts + 1,
                ];
            }
        }
    }

    // 尚未確認建立的付款須有剩餘額度，且已到可領取時間。
    private function recoverablePaymentIntents(): Builder
    {
        return DB::table('payment_intents')
            ->where('provider', 'mock')
            ->where('create_pending', true)
            ->where('recovery_attempts', '<', self::MAX_RECOVERY_ATTEMPTS)
            // 未確認建立且仍有額度時，時間為空表示可立即領取。
            ->where(static function (Builder $query): void {
                $query
                    ->whereNull('next_recovery_at')
                    ->orWhere('next_recovery_at', '<=', DB::raw('clock_timestamp()'));
            });
    }

    // 人工查詢維持門市授權；回傳結果前在同一交易組裝詳情。
    public function applyPaymentObservation(
        User $actor,
        int $orderId,
        ?PaymentData $observed,
        ?string $pendingReason,
    ): OrderDetailData {
        $storeId = $this->authorizedStoreId($actor, $orderId);

        // 外呼已結束，依門市、訂單順序重新取得鎖，讓結果與詳情一致。
        return DB::transaction(function () use ($storeId, $orderId, $observed, $pendingReason): OrderDetailData {
            $this->lockStore($storeId);
            $order = $this->lockOrder($orderId);
            $this->applyObservedPayment($order, $observed, $pendingReason);

            return $this->detail($order);
        });
    }

    // 以背景領取的門市及訂單進行結果套用，共用人工查詢的鎖序與庫存規則。
    public function applyPaymentRecovery(
        int $storeId,
        int $orderId,
        int $attempt,
        ?PaymentData $observed,
        ?string $pendingReason,
    ): void {
        // 僅在外呼完成後開啟交易；背景工作不需載入詳情。
        DB::transaction(function () use ($storeId, $orderId, $attempt, $observed, $pendingReason): void {
            $this->lockStore($storeId);
            $order = $this->lockOrder($orderId);
            $this->applyObservedPayment($order, $observed, $pendingReason, $attempt);
        });
    }

    /**
     * 通知收件交易內，先用付款識別找出可信的訂單，再沿用人工查詢的門市及訂單鎖序。
     *
     * @return array{?int, ?string} 本機訂單識別及不接受通知的原因。
     */
    public function applyPaymentNotification(PaymentData $observed): array
    {
        // 只讀既有綁定，不先鎖付款列，也不因錯誤的訂單識別觸及另一張單。
        $binding = DB::table('payment_intents')
            ->join('orders', 'orders.id', '=', 'payment_intents.order_id')
            ->where('payment_intents.provider', 'mock')
            ->where('payment_intents.payment_id', $observed->paymentId)
            ->first(['orders.id', 'orders.store_id']);
        if ($binding === null) {
            return [null, 'payment_id_mismatch'];
        }

        // 取得既有交易鎖後才判斷終局；錯誤通知不更新待確認原因。
        $orderId = (int) $binding->id;
        $this->lockStore((int) $binding->store_id);
        $anomaly = $this->applyObservedPayment($this->lockOrder($orderId), $observed, null, notification: true);

        return [$orderId, $anomaly];
    }

    // 呼叫端持有門市及訂單鎖；集中檢查綁定與終局，避免重複扣除或釋放。
    private function applyObservedPayment(
        object $order,
        ?PaymentData $observed,
        ?string $pendingReason,
        ?int $recoveryAttempt = null,
        bool $notification = false,
    ): ?string {
        // 核對已保存的不可變付款綁定，遠端回應不能替換訂單或金額。
        $orderId = (int) $order->id;
        $intents = DB::table('payment_intents')->where('order_id', $orderId);
        $intent = $intents->firstOrFail();
        $processing = $order->status === 'processing';
        $anomaly = match (true) {
            $observed === null => $pendingReason === 'invalid_response' ? $pendingReason : null,
            $observed->paymentId !== $intent->payment_id => 'payment_id_mismatch',
            $observed->orderId !== $orderId => 'order_id_mismatch',
            $observed->amount !== (int) $intent->amount => 'amount_mismatch',
            $observed->currency !== $intent->currency => 'currency_mismatch',
            !$processing && !in_array($observed->status, ['pending', $order->status], true) => 'terminal_conflict',
            default => null,
        };

        // 通知由收件交易記錄異常及對應的事件識別；其他觀察保留原本的處理。
        if ($notification && $anomaly !== null) {
            return $anomaly;
        }
        if ($anomaly !== null) {
            DB::table('payment_anomalies')->insert([
                'order_id' => $orderId,
                'reason' => $anomaly,
                'occurred_at' => $this->sqlTime($this->databaseNow()),
            ]);
        }
        if (!$processing) {
            return $anomaly;
        }

        // 背景未知結果只能更新自己仍有效的待辦，避免蓋過已確認建立或較新嘗試。
        if ($observed === null || $anomaly !== null) {
            if ($recoveryAttempt !== null) {
                $intents->where('create_pending', true)->where('recovery_attempts', $recoveryAttempt);
            }
            $intents->update(['pending_reason' => $anomaly !== null ? 'invalid_response' : $pendingReason]);

            return $anomaly;
        }

        // 綁定正確才確認遠端存在並清空下次可領取時間，已用額度仍保留。
        $pending = $observed->status === 'pending';
        $intents->update([
            'create_pending' => false,
            'pending_reason' => $pending ? 'awaiting_result' : null,
            'next_recovery_at' => null,
        ]);

        // 只有終局會改變庫存與訂單狀態。
        if (!$pending) {
            $now = $this->databaseNow();
            if ($observed->status === 'paid') {
                $this->deductStock($order, $now);
                // 顧客 Stage 付款與唯一待出貨紀錄一起提交，mock 門市付款不建立物流。
                if ($intent->provider === 'ecpay') {
                    DB::table('shipments')->insert([
                        'order_id' => $orderId, 'status' => 'pending', 'created_at' => $this->sqlTime($now),
                    ]);
                }
            }
            // 扣貨成功或明確失敗後，以同一交易完成狀態及保留釋放歷程。
            $this->release(DB::table('orders')->where('id', $orderId), $observed->status, $now);
            $order->status = $observed->status;
        }

        return null;
    }

    // 以開單快照綁定唯一付款；mock 建立待辦或 Stage 表單須與 processing 歷程一起提交。
    private function recordPaymentIntent(object $order, CarbonImmutable $now, ?array $fields = null): void
    {
        DB::table('payment_intents')->insert([
            'order_id' => $order->id,
            'payment_id' => (string) Str::uuid(),
            'amount' => $order->total,
            'currency' => 'TWD',
            'create_pending' => $fields === null,
            'pending_reason' => $fields === null ? 'creation_unconfirmed' : 'awaiting_result',
            'provider' => $fields === null ? 'mock' : 'ecpay',
            'merchant_trade_no' => $fields['MerchantTradeNo'] ?? null,
            'checkout_fields' => $fields === null ? null : json_encode($fields, JSON_THROW_ON_ERROR),
        ]);
        // 付款意圖與處理中狀態、歷程共用外層交易，不能留下僅有其一的結果。
        DB::table('orders')
            ->where('id', $order->id)
            ->update(['status' => 'processing']);
        DB::table('order_history')->insert([
            'order_id' => $order->id, 'status' => 'processing', 'occurred_at' => $this->sqlTime($now),
        ]);
        $order->status = 'processing';
    }

    // 先授權並查得不變的門市歸屬，讓寫入端可在訂單鎖之前取得門市鎖。
    private function authorizedStoreId(User $actor, int $orderId): int
    {
        $storeId = $actor
            ->restrictOrders(DB::table('orders'))
            ->where('id', $orderId)
            ->value('store_id');
        if ($storeId === null) {
            abort(404);
        }

        return (int) $storeId;
    }

    // 排程僅找出目前有到期候選單的門市，各店獨立鎖定及提交。
    public function expireDue(): void
    {
        $stores = DB::table('orders')
            ->where('status', 'awaiting_payment')
            ->where('expires_at', '<=', DB::raw('clock_timestamp()'))
            ->distinct()
            ->orderBy('store_id')
            ->pluck('store_id');

        // 候選清單可能過時，取得門市鎖之後重新用資料庫牆鐘判斷。
        foreach ($stores as $storeId) {
            // 每間門市使用自己的交易，已完成的釋放可在下次執行安全重試。
            DB::transaction(function () use ($storeId): void {
                $this->lockStore((int) $storeId);
                $this->expireDueOrders((int) $storeId, $this->databaseNow());
            });
        }
    }

    // 呼叫端已持有門市鎖，再鎖訂單以等候詳情讀取並維持共同鎖序。
    private function lockOrder(int $orderId): object
    {
        $order = DB::table('orders')
            ->where('id', $orderId)
            ->lock('FOR NO KEY UPDATE')
            ->first();
        if ($order === null) {
            abort(404);
        }

        return $order;
    }

    // 取消、重送及付款共用單筆到期流程；期限前只有取消請求可釋放。
    private function settleAwaitingOrder(
        object $order,
        bool $cancelBeforeDeadline,
        ?CarbonImmutable $now = null,
    ): void {
        if ($order->status !== 'awaiting_payment') {
            return;
        }

        // 等到門市及訂單鎖都取得後，才比較資料庫時間與訂單期限。
        $now ??= $this->databaseNow();
        $expired = CarbonImmutable::parse($order->expires_at) <= $now;
        if (!$expired && !$cancelBeforeDeadline) {
            return;
        }

        // 只釋放這一張訂單，交易成功的轉移狀態也用於回應的詳情。
        $status = $expired ? 'expired' : 'cancelled';
        $pending = DB::table('orders')
            ->where('id', $order->id)
            ->where('status', 'awaiting_payment');
        $this->release($pending, $status, $now);
        $order->status = $status;
    }

    // 呼叫端持有門市或訂單鎖，依穩定順序載入快照與歷程。
    private function detail(object $row): OrderDetailData
    {
        $items = DB::table('order_items')
            ->where('order_id', $row->id)
            ->orderBy('product_id')
            ->get(['product_id', 'name', 'quantity', 'unit_price', 'subtotal']);
        $history = DB::table('order_history')
            ->where('order_id', $row->id)
            ->orderBy('id')
            ->get(['status', 'occurred_at']);
        $ledger = DB::table('stock_ledger')
            ->where('order_id', $row->id)
            ->orderBy('id')
            ->get(['product_id', 'quantity', 'type', 'occurred_at']);

        // 由已支出的額度推導耗盡，即使最後一次外呼後未及更新原因也能從詳情讀到。
        $intent = DB::table('payment_intents')
            ->where('order_id', $row->id)
            ->first();
        $payment = $intent === null ? null : new OrderPaymentData(
            $intent->payment_id,
            $row->status === 'processing' ? 'pending' : $row->status,
            $intent->create_pending && $intent->recovery_attempts >= self::MAX_RECOVERY_ATTEMPTS
                ? 'recovery_exhausted'
                : $intent->pending_reason,
            $intent->provider,
            $intent->merchant_trade_no,
        );

        // 只揭露可讀的異常原因及時間，保留既有的發生順序。
        $anomalies = DB::table('payment_anomalies')
            ->where('order_id', $row->id)
            ->orderBy('id')
            ->get(['reason', 'occurred_at'])
            // 對外隱藏原始金流內容，只回傳異常原因及時間。
            ->map(PaymentAnomalyData::fromRow(...))
            ->all();

        // 將同一鎖內讀取的快照及歷程交給 DTO；配送沿用訂單唯一紀錄。
        return OrderDetailData::fromRows(
            $row,
            $items,
            $history,
            $ledger,
            $payment,
            $anomalies,
            DB::table('shipments')
                ->where('order_id', $row->id)
                ->first(),
        );
    }

    // 在門市鎖下以快照一次扣除所有品項，任一庫存缺列或不足都回滾整筆終局。
    private function deductStock(object $order, CarbonImmutable $now): void
    {
        // 只有實際更新的庫存列能產生扣除歷程；訂單的保留稍後隨終局一起釋放。
        $deducted = DB::affectingStatement(
            "WITH deducted AS (
                UPDATE store_inventory AS stock SET on_hand = stock.on_hand - items.quantity
                FROM order_items AS items
                WHERE items.order_id = ? AND stock.store_id = ? AND stock.product_id = items.product_id
                RETURNING items.order_id, items.product_id, items.quantity
            )
            INSERT INTO stock_ledger (order_id, product_id, quantity, type, occurred_at)
            SELECT order_id, product_id, quantity, 'deducted', ? FROM deducted ORDER BY product_id",
            [$order->id, $order->store_id, $this->sqlTime($now)],
        );
        // 比對真正寫入的扣除筆數與整筆快照，缺列時拋錯回滾整次終局。
        $items = DB::table('order_items')
            ->where('order_id', $order->id)
            ->count();
        if ($deducted !== $items) {
            throw new LogicException('Payment stock deduction did not cover every order item.');
        }
    }

    // 保留量以訂單當前狀態為唯一依據，避免另存累計值後不同步。
    private function availableInventory(int $storeId): Builder
    {
        $reserved = DB::table('orders')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.store_id', $storeId)
            ->whereIn('orders.status', ['awaiting_payment', 'processing'])
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM(order_items.quantity) AS quantity');

        // 尚無保留的商品使用零，讓實體庫存等於可售庫存。
        return DB::table('store_inventory')
            ->leftJoinSub($reserved, 'reserved', 'reserved.product_id', '=', 'store_inventory.product_id')
            ->where('store_inventory.store_id', $storeId)
            ->selectRaw('store_inventory.on_hand - COALESCE(reserved.quantity, 0) AS available');
    }

    // 先計算整筆快照與金額，兩種運算都在實際相乘或相加前檢查上限。
    private function priceItems(array $quantities): array
    {
        $products = DB::table('products')
            ->whereIn('id', array_keys($quantities))
            ->get(['id', 'name', 'price'])
            ->keyBy('id');
        if ($products->count() !== count($quantities)) {
            abort(422);
        }

        // 依已驗證的商品排序產生明細，讓保留紀錄也有穩定順序。
        $items = [];
        $total = 0;
        foreach ($quantities as $productId => $quantity) {
            $product = $products[$productId];
            $price = (int) $product->price;
            if ($quantity > intdiv(OrderDraft::MAX_SAFE_INTEGER, $price)) {
                abort(422);
            }
            $subtotal = $price * $quantity;
            if ($subtotal > OrderDraft::MAX_SAFE_INTEGER - $total) {
                abort(422);
            }
            $total += $subtotal;
            $items[] = [
                'product_id' => $productId,
                'name' => $product->name,
                'quantity' => $quantity,
                'unit_price' => $price,
                'subtotal' => $subtotal,
            ];
        }

        return [$items, $total];
    }

    // 同一交易中批次寫入各品項，確保訂單成立時已有完整的保留證據。
    private function recordReservation(int $orderId, array $items, string $createdAt): void
    {
        // 共用同一訂單識別與時間，讓快照、狀態及異動可逐筆對應。
        $snapshots = [];
        $entries = [];
        foreach ($items as $item) {
            $snapshots[] = ['order_id' => $orderId] + $item;
            $entries[] = [
                'order_id' => $orderId,
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'type' => 'reserved',
                'occurred_at' => $createdAt,
            ];
        }
        // 批次寫入快照、初始狀態與保留歷程，交由外層交易確保整單一起成立。
        DB::table('order_items')->insert($snapshots);
        DB::table('order_history')->insert([
            'order_id' => $orderId, 'status' => 'awaiting_payment', 'occurred_at' => $createdAt,
        ]);
        DB::table('stock_ledger')->insert($entries);
    }

    // 共用門市的寫入鎖，讓庫存檢查、狀態改變與其紀錄不會互相交錯。
    private function lockStore(int $storeId): void
    {
        // 不修改門市主鍵，避免阻塞只需取得外鍵參照鎖的操作。
        $store = DB::table('stores')
            ->where('id', $storeId)
            ->lock('FOR NO KEY UPDATE')
            ->first(['id']);
        if ($store === null) {
            abort(404);
        }
    }

    // 取得必要鎖定後才讀取資料庫牆鐘，供狀態轉移記時及包含恰好到期的期限判斷。
    private function databaseNow(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) DB::scalar('SELECT clock_timestamp()'))->utc();
    }

    // 顯式保留微秒及時區，避免查詢綁定將 DateTime 截成整秒。
    private function sqlTime(CarbonImmutable $time): string
    {
        return $time->format('Y-m-d H:i:s.uP');
    }

    // 只釋放已到期且尚未開始付款的訂單，處理中的保留仍有效。
    private function expireDueOrders(int $storeId, CarbonImmutable $now): void
    {
        $due = DB::table('orders')
            ->where('store_id', $storeId)
            ->where('status', 'awaiting_payment')
            ->where('expires_at', '<=', $this->sqlTime($now));
        $this->release($due, 'expired', $now);
    }

    // 依本次實際完成轉移的訂單批次寫入狀態及每一品項的釋放紀錄。
    private function release(Builder $orders, string $status, CarbonImmutable $now): void
    {
        // 共用更新傳回的識別，避免重複釋放或依賴逐筆額外查詢。
        $ids = $orders->select('id')->toSql();
        $occurredAt = $this->sqlTime($now);
        DB::statement(
            "WITH released AS (
                UPDATE orders SET status = ? WHERE id IN ($ids) RETURNING id
            ), history AS (
                INSERT INTO order_history (order_id, status, occurred_at)
                SELECT id, ?, ? FROM released
            )
            INSERT INTO stock_ledger (order_id, product_id, quantity, type, occurred_at)
            SELECT items.order_id, items.product_id, items.quantity, 'released', ?
            FROM order_items AS items JOIN released ON released.id = items.order_id
            ORDER BY items.order_id, items.product_id",
            [$status, ...$orders->getBindings(), $status, $occurredAt, $occurredAt],
        );
    }
}
