<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class OrderDraft
{
    public const int MAX_SAFE_INTEGER = 9007199254740991;

    // 保存已驗證的草稿與收件快照，讓計價及重送比較不依賴框架輸入轉型。
    /** @param array<int, int> $items 依商品識別排序的訂購數量，用於比對操作鍵重送。 */
    private function __construct(
        public int $storeId,
        public string $operationKey,
        public array $items,
        public ?string $recipientName,
        public ?string $recipientAddress,
    ) {
    }

    // 依原始 JSON 辨識整數、清單及操作鍵，避免框架的輸入轉型或空白正規化。
    public static function fromRequest(Request $request): self
    {
        $customer = $request->user()->role === 'customer';
        $body = $request->isJson() ? json_decode($request->getContent()) : null;

        // 明列可接受的欄位；客戶端傳入金額或價格一律拒絕。
        if (
            !$body instanceof stdClass
            || count(get_object_vars($body)) !== 3
            || (
                !$customer
                && !self::isPositiveSafeInteger($body->storeId ?? null)
            )
            || (
                $customer
                && (
                    property_exists($body, 'storeId')
                    || !self::validRecipient($body->recipient ?? null)
                )
            )
            || !is_string($body->operationKey ?? null)
            || $body->operationKey === ''
            || !is_array($body->items ?? null)
            || count($body->items) < 1
            || count($body->items) > 100
        ) {
            abort(422);
        }

        // 以商品識別為鍵，在產生可比較的內容前拒絕重複明細。
        $items = [];
        foreach ($body->items as $item) {
            if (
                !$item instanceof stdClass
                || count(get_object_vars($item)) !== 2
                || !self::isPositiveSafeInteger($item->productId ?? null)
                || !self::isPositiveSafeInteger($item->quantity ?? null)
                || isset($items[$item->productId])
            ) {
                abort(422);
            }
            $items[$item->productId] = $item->quantity;
        }
        ksort($items, SORT_NUMERIC);

        // 固定出貨點只由伺服器查得，不賦予顧客任何門市範圍權限。
        $storeId = $customer
            ? DB::table('stores')
                ->where('name', '台北門市')
                ->value('id')
            : $body->storeId;
        abort_if($storeId === null, 404);

        return new self(
            (int) $storeId,
            $body->operationKey,
            $items,
            $customer ? $body->recipient->name : null,
            $customer ? $body->recipient->address : null,
        );
    }

    // 收件快照保留原值作重送比較，拒絕空白、控制字元與超出畫面限制的內容。
    private static function validRecipient(mixed $recipient): bool
    {
        if (!$recipient instanceof stdClass || count(get_object_vars($recipient)) !== 2) {
            return false;
        }

        // 姓名與地址各自套用長度上限，Unicode 字元按字數計算。
        foreach (['name' => 100, 'address' => 500] as $field => $limit) {
            $value = $recipient->$field ?? null;
            if (
                !is_string($value)
                || mb_strlen($value) > $limit
                || preg_match('/\S/u', $value) !== 1
                || preg_match('/[\p{Cc}\p{Cf}]/u', $value) !== 0
            ) {
                return false;
            }
        }

        return true;
    }

    // 只接受能無損傳給 JavaScript 的 JSON 正整數。
    private static function isPositiveSafeInteger(mixed $value): bool
    {
        return is_int($value)
            && $value >= 1
            && $value <= self::MAX_SAFE_INTEGER;
    }
}
