<?php
declare(strict_types=1);
/**
 * EIS - ETL inkremental: db_neo_apparel + db_neo_apparel_kms  ->  db_neo_apparel_eis.
 *
 * Aturan:
 *  - Satu arah: sumber hanya dibaca. Database sumber dan EIS harus berada di server MySQL yang sama
 *    (SQL lintas database memakai {SRC} dan {KMS} sesuai config).
 *  - Idempoten: dimensi di-upsert; fakta di-upsert per kunci sumber, atau jendela hari dimuat ulang.
 *  - Setiap job tercatat di eis_etl_runs; watermark disimpan di eis_etl_jobs.watermark_value.
 *  - Zona waktu sesi = zona waktu aplikasi (lihat neo_connect), sehingga date_key sama dengan MIS.
 *
 * Pemakaian: eis_etl_run($eis, ['full' => false, 'trigger' => 'cron', 'only' => ['FACT_ORDERS']]);
 * Setara standalone penuh (tanpa PHP): sql/14_etl_eis_full_load.sql.
 */
require_once __DIR__ . '/eis_functions.php';

/** Hari ke belakang yang selalu dimuat ulang (perubahan status pesanan, retur, dst.). */
const EIS_RELOAD_DAYS = 3;
/** Hari ke belakang untuk fakta harian yang direkonstruksi (stok, OAS, KMS). */
const EIS_DAILY_WINDOW = 7;

/* ----------------------------------------------------------- pembantu */

function eis_etl_exec(PDO $eis, string $sql): int
{
    return (int)$eis->exec(eis_sql($sql));
}

/** "INSERT ... ON DUPLICATE KEY UPDATE" untuk semua kolom kecuali kunci. */
function eis_etl_upsert_tail(array $cols, array $keys): string
{
    $set = [];
    foreach ($cols as $c) { if (!in_array($c, $keys, true)) { $set[] = "`$c` = VALUES(`$c`)"; } }
    return ' ON DUPLICATE KEY UPDATE ' . implode(', ', $set);
}

function eis_etl_set_vars(PDO $eis, array $vars): void
{
    foreach ($vars as $k => $v) {
        if (!preg_match('/^[a-z_]+$/', $k)) { throw new InvalidArgumentException('Nama variabel tidak valid'); }
        $st = $eis->prepare("SET @$k = ?");
        $st->execute([$v]);
    }
}

/**
 * Menjalankan satu job: mencatat run, menangkap galat, menyimpan watermark bila sukses.
 * @param callable(PDO,array):int $fn menerima konteks, mengembalikan jumlah baris tertulis
 */
function eis_etl_step(PDO $eis, string $jobCode, array $ctx, callable $fn): array
{
    $job = $eis->prepare('SELECT id, watermark_value, is_active FROM eis_etl_jobs WHERE job_code = ?');
    $job->execute([$jobCode]);
    $j = $job->fetch();
    if (!$j) { throw new RuntimeException("Job ETL tidak terdaftar: $jobCode"); }
    if (!(int)$j['is_active']) { return ['job' => $jobCode, 'status' => 'skipped', 'rows' => 0, 'error' => null]; }

    $eis->prepare("INSERT INTO eis_etl_runs (job_id, triggered_by, window_start, window_end) VALUES (?,?,?,NOW())")
        ->execute([$j['id'], $ctx['trigger'], $ctx['full'] ? null : ($j['watermark_value'] ?: null)]);
    $runId = (int)$eis->lastInsertId();
    $ctx['run_id'] = $runId;
    $ctx['wm'] = $ctx['full'] ? '1970-01-01 00:00:00' : ($j['watermark_value'] ?: '1970-01-01 00:00:00');
    eis_etl_set_vars($eis, ['run' => $runId, 'wm' => $ctx['wm']]);

    $t0 = microtime(true);
    try {
        $rows = $fn($eis, $ctx);
        $eis->prepare("UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = ?, rows_written = ? WHERE id = ?")
            ->execute([$rows, $rows, $runId]);
        // Watermark mundur 60 detik agar baris yang berubah selama run berlangsung tidak terlewat.
        $eis->prepare('UPDATE eis_etl_jobs SET watermark_value = ? WHERE id = ?')->execute([$ctx['started_wm'], $j['id']]);
        return ['job' => $jobCode, 'status' => 'success', 'rows' => $rows, 'error' => null, 'ms' => (int)((microtime(true) - $t0) * 1000)];
    } catch (Throwable $e) {
        $eis->prepare("UPDATE eis_etl_runs SET finished_at = NOW(), status = 'failed', error_message = ? WHERE id = ?")
            ->execute([mb_substr($e->getMessage(), 0, 2000), $runId]);
        return ['job' => $jobCode, 'status' => 'failed', 'rows' => 0, 'error' => $e->getMessage(), 'ms' => (int)((microtime(true) - $t0) * 1000)];
    }
}

