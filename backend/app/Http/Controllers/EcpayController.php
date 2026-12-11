<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\OrderDraft;
use App\Orders\OrderConflict;
use App\Orders\OrderReservation;
use App\Payments\EcpayProtocol;
use App\Payments\EcpayClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class EcpayController
{
    // 付款庫存規則留在既有應用邊界，HTTP 控制器只處理會話輸入及回應。
    public function __construct(private OrderReservation $reservations, private EcpayClient $client)
    {
    }

    // 只有明確啟用且本人授權成功，才提交不可變的 Stage 表單。
    public function checkout(Request $request, string $order): JsonResponse
    {
        // 先檢查 Stage 設定與路徑識別，再由應用層在鎖內核對原訂單資格。
        EcpayProtocol::requireConfigured();
        $id = $this->orderId($order);
        $intent = $this->reservations->prepareEcpay($request->user(), $id, true);
        // 狀態不允許時沿用訂單衝突回應，不送出表單或查單請求。
        if ($intent instanceof OrderConflict) {
            return response()->json(['code' => $intent->value, 'message' => $intent->message()], 409);
        }
        // 提交後重讀詳情，若同時收到終局則不再顯示可送出的付款表單。
        $detail = $this->reservations->show($request->user(), $id);
        $data = $detail->jsonSerialize();

        return response()->json(['data' => $detail, 'checkout' => $data['status'] !== 'processing' ? null : [
            'provider' => 'ecpay', 'environment' => 'stage', 'method' => 'POST',
            'action' => EcpayProtocol::CHECKOUT_URL,
            'fields' => json_decode($intent->checkout_fields, true, flags: JSON_THROW_ON_ERROR),
        ]]);
    }

    // 人工查詢只讀取既有意圖；未知結果不重建交易，也不釋放保留庫存。
    public function query(Request $request, string $order): JsonResponse
    {
        // 先檢查 Stage 設定與路徑識別，再由應用層在鎖內核對原訂單資格。
        EcpayProtocol::requireConfigured();
        $id = $this->orderId($order);
        $intent = $this->reservations->prepareEcpay($request->user(), $id, false);
        // 狀態不允許時沿用訂單衝突回應，不送出表單或查單請求。
        if ($intent instanceof OrderConflict) {
            return response()->json(['code' => $intent->value, 'message' => $intent->message()], 409);
        }
        // prepare 已提交並釋放業務鎖，遠端延遲不能阻塞取消以外的庫存操作。
        [$observed, $reason] = $this->client->query($intent);
        $this->reservations->applyEcpayObservation($id, $observed, $reason);

        return response()->json(['data' => $this->reservations->show($request->user(), $id)]);
    }

    // 沿用訂單正安全整數界線，無效識別不觸及資料庫。
    private function orderId(string $order): int
    {
        $id = filter_var($order, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => OrderDraft::MAX_SAFE_INTEGER],
        ]);
        abort_if($id === false, 404);

        return $id;
    }
}
