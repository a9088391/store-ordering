<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// 官方 https://developers.ecpay.com.tw/2902/ 的已公布向量，憑證只從執行者私有檔讀取。
$path = getenv('ECPAY_VECTOR_CREDENTIALS_FILE');
$credentials = $path ? json_decode((string) file_get_contents($path), true) : null;
// 未取得執行者提供的完整憑證時直接失敗，不以缺少向量輸入當成成功。
if (!is_array($credentials) || !isset($credentials['key'], $credentials['iv'])) {
    fwrite(STDERR, "Supply a private official-example credential file via ECPAY_VECTOR_CREDENTIALS_FILE.\n");
    exit(2);
}

// 預期值直接取自官方範例，不由被測實作產生，也不印出憑證或簽章原文。
$fields = [
    'TradeDesc' => '促銷方案', 'PaymentType' => 'aio', 'MerchantTradeDate' => '2023/03/12 15:30:23',
    'MerchantTradeNo' => 'ecpay20230312153023', 'MerchantID' => '3002607',
    'ReturnURL' => 'https://www.ecpay.com.tw/receive.php', 'ItemName' => 'Apple iphone 15',
    'TotalAmount' => '30000', 'ChoosePayment' => 'ALL', 'EncryptType' => '1',
];
$expected = '6C51C9E6888DE861FD62FB1DD17029FC742634498FD813DC43D4243B5685B840';
$actual = App\Payments\EcpayProtocol::mac($fields, $credentials['key'], $credentials['iv']);
// 以獨立公布的預期檢查碼判定結果，失敗不輸出憑證或簽章輸入。
if (!hash_equals($expected, $actual)) {
    fwrite(STDERR, "FAIL official ECPay CheckMacValue example.\n");
    exit(1);
}
fwrite(STDOUT, "PASS official ECPay CheckMacValue example (developers.ecpay.com.tw/2902/).\n");