/* ----------------------------------------------------------- job dimensi */

function eis_etl_dim_product(PDO $eis, array $ctx): int
{
    return eis_etl_exec($eis, "
INSERT INTO dim_product (variation_id, product_id, sku, product_name, brand_name, category_name, color, size,
                         seller_id, seller_name, list_price, unit_cost_est, cost_basis, is_active)
SELECT v.id, p.id, v.sku, p.name, b.name,
       COALESCE((SELECT MIN(c.name) FROM {SRC}.product_categories pc JOIN {SRC}.categories c ON c.id = pc.category_id WHERE pc.product_id = p.id), 'Tanpa kategori'),
       v.color, v.size, p.seller_id, u.name, v.price,
       COALESCE(lpo.unit_cost, off.min_price),
       CASE WHEN lpo.unit_cost IS NOT NULL THEN 'po_last' WHEN off.min_price IS NOT NULL THEN 'supplier_offer' ELSE 'none' END,
       IF(v.is_active = 1 AND p.is_active = 1, 1, 0)
FROM {SRC}.product_variations v
JOIN {SRC}.products p ON p.id = v.product_id
LEFT JOIN {SRC}.brands b ON b.id = p.brand_id
LEFT JOIN {SRC}.users u ON u.id = p.seller_id
LEFT JOIN (
    SELECT variation_id, unit_cost FROM (
        SELECT i.variation_id, i.unit_cost,
               ROW_NUMBER() OVER (PARTITION BY i.variation_id ORDER BY po.order_date DESC, i.id DESC) AS rn
        FROM {SRC}.supplier_purchase_order_items i
        JOIN {SRC}.supplier_purchase_orders po ON po.id = i.purchase_order_id
        WHERE po.status IN ('ordered','partially_received','received') AND i.unit_cost > 0
    ) t WHERE rn = 1
) lpo ON lpo.variation_id = v.id
LEFT JOIN (
    SELECT variation_id, MIN(purchase_price) AS min_price
    FROM {SRC}.supplier_products WHERE is_active = 1 AND purchase_price > 0 GROUP BY variation_id
) off ON off.variation_id = v.id
ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), sku = VALUES(sku), product_name = VALUES(product_name),
    brand_name = VALUES(brand_name), category_name = VALUES(category_name), color = VALUES(color), size = VALUES(size),
    seller_id = VALUES(seller_id), seller_name = VALUES(seller_name), list_price = VALUES(list_price),
    unit_cost_est = VALUES(unit_cost_est), cost_basis = VALUES(cost_basis), is_active = VALUES(is_active)");
}

function eis_etl_dim_geography(PDO $eis, array $ctx): int
{
    return eis_etl_exec($eis, 'INSERT IGNORE INTO dim_geography (city, province, country) SELECT DISTINCT city, province, country FROM {SRC}.order_addresses');
}

function eis_etl_dim_courier(PDO $eis, array $ctx): int
{
    return eis_etl_exec($eis, "INSERT IGNORE INTO dim_courier (courier_name) SELECT DISTINCT courier FROM {SRC}.shipments WHERE courier <> ''");
}

