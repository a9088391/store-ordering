<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

final class User extends Authenticatable
{
    protected $hidden = ['password', 'remember_token'];

    protected $casts = ['id' => 'integer', 'store_id' => 'integer'];

    // 總部可跨店；顧客沒有門市資料權限，不能藉固定出貨點取得店內資料。
    public function restrictStores(Builder $query, string $storeColumn): Builder
    {
        return match ($this->role) {
            'headquarters' => $query,
            'staff' => $query->where($storeColumn, $this->store_id),
            default => $query->whereRaw('FALSE'),
        };
    }

    // 顧客訂單按建立人隔離；店員及總部仍依原門市權限查閱。
    public function restrictOrders(Builder $query): Builder
    {
        return $this->role === 'customer'
            ? $query->where('created_by', $this->id)
            : $this->restrictStores($query, 'store_id');
    }

    // 用同一筆查詢檢查門市存在且可見，讓呼叫端能統一回應跨店與不存在的情況。
    public function canAccessStore(int $storeId): bool
    {
        return $this
            ->restrictStores(DB::table('stores'), 'id')
            ->where('id', $storeId)
            ->exists();
    }
}
