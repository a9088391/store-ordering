<?php

declare(strict_types=1);

namespace App\Http\Responses;

use JsonSerializable;

final readonly class SessionUserData implements JsonSerializable
{
    // 只公開前端識別身分及門市範圍所需的使用者欄位。
    public function __construct(
        public int $id,
        public string $name,
        public string $role,
        public ?int $storeId,
        private ?string $draftScope = null,
    ) {
    }

    // 草稿識別僅供顧客恢復流程，舊門市角色維持原有 JSON 欄位集合。
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'role' => $this->role, 'storeId' => $this->storeId,
        ] + ($this->draftScope === null ? [] : ['draftScope' => $this->draftScope]);
    }
}