function eis_etl_dim_supplier(PDO $eis, array $ctx): int
{
    return eis_etl_exec($eis, '
INSERT INTO dim_supplier (supplier_id, supplier_code, supplier_name, city, province, payment_terms_days, status)
SELECT id, supplier_code, name, city, province, payment_terms_days, status FROM {SRC}.suppliers
ON DUPLICATE KEY UPDATE supplier_code = VALUES(supplier_code), supplier_name = VALUES(supplier_name), city = VALUES(city),
    province = VALUES(province), payment_terms_days = VALUES(payment_terms_days), status = VALUES(status)');
}

function eis_etl_dim_customer(PDO $eis, array $ctx): int
{
    return eis_etl_exec($eis, "
INSERT INTO dim_customer (user_id, customer_name, geo_key, registered_at, first_order_date, last_order_date,
                          lifetime_orders, lifetime_value, recency_days, segment)
SELECT u.id, u.name, g.geo_key, u.created_at, x.first_order, x.last_order,
       COALESCE(x.orders_paid, 0), COALESCE(x.ltv, 0), DATEDIFF(CURDATE(), x.last_order),
       CASE WHEN x.orders_paid IS NULL THEN 'prospect'
            WHEN x.orders_paid >= 5 AND DATEDIFF(CURDATE(), x.last_order) <= 60 THEN 'loyal'
            WHEN x.orders_paid >= 2 AND DATEDIFF(CURDATE(), x.last_order) <= 60 THEN 'repeat'
            WHEN x.orders_paid = 1 AND DATEDIFF(CURDATE(), x.last_order) <= 30 THEN 'new'
            WHEN DATEDIFF(CURDATE(), x.last_order) <= 120 THEN 'at_risk'
            ELSE 'lost' END
FROM {SRC}.users u
LEFT JOIN (
    SELECT o.user_id, COUNT(*) AS orders_paid, SUM(o.total_price) AS ltv,
           MIN(DATE(o.created_at)) AS first_order, MAX(DATE(o.created_at)) AS last_order
    FROM {SRC}.orders o WHERE o.payment_status = 'paid' AND o.status <> 'cancelled' GROUP BY o.user_id
) x ON x.user_id = u.id
LEFT JOIN (
    SELECT user_id, city, province, country FROM (
        SELECT o.user_id, a.city, a.province, a.country,
               ROW_NUMBER() OVER (PARTITION BY o.user_id ORDER BY o.created_at DESC, o.id DESC) AS rn
        FROM {SRC}.orders o JOIN {SRC}.order_addresses a ON a.order_id = o.id
    ) t WHERE rn = 1
) la ON la.user_id = u.id
LEFT JOIN dim_geography g ON g.city = la.city AND g.province = la.province AND g.country = la.country
WHERE EXISTS (SELECT 1 FROM {SRC}.orders o2 WHERE o2.user_id = u.id)
   OR EXISTS (SELECT 1 FROM {SRC}.user_roles ur JOIN {SRC}.roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.name = 'customer')
ON DUPLICATE KEY UPDATE customer_name = VALUES(customer_name), geo_key = VALUES(geo_key), registered_at = VALUES(registered_at),
    first_order_date = VALUES(first_order_date), last_order_date = VALUES(last_order_date),
    lifetime_orders = VALUES(lifetime_orders), lifetime_value = VALUES(lifetime_value),
    recency_days = VALUES(recency_days), segment = VALUES(segment)");
}

/* ----------------------------------------------------------- job fakta */

/**
 * Menentukan pesanan yang perlu dimuat ulang -> tabel sementara tmp_eis_orders.
 * Penuh: semua pesanan. Inkremental: berubah sejak watermark, baru, dibuat <= EIS_RELOAD_DAYS hari lalu,
 * pembayaran/pengiriman berubah, dan pesanan lunas belum terkirim (status SLA berubah seiring waktu).
 */
function eis_etl_prepare_orders(PDO $eis, bool $full, string $wm): int
{
    $eis->exec('DROP TEMPORARY TABLE IF EXISTS tmp_eis_orders');
    $eis->exec('CREATE TEMPORARY TABLE tmp_eis_orders (order_id bigint(20) unsigned NOT NULL PRIMARY KEY)');
    eis_etl_set_vars($eis, ['wm' => $wm, 'recent_from' => date('Y-m-d', strtotime('-' . EIS_RELOAD_DAYS . ' days'))]);
    if ($full) {
        return eis_etl_exec($eis, 'INSERT IGNORE INTO tmp_eis_orders SELECT id FROM {SRC}.orders');
    }
    $n = 0;
    $n += eis_etl_exec($eis, 'INSERT IGNORE INTO tmp_eis_orders SELECT id FROM {SRC}.orders WHERE updated_at > @wm OR created_at >= @recent_from');
    $n += eis_etl_exec($eis, 'INSERT IGNORE INTO tmp_eis_orders SELECT order_id FROM {SRC}.payments WHERE updated_at > @wm');
    $n += eis_etl_exec($eis, 'INSERT IGNORE INTO tmp_eis_orders SELECT order_id FROM {SRC}.shipments WHERE updated_at > @wm');
    $n += eis_etl_exec($eis, 'INSERT IGNORE INTO tmp_eis_orders SELECT o.id FROM {SRC}.orders o LEFT JOIN fact_orders f ON f.order_id = o.id WHERE f.order_id IS NULL');
    $n += eis_etl_exec($eis, 'INSERT IGNORE INTO tmp_eis_orders SELECT order_id FROM fact_orders WHERE is_revenue = 1 AND shipped_date_key IS NULL');
    return (int)$eis->query('SELECT COUNT(*) FROM tmp_eis_orders')->fetchColumn();
}

function eis_etl_fact_orders(PDO $eis, array $ctx): int
{
    $cols = ['order_id', 'order_number', 'date_key', 'customer_key', 'geo_key', 'payment_method_key', 'courier_key', 'status', 'payment_status',
        'item_lines', 'units', 'gross_amount', 'discount_amount', 'shipping_cost', 'net_revenue', 'is_revenue', 'is_cancelled', 'is_completed',
        'has_coupon', 'paid_date_key', 'shipped_date_key', 'delivered_date_key', 'hours_to_pay', 'hours_to_ship', 'ship_within_sla', 'load_run_id'];
    return eis_etl_exec($eis, 'INSERT INTO fact_orders (' . implode(',', $cols) . ")
SELECT o.id, o.order_number, CAST(DATE_FORMAT(o.created_at,'%Y%m%d') AS UNSIGNED),
       COALESCE(c.customer_key, 0), g.geo_key, pm.payment_method_key, ck.courier_key, o.status, o.payment_status,
       COALESCE(it.line_cnt, 0), COALESCE(it.units, 0), o.subtotal, o.discount_amount, o.shipping_cost, o.total_price,
       IF(o.payment_status = 'paid' AND o.status <> 'cancelled', 1, 0), IF(o.status = 'cancelled', 1, 0),
       IF(o.status = 'completed', 1, 0), IF(o.coupon_id IS NULL, 0, 1),
       CAST(DATE_FORMAT(pd.paid_at,'%Y%m%d') AS UNSIGNED), CAST(DATE_FORMAT(sh.shipped_at,'%Y%m%d') AS UNSIGNED),
       CAST(DATE_FORMAT(sh.delivered_at,'%Y%m%d') AS UNSIGNED),
       TIMESTAMPDIFF(MINUTE, o.created_at, pd.paid_at) / 60,
       TIMESTAMPDIFF(MINUTE, COALESCE(pd.paid_at, o.created_at), sh.shipped_at) / 60,
       CASE WHEN o.payment_status <> 'paid' OR o.status = 'cancelled' THEN NULL
            WHEN sh.shipped_at IS NOT NULL THEN IF(TIMESTAMPDIFF(MINUTE, COALESCE(pd.paid_at, o.created_at), sh.shipped_at) <= 48*60, 1, 0)
            WHEN COALESCE(pd.paid_at, o.created_at) < NOW() - INTERVAL 48 HOUR THEN 0
            ELSE NULL END,
       @run
FROM {SRC}.orders o
JOIN tmp_eis_orders t ON t.order_id = o.id
LEFT JOIN (SELECT order_id, COUNT(*) AS line_cnt, SUM(quantity) AS units FROM {SRC}.order_items GROUP BY order_id) it ON it.order_id = o.id
LEFT JOIN (SELECT order_id, MIN(paid_at) AS paid_at FROM {SRC}.payments WHERE status = 'success' GROUP BY order_id) pd ON pd.order_id = o.id
LEFT JOIN (SELECT order_id, payment_method FROM (
              SELECT order_id, payment_method, ROW_NUMBER() OVER (PARTITION BY order_id ORDER BY id DESC) AS rn
              FROM {SRC}.payments) x WHERE rn = 1) lp ON lp.order_id = o.id
LEFT JOIN (SELECT order_id, MIN(shipped_at) AS shipped_at, MAX(delivered_at) AS delivered_at,
                  SUBSTRING_INDEX(GROUP_CONCAT(courier ORDER BY id SEPARATOR '|'), '|', 1) AS courier
           FROM {SRC}.shipments GROUP BY order_id) sh ON sh.order_id = o.id
LEFT JOIN {SRC}.order_addresses oa ON oa.order_id = o.id
LEFT JOIN dim_geography g ON g.city = oa.city AND g.province = oa.province AND g.country = oa.country
LEFT JOIN dim_customer c ON c.user_id = o.user_id
LEFT JOIN dim_payment_method pm ON pm.method_code = lp.payment_method
LEFT JOIN dim_courier ck ON ck.courier_name = sh.courier" . eis_etl_upsert_tail($cols, ['order_id']));
}

function eis_etl_fact_sales_item(PDO $eis, array $ctx): int
{
    eis_etl_exec($eis, 'DELETE FROM fact_sales_item WHERE order_id IN (SELECT order_id FROM tmp_eis_orders)');
    return eis_etl_exec($eis, '
INSERT INTO fact_sales_item
 (order_item_id, order_id, date_key, product_key, customer_key, geo_key, quantity, unit_price, line_gross, discount_alloc,
  line_net, unit_cost, cogs, gross_profit, is_revenue, load_run_id)
SELECT oi.id, oi.order_id, fo.date_key, COALESCE(dp.product_key, 0), fo.customer_key, fo.geo_key, oi.quantity, oi.unit_price,
       oi.subtotal,
       ROUND(fo.discount_amount * oi.subtotal / NULLIF(fo.gross_amount, 0), 2),
       oi.subtotal - COALESCE(ROUND(fo.discount_amount * oi.subtotal / NULLIF(fo.gross_amount, 0), 2), 0),
       dp.unit_cost_est, oi.quantity * dp.unit_cost_est,
       (oi.subtotal - COALESCE(ROUND(fo.discount_amount * oi.subtotal / NULLIF(fo.gross_amount, 0), 2), 0)) - oi.quantity * dp.unit_cost_est,
       fo.is_revenue, @run
FROM {SRC}.order_items oi
JOIN tmp_eis_orders t ON t.order_id = oi.order_id
JOIN fact_orders fo ON fo.order_id = oi.order_id
LEFT JOIN dim_product dp ON dp.variation_id = oi.variation_id AND dp.product_key > 0');
}

/** Stok akhir hari direkonstruksi dari mutasi stok. Dimuat ulang mulai @inv_from sampai hari ini. */
function eis_etl_fact_inventory_daily(PDO $eis, array $ctx): int
{
    eis_etl_exec($eis, 'DELETE FROM fact_inventory_daily WHERE date_key >= CAST(DATE_FORMAT(@inv_from,"%Y%m%d") AS UNSIGNED)');
    return eis_etl_exec($eis, '
INSERT INTO fact_inventory_daily
 (date_key, product_key, stock_end, units_in, units_out, units_sold, stock_value_cost, stock_value_retail, is_stockout, load_run_id)
SELECT t.date_key, t.product_key, t.stock_end, t.units_in, t.units_out, t.units_sold,
       t.stock_end * t.unit_cost_est, t.stock_end * t.list_price, IF(t.stock_end <= 0, 1, 0), @run
FROM (
  SELECT dd.date_key, dp.product_key, dp.unit_cost_est, dp.list_price,
         COALESCE(
           (SELECT m.stock_after FROM {SRC}.inventory_movements m
            WHERE m.variation_id = dp.variation_id AND m.created_at < dd.full_date + INTERVAL 1 DAY
            ORDER BY m.created_at DESC, m.id DESC LIMIT 1),
           (SELECT m.stock_before FROM {SRC}.inventory_movements m
            WHERE m.variation_id = dp.variation_id ORDER BY m.created_at ASC, m.id ASC LIMIT 1),
           v.stock) AS stock_end,
         COALESCE((SELECT SUM(m.quantity) FROM {SRC}.inventory_movements m
                   WHERE m.variation_id = dp.variation_id AND m.quantity > 0 AND DATE(m.created_at) = dd.full_date), 0) AS units_in,
         COALESCE((SELECT -SUM(m.quantity) FROM {SRC}.inventory_movements m
                   WHERE m.variation_id = dp.variation_id AND m.quantity < 0 AND DATE(m.created_at) = dd.full_date), 0) AS units_out,
         COALESCE((SELECT -SUM(m.quantity) FROM {SRC}.inventory_movements m
                   WHERE m.variation_id = dp.variation_id AND m.movement_type = "sale" AND DATE(m.created_at) = dd.full_date), 0) AS units_sold
  FROM dim_date dd
  JOIN dim_product dp ON dp.product_key > 0
  JOIN {SRC}.product_variations v ON v.id = dp.variation_id
  WHERE dd.full_date BETWEEN @inv_from AND @etl_to
) t');
}

function eis_etl_fact_procurement(PDO $eis, array $ctx): int
{
    $cols = ['po_item_id', 'purchase_order_id', 'po_number', 'order_date_key', 'expected_date_key', 'received_date_key', 'supplier_key', 'product_key',
        'po_status', 'qty_ordered', 'qty_received', 'qty_accepted', 'unit_cost', 'line_total', 'lead_time_days', 'is_on_time', 'load_run_id'];
    return eis_etl_exec($eis, 'INSERT INTO fact_procurement (' . implode(',', $cols) . ")
SELECT i.id, po.id, po.po_number, CAST(DATE_FORMAT(po.order_date,'%Y%m%d') AS UNSIGNED),
       CAST(DATE_FORMAT(po.expected_delivery_date,'%Y%m%d') AS UNSIGNED),
       CAST(DATE_FORMAT(po.received_date,'%Y%m%d') AS UNSIGNED),
       ds.supplier_key, COALESCE(dp.product_key, 0), po.status,
       i.quantity_ordered, i.quantity_received, i.quantity_accepted, i.unit_cost, i.line_total,
       DATEDIFF(po.received_date, po.order_date),
       CASE WHEN po.received_date IS NULL OR po.expected_delivery_date IS NULL THEN NULL
            WHEN po.received_date <= po.expected_delivery_date THEN 1 ELSE 0 END,
       @run
FROM {SRC}.supplier_purchase_order_items i
JOIN {SRC}.supplier_purchase_orders po ON po.id = i.purchase_order_id
JOIN dim_supplier ds ON ds.supplier_id = po.supplier_id
LEFT JOIN dim_product dp ON dp.variation_id = i.variation_id AND dp.product_key > 0
WHERE po.status <> 'draft' AND (po.updated_at > @wm OR i.updated_at > @wm OR po.status IN ('ordered','partially_received'))"
        . eis_etl_upsert_tail($cols, ['po_item_id']));
}

function eis_etl_fact_returns(PDO $eis, array $ctx): int
{
    $cols = ['return_id', 'order_id', 'date_key', 'customer_key', 'status', 'units_returned', 'defective_units', 'refund_amount', 'days_to_complete', 'load_run_id'];
    return eis_etl_exec($eis, 'INSERT INTO fact_returns (' . implode(',', $cols) . ")
SELECT r.id, r.order_id, CAST(DATE_FORMAT(r.requested_at,'%Y%m%d') AS UNSIGNED), COALESCE(c.customer_key, 0), r.status,
       COALESCE(ri.units, 0), COALESCE(ri.bad_units, 0), COALESCE(rf.amount, 0), DATEDIFF(r.completed_at, r.requested_at), @run
FROM {SRC}.returns r
LEFT JOIN dim_customer c ON c.user_id = r.user_id
LEFT JOIN (SELECT return_id, SUM(quantity) AS units, SUM(IF(condition_status <> 'good', quantity, 0)) AS bad_units
           FROM {SRC}.return_items GROUP BY return_id) ri ON ri.return_id = r.id
LEFT JOIN (SELECT return_id, SUM(amount) AS amount FROM {SRC}.refunds WHERE status = 'success' GROUP BY return_id) rf ON rf.return_id = r.id
WHERE r.updated_at > @wm OR EXISTS (SELECT 1 FROM {SRC}.refunds x WHERE x.return_id = r.id AND x.updated_at > @wm)"
        . eis_etl_upsert_tail($cols, ['return_id']));
}

function eis_etl_fact_reviews(PDO $eis, array $ctx): int
{
    eis_etl_exec($eis, "DELETE FROM fact_reviews WHERE review_id IN (SELECT id FROM {SRC}.product_reviews WHERE status <> 'published' AND updated_at > @wm)");
    $cols = ['review_id', 'date_key', 'product_id', 'customer_key', 'rating', 'has_comment', 'is_verified_purchase', 'load_run_id'];
    return eis_etl_exec($eis, 'INSERT INTO fact_reviews (' . implode(',', $cols) . ")
SELECT pr.id, CAST(DATE_FORMAT(pr.created_at,'%Y%m%d') AS UNSIGNED), pr.product_id, COALESCE(c.customer_key, 0), pr.rating,
       IF(pr.review IS NULL OR pr.review = '', 0, 1), IF(pr.order_item_id IS NULL, 0, 1), @run
FROM {SRC}.product_reviews pr LEFT JOIN dim_customer c ON c.user_id = pr.user_id
WHERE pr.status = 'published' AND pr.updated_at > @wm" . eis_etl_upsert_tail($cols, ['review_id']));
}

/** Posisi akhir hari OAS direkonstruksi dari created_at/completed_at/updated_at; dimuat ulang mulai @daily_from. */
function eis_etl_fact_ops_daily(PDO $eis, array $ctx): int
{
    eis_etl_exec($eis, 'DELETE FROM fact_ops_daily WHERE date_key >= CAST(DATE_FORMAT(@daily_from,"%Y%m%d") AS UNSIGNED)');
    return eis_etl_exec($eis, '
INSERT INTO fact_ops_daily
 (date_key, tasks_created, tasks_completed, tasks_completed_ontime, tasks_open, tasks_overdue_open,
  approvals_pending, approvals_decided, documents_created, load_run_id)
SELECT dd.date_key,
  (SELECT COUNT(*) FROM {SRC}.tasks t WHERE DATE(t.created_at) = dd.full_date),
  (SELECT COUNT(*) FROM {SRC}.tasks t WHERE t.completed_at IS NOT NULL AND DATE(t.completed_at) = dd.full_date),
  (SELECT COUNT(*) FROM {SRC}.tasks t WHERE t.completed_at IS NOT NULL AND DATE(t.completed_at) = dd.full_date
                                          AND (t.due_date IS NULL OR t.completed_at <= t.due_date)),
  (SELECT COUNT(*) FROM {SRC}.tasks t WHERE t.created_at < dd.full_date + INTERVAL 1 DAY AND t.status <> "cancelled"
                                          AND (t.completed_at IS NULL OR t.completed_at >= dd.full_date + INTERVAL 1 DAY)),
  (SELECT COUNT(*) FROM {SRC}.tasks t WHERE t.created_at < dd.full_date + INTERVAL 1 DAY AND t.status <> "cancelled"
                                          AND (t.completed_at IS NULL OR t.completed_at >= dd.full_date + INTERVAL 1 DAY)
                                          AND t.due_date IS NOT NULL AND t.due_date < dd.full_date + INTERVAL 1 DAY),
  (SELECT COUNT(*) FROM {SRC}.approvals a WHERE a.created_at < dd.full_date + INTERVAL 1 DAY
                                              AND (a.status = "pending" OR a.updated_at >= dd.full_date + INTERVAL 1 DAY)),
  (SELECT COUNT(*) FROM {SRC}.approvals a WHERE a.status <> "pending" AND DATE(a.updated_at) = dd.full_date),
  (SELECT COUNT(*) FROM {SRC}.documents d WHERE DATE(d.created_at) = dd.full_date),
  @run
FROM dim_date dd WHERE dd.full_date BETWEEN @daily_from AND @etl_to');
}

/** Foto hari ini temuan Expert System (riwayat tumbuh dari eksekusi harian/per 30 menit). */
function eis_etl_fact_es_snapshot(PDO $eis, array $ctx): int
{
    $cols = ['date_key', 'domain', 'severity', 'open_count', 'new_count', 'resolved_count', 'avg_certainty', 'load_run_id'];
    // Kombinasi domain/severity yang sudah tidak ada lagi hari ini harus menjadi 0, bukan basi.
    eis_etl_exec($eis, 'UPDATE fact_es_snapshot SET open_count = 0, new_count = 0, resolved_count = 0 WHERE date_key = CAST(DATE_FORMAT(CURDATE(),"%Y%m%d") AS UNSIGNED)');
    return eis_etl_exec($eis, 'INSERT INTO fact_es_snapshot (' . implode(',', $cols) . ")
SELECT CAST(DATE_FORMAT(CURDATE(),'%Y%m%d') AS UNSIGNED), domain, severity,
       SUM(status IN ('open','acknowledged','in_progress')), SUM(DATE(created_at) = CURDATE()),
       SUM(resolved_at IS NOT NULL AND DATE(resolved_at) = CURDATE()), AVG(certainty), @run
FROM {SRC}.es_inferences GROUP BY domain, severity" . eis_etl_upsert_tail($cols, ['date_key', 'domain', 'severity']));
}

function eis_etl_fact_kms_daily(PDO $eis, array $ctx): int
{
    eis_etl_exec($eis, 'DELETE FROM fact_kms_daily WHERE date_key >= CAST(DATE_FORMAT(@daily_from,"%Y%m%d") AS UNSIGNED)');
    return eis_etl_exec($eis, '
INSERT INTO fact_kms_daily (date_key, articles_published_total, articles_published_new, requests_open, requests_fulfilled, knowledge_views, load_run_id)
SELECT dd.date_key,
  (SELECT COUNT(*) FROM {KMS}.kms_knowledge_items k WHERE k.status = "published" AND k.published_at < dd.full_date + INTERVAL 1 DAY),
  (SELECT COUNT(*) FROM {KMS}.kms_knowledge_items k WHERE k.status = "published" AND DATE(k.published_at) = dd.full_date),
  (SELECT COUNT(*) FROM {KMS}.kms_knowledge_requests r WHERE r.created_at < dd.full_date + INTERVAL 1 DAY
                                                          AND (r.status IN ("open","in_progress") OR (r.status = "fulfilled" AND r.updated_at >= dd.full_date + INTERVAL 1 DAY))),
  (SELECT COUNT(*) FROM {KMS}.kms_knowledge_requests r WHERE r.status = "fulfilled" AND DATE(r.updated_at) = dd.full_date),
  (SELECT COUNT(*) FROM {KMS}.kms_access_logs l WHERE l.action = "view" AND DATE(l.created_at) = dd.full_date),
  @run
FROM dim_date dd WHERE dd.full_date BETWEEN @daily_from AND @etl_to');
}

/* ----------------------------------------------------------- orkestrasi */

/** Urutan job: dimensi dulu, fakta kemudian. [kode job, fungsi]. */
function eis_etl_plan(): array
{
    return [
        ['DIM_PRODUCT', 'eis_etl_dim_product'], ['DIM_GEOGRAPHY', 'eis_etl_dim_geography'], ['DIM_COURIER', 'eis_etl_dim_courier'],
        ['DIM_SUPPLIER', 'eis_etl_dim_supplier'], ['DIM_CUSTOMER', 'eis_etl_dim_customer'],
        ['FACT_ORDERS', 'eis_etl_fact_orders'], ['FACT_SALES_ITEM', 'eis_etl_fact_sales_item'],
        ['FACT_INVENTORY_DAILY', 'eis_etl_fact_inventory_daily'], ['FACT_PROCUREMENT', 'eis_etl_fact_procurement'],
        ['FACT_RETURNS', 'eis_etl_fact_returns'], ['FACT_REVIEWS', 'eis_etl_fact_reviews'],
        ['FACT_OPS_DAILY', 'eis_etl_fact_ops_daily'], ['FACT_ES_SNAPSHOT', 'eis_etl_fact_es_snapshot'], ['FACT_KMS_DAILY', 'eis_etl_fact_kms_daily'],
    ];
}

/**
 * Menjalankan ETL.
 * @param array{full?:bool,trigger?:string,only?:array} $opt  only = daftar kode job (kosong = semua)
 * @return array<int,array> hasil per job
 */
function eis_etl_run(PDO $eis, array $opt = []): array
{
    $full = !empty($opt['full']);
    $trigger = in_array($opt['trigger'] ?? 'manual', ['cron', 'manual', 'event'], true) ? $opt['trigger'] : 'manual';
    $only = array_map('strtoupper', $opt['only'] ?? []);
    $src = eis_db_names()['src'];

    $today = date('Y-m-d');
    $etlFrom = (string)($eis->query('SELECT DATE(MIN(created_at)) FROM `' . $src . '`.orders')->fetchColumn() ?: $today);

    // Pesanan: bila fakta masih kosong, jalankan penuh walau tidak diminta.
    $factOrdersEmpty = (int)$eis->query('SELECT COUNT(*) FROM fact_orders')->fetchColumn() === 0;
    $fullOrders = $full || $factOrdersEmpty;
    $invLast = $eis->query('SELECT MAX(date_key) FROM fact_inventory_daily')->fetchColumn();
    $opsLast = $eis->query('SELECT MAX(date_key) FROM fact_ops_daily')->fetchColumn();
    $kmsLast = $eis->query('SELECT MAX(date_key) FROM fact_kms_daily')->fetchColumn();
    // Mulai muat ulang: untuk muat penuh = data tertua; inkremental = (tanggal terakhir termuat - jendela) atau hari ini - jendela.
    $fromOf = static function ($lastKey, int $window) use ($full, $etlFrom, $today): string {
        if ($full || !$lastKey) { return $etlFrom; }
        $last = DateTimeImmutable::createFromFormat('!Ymd', (string)$lastKey)->format('Y-m-d');
        $a = date('Y-m-d', strtotime("$today -$window days"));
        return min($a, $last) < $etlFrom ? $etlFrom : min($a, $last);
    };
    eis_etl_set_vars($eis, [
        'etl_to' => $today, 'etl_from' => $etlFrom,
        'inv_from' => $fromOf($invLast, 1), 'daily_from' => $fromOf($opsLast ?: $kmsLast, EIS_DAILY_WINDOW),
    ]);

    $startedWm = date('Y-m-d H:i:s', time() - 60);
    $ctx = ['full' => $full, 'trigger' => $trigger, 'started_wm' => $startedWm];

    // Watermark FACT_ORDERS menentukan himpunan pesanan yang dimuat ulang.
    $wmRow = $eis->query("SELECT watermark_value FROM eis_etl_jobs WHERE job_code = 'FACT_ORDERS'")->fetchColumn();
    $wm = ($fullOrders || !$wmRow) ? '1970-01-01 00:00:00' : (string)$wmRow;
    $results = [];
    $ordersJobsSelected = !$only || array_intersect($only, ['FACT_ORDERS', 'FACT_SALES_ITEM']);
    if ($ordersJobsSelected) { eis_etl_prepare_orders($eis, $fullOrders || !$wmRow, $wm); }

    foreach (eis_etl_plan() as [$code, $fn]) {
        if ($only && !in_array($code, $only, true)) { continue; }
        // Dimensi & fakta yang bergantung pada tmp_eis_orders sudah disiapkan di atas.
        $step = $ctx;
        if ($code === 'FACT_ORDERS' && $fullOrders) { $step['full'] = true; }
        $res = eis_etl_step($eis, $code, $step, $fn);
        $results[] = $res;
        // Pada galat dimensi/fakta utama, hentikan agar fakta turunan tidak dimuat dengan kunci basi.
        if ($res['status'] === 'failed' && (str_starts_with($code, 'DIM_') || $code === 'FACT_ORDERS')) { break; }
    }
    return $results;
}

/* ----------------------------------------------------------- kualitas data */

/**
 * Menjalankan semua aturan eis_dq_rules. Aturan gagal bila pelanggaran > toleransi.
 * check_sql boleh memakai token {SRC} dan {KMS}. Hanya SELECT tunggal yang diterima.
 */
function eis_dq_run(PDO $eis, ?int $runId = null): array
{
    $out = [];
    $ins = $eis->prepare('INSERT INTO eis_dq_results (rule_id, run_id, violations, status) VALUES (?,?,?,?)');
    foreach ($eis->query('SELECT * FROM eis_dq_rules WHERE is_active = 1 ORDER BY id')->fetchAll() as $r) {
        $sql = trim((string)$r['check_sql']);
        try {
            if (!preg_match('/^SELECT\b/i', $sql) || str_contains($sql, ';')) { throw new RuntimeException('check_sql harus satu perintah SELECT'); }
            $v = (float)$eis->query(eis_sql($sql))->fetchColumn();
            $ok = $v <= (float)$r['tolerance'];
        } catch (Throwable $e) {
            $v = -1.0; $ok = false; // aturan yang gagal dieksekusi dianggap gagal
        }
        $ins->execute([$r['id'], $runId, $v, $ok ? 'pass' : 'fail']);
        $out[] = ['rule' => $r['rule_code'], 'description' => $r['description'], 'severity' => $r['severity'], 'violations' => $v, 'status' => $ok ? 'pass' : 'fail', 'rule_id' => (int)$r['id']];
    }
    return $out;
}
