<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Orders\OrderReservation;
use App\Payments\EcpayClient;
use App\Payments\EcpayProtocol;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final readonly class EcpayNotificationController
{
    // 機器入口不使用 session；簽章只授權對已知付款進行可信伺服器查單。
    public function __construct(private OrderReservation $reservations, private EcpayClient $client)
    {
    }

    // 綠界通知必須回純文字，任何非綁定資料不觸發查單或業務異動。
    public function __invoke(Request $request): Response
    {
        // 在解析原始表單前核對設定，再拒絕錯誤媒體型別及歧義通知。
        EcpayProtocol::requireConfigured();
        $type = strtolower(trim(explode(';', $request->header('Content-Type', ''), 2)[0]));
        $fields = $type === 'application/x-www-form-urlencoded' ? EcpayProtocol::parse($request->getContent()) : null;
        if (
            $fields === null
            || !EcpayProtocol::verified($fields)
            || ($fields['MerchantID'] ?? '') !== config('services.ecpay.merchant_id')
            || preg_match('/^[A-Za-z0-9]{20}$/D', $fields['MerchantTradeNo'] ?? '') !== 1
            || preg_match('/^[A-Za-z0-9]{1,20}$/D', $fields['TradeNo'] ?? '') !== 1
            || preg_match('/^[0-9]{1,10}$/D', $fields['RtnCode'] ?? '') !== 1
            || !in_array($fields['SimulatePaid'] ?? '0', ['0', '1'], true)
        ) {
            return $this->reply('0|INVALID', 400);
        }
        // 簽章正確仍只信任既有的本機意圖，不接受通知建立交易或替換金額。
        $intent = DB::table('payment_intents')
            ->where('provider', 'ecpay')
            ->where('merchant_trade_no', $fields['MerchantTradeNo'])
            ->first();
        if (
            $intent === null
            || !$this->reservations->acceptsEcpayNotification((int) $intent->order_id, $fields)
        ) {
            return $this->reply('0|INVALID', 400);
        }

        // 連通性測試不代表付款，不外呼、不綁定供應商交易，也不建立履約資料。
        if (($fields['SimulatePaid'] ?? '0') === '1') {
            return $this->reply('1|OK');
        }
        // 公用 Stage 密鑰可被第三方取得，必須向固定 HTTPS 端點重新查證。
        [$observed, $reason] = $this->client->query($intent);
        $retry = $this->reservations->applyEcpayObservation(
            (int) $intent->order_id,
            $observed,
            $reason,
            $fields,
        );
        // 依鎖內重核結果區分綁定無效、查單未知與可確認接收。
        if ($retry === null) {
            return $this->reply('0|INVALID', 400);
        }
        if ($retry) {
            return $this->reply('0|RETRY', 503);
        }

        return $this->reply('1|OK');
    }

    // 不加 JSON 包裝、空白或 HTML，避免供應商將已接收通知判為失敗重送。
    private function reply(string $body, int $status = 200): Response
    {
        return response($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
