<?php

declare(strict_types=1);

namespace App\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class EcpayClient
{
    // 查詢既有 Stage 交易並核對簽章與原綁定，不從外部傳輸失敗推定付款失敗。
    /** @return array{?array, ?string} 可信查單欄位或固定未知原因，不回傳供應商原文。 */
    public function query(object $intent): array
    {
        // 以原持久化交易識別產生查單欄位及檢查碼，重試不另建付款。
        $fields = [
            'MerchantID' => config('services.ecpay.merchant_id'),
            'MerchantTradeNo' => $intent->merchant_trade_no,
            'TimeStamp' => (string) time(),
        ];
        $fields['CheckMacValue'] = EcpayProtocol::mac(
            $fields,
            config('services.ecpay.hash_key'),
            config('services.ecpay.hash_iv'),
        );

        // 固定 Stage HTTPS 主機、啟用 TLS 驗證且禁用重新導向；外呼不持有業務鎖。
        try {
            $response = Http::asForm()
                ->connectTimeout(3)
                ->timeout(3)
                ->withOptions(['allow_redirects' => false, 'verify' => true])
                ->post(EcpayProtocol::QUERY_URL, $fields);
        } catch (ConnectionException) {
            return [null, 'service_unavailable'];
        }
        if (!$response->successful()) {
            return [null, $response->notFound() ? 'payment_not_found' : 'service_unavailable'];
        }

        // 不把查無或未綁定的失敗字串視為終局；所有終局都必須有完整且已驗簽的回應。
        $observed = EcpayProtocol::parse($response->body());
        if (
            $observed === null
            || !EcpayProtocol::verified($observed)
            || ($observed['MerchantID'] ?? '') !== config('services.ecpay.merchant_id')
            || ($observed['MerchantTradeNo'] ?? '') !== $intent->merchant_trade_no
            || ($observed['TradeAmt'] ?? '') !== (string) $intent->amount
            || preg_match('/^[A-Za-z0-9]{1,20}$/D', $observed['TradeNo'] ?? '') !== 1
            || !in_array($observed['TradeStatus'] ?? '', ['0', '1', '10200095'], true)
            || ($observed['SimulatePaid'] ?? '0') !== '0'
        ) {
            return [null, 'invalid_response'];
        }

        return [$observed, null];
    }
}
