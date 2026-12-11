<?php

declare(strict_types=1);

namespace App\Http\Responses;

final readonly class ShipmentData
{
    // 僅公開配送狀態及按節點排序的時間，避免暴露資料表欄位或增加第二份歷程。
    private function __construct(public string $status, public array $history)
    {
    }

    // 每個固定節點最多一筆，既有待出貨時間沿用付款時建立的原始紀錄。
    public static function fromRow(object $shipment): self
    {
        // 按固定節點順序收集已有時間，不推測尚未發生的出貨或送達。
        $history = [];
        $timestamps = ['pending' => 'created_at', 'shipped' => 'shipped_at', 'delivered' => 'delivered_at'];
        foreach ($timestamps as $status => $field) {
            if ($shipment->$field !== null) {
                $history[] = ['status' => $status, 'occurredAt' => OrderData::isoDate($shipment->$field)];
            }
        }

        return new self($shipment->status, $history);
    }
}
