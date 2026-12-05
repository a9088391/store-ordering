<?php

declare(strict_types=1);

namespace App\Http\Responses;

use JsonSerializable;

final readonly class OrderPaymentData implements JsonSerializable
{
    // 維持舊模擬付款契約，只有 Stage 意圖才增加供應商與原交易識別。
    public function __construct(
        public string $id,
        public string $status,
        public ?string $pendingReason,
        private string $provider = 'mock',
        private ?string $merchantTradeNo = null,
    ) {
    }

    // 對外不回傳簽章表單或內部供應商交易序號，原表單只能經本人結帳入口取得。
    public function jsonSerialize(): array
    {
        $data = ['id' => $this->id, 'status' => $this->status, 'pendingReason' => $this->pendingReason];

        return $this->provider === 'mock' ? $data : $data + [
            'provider' => 'ecpay', 'environment' => 'stage', 'merchantTradeNo' => $this->merchantTradeNo,
        ];
    }
}
