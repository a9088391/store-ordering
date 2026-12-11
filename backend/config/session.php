<?php

declare(strict_types=1);

return [
    // 會話持久化至本案資料庫，cookie 採瀏覽器 session 期限而非永久登入。
    'driver' => 'database',
    'table' => 'sessions',
    'lifetime' => 30,
    'expire_on_close' => true,
    'encrypt' => false,
    'lottery' => [2, 100],
    'cookie' => env('SESSION_COOKIE', 'store_ordering_session'),
    'path' => '/',
    'domain' => null,
    // 本案僅綁定 loopback HTTP；cookie 保留 HttpOnly 與 SameSite，公開部署須另核契約。
    'secure' => false,
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,
    // 同一 session 的請求依序讀寫，讓活動時間與登出撤銷有一致的順序。
    'block' => true,
    'block_store' => 'database',
];
