-- 同一份查詢讀取測前基準及測後狀態；子查詢保留順序與重複列，便於逐張檢查異動。
-- 保留 cutoff 後或非歷史種子的訂單，供負載新增資料逐張核對。
WITH recent AS MATERIALIZED (
    SELECT * FROM orders WHERE id > :cutoff OR operation_key NOT LIKE 'perf-history-%'
)
SELECT json_build_object(
    -- 歷史樣本以筆數、最大 ID 與排序後摘要一起檢查，避免只比較總數漏掉內容異動。
    'history', (
        SELECT json_build_array(count(*), max(id),
            md5(string_agg(row_to_json(orders)::text, E'\n' ORDER BY id)))
        FROM orders WHERE operation_key LIKE 'perf-history-%' AND id <= :cutoff
    ),
    -- 各店各品項的實存量由 Python 對照原始基準與預期已付款數。
    'inventory', (SELECT json_agg(stock ORDER BY store_id, product_id) FROM store_inventory AS stock),
    -- 新訂單連同商品快照、狀態歷程及庫存台帳讀回，保留原排序供逐鏈核對。
    'orders', COALESCE((
        SELECT json_agg(json_build_object(
            'id', recent.id,
            'store', recent.store_id,
            'actor', recent.created_by,
            'operation_key', recent.operation_key,
            'status', recent.status,
            'total', recent.total,
            'expiry_seconds', extract(epoch FROM recent.expires_at - recent.created_at)::int,
            -- 商品快照按品項排序，不以目前商品資料覆蓋原單名稱、價格及數量。
            'items', (SELECT json_agg(json_build_array(product_id, name, quantity, unit_price, subtotal)
                ORDER BY product_id) FROM order_items WHERE order_id = recent.id),
            -- 狀態與台帳各依寫入識別排序，保留重複列供 Python 檢查是否多生效一次。
            'history', (SELECT json_agg(status ORDER BY id) FROM order_history WHERE order_id = recent.id),
            'ledger', (SELECT json_agg(json_build_array(product_id, quantity, type) ORDER BY id)
                FROM stock_ledger WHERE order_id = recent.id)
        ) ORDER BY recent.id) FROM recent
    ), '[]'),
    -- 付款意圖與通知收據分開保存，讓兩端交易綁定及事件雜湊可交叉核對。
    'intents', COALESCE((SELECT json_agg(intent ORDER BY order_id) FROM payment_intents AS intent), '[]'),
    'receipts', COALESCE((SELECT json_agg(receipt ORDER BY event_id) FROM payment_notification_receipts AS receipt), '[]'),
    -- 異常與尚未終局訂單也必須回傳，不能僅由已完成資料推論沒有未解決工作。
    'anomalies', COALESCE((SELECT json_agg(anomaly ORDER BY id) FROM payment_anomalies AS anomaly), '[]'),
    'active_orders', (SELECT count(*) FROM orders WHERE status IN ('awaiting_payment', 'processing'))
);
