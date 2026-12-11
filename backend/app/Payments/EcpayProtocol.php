<?php

declare(strict_types=1);

namespace App\Payments;

final class EcpayProtocol
{
    public const string CHECKOUT_URL = 'https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5';
    public const string QUERY_URL = 'https://payment-stage.ecpay.com.tw/Cashier/QueryTradeInfo/V5';

    // 依官方 RFC 1866、轉換表及大小寫規則簽章；不使用 JSON 或二次編碼欄位。
    public static function mac(array $fields, string $key, string $iv): string
    {
        // 先排除既有檢查碼並依欄名排序，確保建立與驗證使用同一簽章輸入。
        unset($fields['CheckMacValue']);
        uksort($fields, 'strcasecmp');
        $pairs = [];
        foreach ($fields as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }
        // 先編碼整串再套用官方 .NET 相容替換表，保留空格的加號語意。
        $encoded = strtolower(urlencode('HashKey=' . $key . '&' . implode('&', $pairs) . '&HashIV=' . $iv));
        $normalized = str_replace(
            ['%2d', '%5f', '%2e', '%21', '%2a', '%28', '%29'],
            ['-', '_', '.', '!', '*', '(', ')'],
            $encoded,
        );

        return strtoupper(hash('sha256', $normalized));
    }

    // 在 PHP 表單正規化前解讀原始位元組，拒絕重複、陣列及別名欄位造成驗簽歧義。
    public static function parse(string $body): ?array
    {
        if ($body === '' || strlen($body) > 65536) {
            return null;
        }
        // 欄名以不區分大小寫的集合辨識重複，原值則保留給檢查碼計算。
        $fields = [];
        $seen = [];
        foreach (explode('&', $body) as $pair) {
            if (!str_contains($pair, '=') || preg_match('/%(?![a-fA-F0-9]{2})/', $pair)) {
                return null;
            }
            [$name, $value] = array_map('urldecode', explode('=', $pair, 2));
            if (
                !preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $name)
                || isset($seen[strtolower($name)])
                || str_contains($value, "\0")
                || preg_match('//u', $value) !== 1
            ) {
                return null;
            }
            $seen[strtolower($name)] = true;
            $fields[$name] = $value;
        }

        return $fields;
    }

    // 檢查碼使用固定時間比較；所有已接收欄位都參與計算。
    public static function verified(array $fields): bool
    {
        $mac = $fields['CheckMacValue'] ?? '';

        return preg_match('/^[A-F0-9]{64}$/D', $mac) === 1 && hash_equals(
            self::mac($fields, (string) config('services.ecpay.hash_key'), (string) config('services.ecpay.hash_iv')),
            $mac,
        );
    }

    // Stage 功能須明確啟用且設定完整；回呼不能指向其他 API 或以使用者輸入取代。
    public static function requireConfigured(): void
    {
        // 把回呼網址拆成結構後核對固定機器入口，避免額外網址部分改變目的地。
        $returnUrl = (string) config('services.ecpay.return_url');
        $url = parse_url($returnUrl);
        abort_unless(
            config('services.ecpay.enabled') === true
            && config('services.ecpay.merchant_id') === '3002607'
            && is_string(config('services.ecpay.hash_key'))
            && config('services.ecpay.hash_key') !== ''
            && is_string(config('services.ecpay.hash_iv'))
            && config('services.ecpay.hash_iv') !== ''
            && filter_var($returnUrl, FILTER_VALIDATE_URL) !== false
            && strlen($returnUrl) <= 200
            && is_array($url)
            && ($url['scheme'] ?? '') === 'https'
            && !empty($url['host'])
            && ($url['path'] ?? '') === '/api/ecpay/notifications'
            && !isset($url['query'])
            && !isset($url['fragment'])
            && !isset($url['user'])
            && !isset($url['pass'])
            && !isset($url['port']),
            503,
        );
    }
}
