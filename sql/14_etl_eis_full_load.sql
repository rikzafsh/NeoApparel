-- ============================================================================
-- EIS - ETL contoh: muat penuh dimensi + fakta dari db_neo_apparel & db_neo_apparel_kms
--
-- Tujuan : bukti bahwa rancangan bisa diisi dari data nyata, dan acuan logika untuk
--          eis_etl.php (Fase 2). Versi produksi memakai muat inkremental (lihat dokumen desain).
-- Jalankan: mysql -u root < sql/14_etl_eis_full_load.sql   (setelah install_main, install_kms, install_eis)
-- Aman diulang: fakta dikosongkan lalu diisi ulang; dimensi di-upsert.
-- ============================================================================
SET NAMES utf8mb4;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
-- Zona waktu bisnis HARUS sama dengan aplikasi (db.php: Asia/Jakarta = +07:00) agar date_key tidak bergeser.
SET time_zone = '+07:00';
USE `db_neo_apparel_eis`;

SET @etl_from = (SELECT DATE(MIN(created_at)) FROM db_neo_apparel.orders);
SET @etl_to   = CURDATE();

-- ---------------------------------------------------------------- DIM_PRODUCT
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'DIM_PRODUCT';
SET @run = LAST_INSERT_ID();
INSERT INTO dim_product (variation_id, product_id, sku, product_name, brand_name, category_name, color, size,
                         seller_id, seller_name, list_price, unit_cost_est, cost_basis, is_active)
SELECT v.id, p.id, v.sku, p.name, b.name,
       COALESCE((SELECT MIN(c.name) FROM db_neo_apparel.product_categories pc JOIN db_neo_apparel.categories c ON c.id = pc.category_id WHERE pc.product_id = p.id), 'Tanpa kategori'),
       v.color, v.size, p.seller_id, u.name, v.price,
       COALESCE(lpo.unit_cost, off.min_price),
       CASE WHEN lpo.unit_cost IS NOT NULL THEN 'po_last' WHEN off.min_price IS NOT NULL THEN 'supplier_offer' ELSE 'none' END,
       IF(v.is_active = 1 AND p.is_active = 1, 1, 0)
FROM db_neo_apparel.product_variations v
JOIN db_neo_apparel.products p ON p.id = v.product_id
LEFT JOIN db_neo_apparel.brands b ON b.id = p.brand_id
LEFT JOIN db_neo_apparel.users u ON u.id = p.seller_id
LEFT JOIN (
    SELECT variation_id, unit_cost FROM (
        SELECT i.variation_id, i.unit_cost,
               ROW_NUMBER() OVER (PARTITION BY i.variation_id ORDER BY po.order_date DESC, i.id DESC) AS rn
        FROM db_neo_apparel.supplier_purchase_order_items i
        JOIN db_neo_apparel.supplier_purchase_orders po ON po.id = i.purchase_order_id
        WHERE po.status IN ('ordered','partially_received','received') AND i.unit_cost > 0
    ) t WHERE rn = 1
) lpo ON lpo.variation_id = v.id
LEFT JOIN (
    SELECT variation_id, MIN(purchase_price) AS min_price
    FROM db_neo_apparel.supplier_products WHERE is_active = 1 AND purchase_price > 0 GROUP BY variation_id
) off ON off.variation_id = v.id
ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), sku = VALUES(sku), product_name = VALUES(product_name),
    brand_name = VALUES(brand_name), category_name = VALUES(category_name), color = VALUES(color), size = VALUES(size),
    seller_id = VALUES(seller_id), seller_name = VALUES(seller_name), list_price = VALUES(list_price),
    unit_cost_est = VALUES(unit_cost_est), cost_basis = VALUES(cost_basis), is_active = VALUES(is_active);
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------- DIM_GEOGRAPHY
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'DIM_GEOGRAPHY';
SET @run = LAST_INSERT_ID();
INSERT IGNORE INTO dim_geography (city, province, country)
SELECT DISTINCT city, province, country FROM db_neo_apparel.order_addresses;
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------------- DIM_COURIER
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'DIM_COURIER';
SET @run = LAST_INSERT_ID();
INSERT IGNORE INTO dim_courier (courier_name) SELECT DISTINCT courier FROM db_neo_apparel.shipments WHERE courier <> '';
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------------ DIM_SUPPLIER
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'DIM_SUPPLIER';
SET @run = LAST_INSERT_ID();
INSERT INTO dim_supplier (supplier_id, supplier_code, supplier_name, city, province, payment_terms_days, status)
SELECT id, supplier_code, name, city, province, payment_terms_days, status FROM db_neo_apparel.suppliers
ON DUPLICATE KEY UPDATE supplier_code = VALUES(supplier_code), supplier_name = VALUES(supplier_name), city = VALUES(city),
    province = VALUES(province), payment_terms_days = VALUES(payment_terms_days), status = VALUES(status);
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ----------------------------------------------------------------- DIM_CUSTOMER
-- RFM sederhana + segmen. Pelanggan = pengguna yang pernah memesan atau berperan 'customer'.
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'DIM_CUSTOMER';
SET @run = LAST_INSERT_ID();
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
FROM db_neo_apparel.users u
LEFT JOIN (
    SELECT o.user_id, COUNT(*) AS orders_paid, SUM(o.total_price) AS ltv,
           MIN(DATE(o.created_at)) AS first_order, MAX(DATE(o.created_at)) AS last_order
    FROM db_neo_apparel.orders o WHERE o.payment_status = 'paid' AND o.status <> 'cancelled' GROUP BY o.user_id
) x ON x.user_id = u.id
LEFT JOIN (
    SELECT user_id, city, province, country FROM (
        SELECT o.user_id, a.city, a.province, a.country,
               ROW_NUMBER() OVER (PARTITION BY o.user_id ORDER BY o.created_at DESC, o.id DESC) AS rn
        FROM db_neo_apparel.orders o JOIN db_neo_apparel.order_addresses a ON a.order_id = o.id
    ) t WHERE rn = 1
) la ON la.user_id = u.id
LEFT JOIN dim_geography g ON g.city = la.city AND g.province = la.province AND g.country = la.country
WHERE EXISTS (SELECT 1 FROM db_neo_apparel.orders o2 WHERE o2.user_id = u.id)
   OR EXISTS (SELECT 1 FROM db_neo_apparel.user_roles ur JOIN db_neo_apparel.roles r ON r.id = ur.role_id
              WHERE ur.user_id = u.id AND r.name = 'customer')
ON DUPLICATE KEY UPDATE customer_name = VALUES(customer_name), geo_key = VALUES(geo_key), registered_at = VALUES(registered_at),
    first_order_date = VALUES(first_order_date), last_order_date = VALUES(last_order_date),
    lifetime_orders = VALUES(lifetime_orders), lifetime_value = VALUES(lifetime_value),
    recency_days = VALUES(recency_days), segment = VALUES(segment);
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------------ FACT_ORDERS
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_ORDERS';
SET @run = LAST_INSERT_ID();
DELETE FROM fact_orders;   -- ikut menghapus fact_sales_item (ON DELETE CASCADE)
INSERT INTO fact_orders
 (order_id, order_number, date_key, customer_key, geo_key, payment_method_key, courier_key, status, payment_status,
  item_lines, units, gross_amount, discount_amount, shipping_cost, net_revenue, is_revenue, is_cancelled, is_completed,
  has_coupon, paid_date_key, shipped_date_key, delivered_date_key, hours_to_pay, hours_to_ship, ship_within_sla, load_run_id)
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
FROM db_neo_apparel.orders o
LEFT JOIN (SELECT order_id, COUNT(*) AS line_cnt, SUM(quantity) AS units FROM db_neo_apparel.order_items GROUP BY order_id) it ON it.order_id = o.id
LEFT JOIN (SELECT order_id, MIN(paid_at) AS paid_at FROM db_neo_apparel.payments WHERE status = 'success' GROUP BY order_id) pd ON pd.order_id = o.id
LEFT JOIN (SELECT order_id, payment_method FROM (
              SELECT order_id, payment_method, ROW_NUMBER() OVER (PARTITION BY order_id ORDER BY id DESC) AS rn
              FROM db_neo_apparel.payments) t WHERE rn = 1) lp ON lp.order_id = o.id
LEFT JOIN (SELECT order_id, MIN(shipped_at) AS shipped_at, MAX(delivered_at) AS delivered_at,
                  SUBSTRING_INDEX(GROUP_CONCAT(courier ORDER BY id SEPARATOR '|'), '|', 1) AS courier
           FROM db_neo_apparel.shipments GROUP BY order_id) sh ON sh.order_id = o.id
LEFT JOIN db_neo_apparel.order_addresses oa ON oa.order_id = o.id
LEFT JOIN dim_geography g ON g.city = oa.city AND g.province = oa.province AND g.country = oa.country
LEFT JOIN dim_customer c ON c.user_id = o.user_id
LEFT JOIN dim_payment_method pm ON pm.method_code = lp.payment_method
LEFT JOIN dim_courier ck ON ck.courier_name = sh.courier;
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------- FACT_SALES_ITEM
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_SALES_ITEM';
SET @run = LAST_INSERT_ID();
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
FROM db_neo_apparel.order_items oi
JOIN fact_orders fo ON fo.order_id = oi.order_id
LEFT JOIN dim_product dp ON dp.variation_id = oi.variation_id AND dp.product_key > 0;
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------ FACT_INVENTORY_DAILY
-- Stok akhir hari = stock_after dari mutasi terakhir pada/sebelum hari itu. Sebelum mutasi pertama:
-- stock_before mutasi pertama; tanpa mutasi sama sekali: stok saat ini.
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_INVENTORY_DAILY';
SET @run = LAST_INSERT_ID();
DELETE FROM fact_inventory_daily;
INSERT INTO fact_inventory_daily
 (date_key, product_key, stock_end, units_in, units_out, units_sold, stock_value_cost, stock_value_retail, is_stockout, load_run_id)
SELECT t.date_key, t.product_key, t.stock_end, t.units_in, t.units_out, t.units_sold,
       t.stock_end * t.unit_cost_est, t.stock_end * t.list_price, IF(t.stock_end <= 0, 1, 0), @run
FROM (
  SELECT dd.date_key, dp.product_key, dp.unit_cost_est, dp.list_price,
         COALESCE(
           (SELECT m.stock_after FROM db_neo_apparel.inventory_movements m
            WHERE m.variation_id = dp.variation_id AND m.created_at < dd.full_date + INTERVAL 1 DAY
            ORDER BY m.created_at DESC, m.id DESC LIMIT 1),
           (SELECT m.stock_before FROM db_neo_apparel.inventory_movements m
            WHERE m.variation_id = dp.variation_id ORDER BY m.created_at ASC, m.id ASC LIMIT 1),
           v.stock) AS stock_end,
         COALESCE((SELECT SUM(m.quantity) FROM db_neo_apparel.inventory_movements m
                   WHERE m.variation_id = dp.variation_id AND m.quantity > 0 AND DATE(m.created_at) = dd.full_date), 0) AS units_in,
         COALESCE((SELECT -SUM(m.quantity) FROM db_neo_apparel.inventory_movements m
                   WHERE m.variation_id = dp.variation_id AND m.quantity < 0 AND DATE(m.created_at) = dd.full_date), 0) AS units_out,
         COALESCE((SELECT -SUM(m.quantity) FROM db_neo_apparel.inventory_movements m
                   WHERE m.variation_id = dp.variation_id AND m.movement_type = 'sale' AND DATE(m.created_at) = dd.full_date), 0) AS units_sold
  FROM dim_date dd
  JOIN dim_product dp ON dp.product_key > 0
  JOIN db_neo_apparel.product_variations v ON v.id = dp.variation_id
  WHERE dd.full_date BETWEEN @etl_from AND @etl_to
) t;
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------ FACT_PROCUREMENT
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_PROCUREMENT';
SET @run = LAST_INSERT_ID();
DELETE FROM fact_procurement;
INSERT INTO fact_procurement
 (po_item_id, purchase_order_id, po_number, order_date_key, expected_date_key, received_date_key, supplier_key, product_key,
  po_status, qty_ordered, qty_received, qty_accepted, unit_cost, line_total, lead_time_days, is_on_time, load_run_id)
SELECT i.id, po.id, po.po_number, CAST(DATE_FORMAT(po.order_date,'%Y%m%d') AS UNSIGNED),
       CAST(DATE_FORMAT(po.expected_delivery_date,'%Y%m%d') AS UNSIGNED),
       CAST(DATE_FORMAT(po.received_date,'%Y%m%d') AS UNSIGNED),
       ds.supplier_key, COALESCE(dp.product_key, 0), po.status,
       i.quantity_ordered, i.quantity_received, i.quantity_accepted, i.unit_cost, i.line_total,
       DATEDIFF(po.received_date, po.order_date),
       CASE WHEN po.received_date IS NULL OR po.expected_delivery_date IS NULL THEN NULL
            WHEN po.received_date <= po.expected_delivery_date THEN 1 ELSE 0 END,
       @run
FROM db_neo_apparel.supplier_purchase_order_items i
JOIN db_neo_apparel.supplier_purchase_orders po ON po.id = i.purchase_order_id
JOIN dim_supplier ds ON ds.supplier_id = po.supplier_id
LEFT JOIN dim_product dp ON dp.variation_id = i.variation_id AND dp.product_key > 0
WHERE po.status <> 'draft';
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ---------------------------------------------------------------- FACT_RETURNS
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_RETURNS';
SET @run = LAST_INSERT_ID();
DELETE FROM fact_returns;
INSERT INTO fact_returns (return_id, order_id, date_key, customer_key, status, units_returned, defective_units, refund_amount, days_to_complete, load_run_id)
SELECT r.id, r.order_id, CAST(DATE_FORMAT(r.requested_at,'%Y%m%d') AS UNSIGNED), COALESCE(c.customer_key, 0), r.status,
       COALESCE(ri.units, 0), COALESCE(ri.bad_units, 0), COALESCE(rf.amount, 0),
       DATEDIFF(r.completed_at, r.requested_at), @run
FROM db_neo_apparel.returns r
LEFT JOIN dim_customer c ON c.user_id = r.user_id
LEFT JOIN (SELECT return_id, SUM(quantity) AS units, SUM(IF(condition_status <> 'good', quantity, 0)) AS bad_units
           FROM db_neo_apparel.return_items GROUP BY return_id) ri ON ri.return_id = r.id
LEFT JOIN (SELECT return_id, SUM(amount) AS amount FROM db_neo_apparel.refunds WHERE status = 'success' GROUP BY return_id) rf ON rf.return_id = r.id;
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ---------------------------------------------------------------- FACT_REVIEWS
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_REVIEWS';
SET @run = LAST_INSERT_ID();
DELETE FROM fact_reviews;
INSERT INTO fact_reviews (review_id, date_key, product_id, customer_key, rating, has_comment, is_verified_purchase, load_run_id)
SELECT pr.id, CAST(DATE_FORMAT(pr.created_at,'%Y%m%d') AS UNSIGNED), pr.product_id, COALESCE(c.customer_key, 0), pr.rating,
       IF(pr.review IS NULL OR pr.review = '', 0, 1), IF(pr.order_item_id IS NULL, 0, 1), @run
FROM db_neo_apparel.product_reviews pr
LEFT JOIN dim_customer c ON c.user_id = pr.user_id
WHERE pr.status = 'published';
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------- FACT_OPS_DAILY
-- Posisi akhir hari direkonstruksi dari created_at / completed_at / updated_at (pendekatan: tugas dibatalkan tidak dihitung).
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_OPS_DAILY';
SET @run = LAST_INSERT_ID();
DELETE FROM fact_ops_daily;
INSERT INTO fact_ops_daily
 (date_key, tasks_created, tasks_completed, tasks_completed_ontime, tasks_open, tasks_overdue_open,
  approvals_pending, approvals_decided, documents_created, load_run_id)
SELECT dd.date_key,
  (SELECT COUNT(*) FROM db_neo_apparel.tasks t WHERE DATE(t.created_at) = dd.full_date),
  (SELECT COUNT(*) FROM db_neo_apparel.tasks t WHERE t.completed_at IS NOT NULL AND DATE(t.completed_at) = dd.full_date),
  (SELECT COUNT(*) FROM db_neo_apparel.tasks t WHERE t.completed_at IS NOT NULL AND DATE(t.completed_at) = dd.full_date
                                                  AND (t.due_date IS NULL OR t.completed_at <= t.due_date)),
  (SELECT COUNT(*) FROM db_neo_apparel.tasks t WHERE t.created_at < dd.full_date + INTERVAL 1 DAY AND t.status <> 'cancelled'
                                                  AND (t.completed_at IS NULL OR t.completed_at >= dd.full_date + INTERVAL 1 DAY)),
  (SELECT COUNT(*) FROM db_neo_apparel.tasks t WHERE t.created_at < dd.full_date + INTERVAL 1 DAY AND t.status <> 'cancelled'
                                                  AND (t.completed_at IS NULL OR t.completed_at >= dd.full_date + INTERVAL 1 DAY)
                                                  AND t.due_date IS NOT NULL AND t.due_date < dd.full_date + INTERVAL 1 DAY),
  (SELECT COUNT(*) FROM db_neo_apparel.approvals a WHERE a.created_at < dd.full_date + INTERVAL 1 DAY
                                                      AND (a.status = 'pending' OR a.updated_at >= dd.full_date + INTERVAL 1 DAY)),
  (SELECT COUNT(*) FROM db_neo_apparel.approvals a WHERE a.status <> 'pending' AND DATE(a.updated_at) = dd.full_date),
  (SELECT COUNT(*) FROM db_neo_apparel.documents d WHERE DATE(d.created_at) = dd.full_date),
  @run
FROM dim_date dd WHERE dd.full_date BETWEEN @etl_from AND @etl_to;
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------ FACT_ES_SNAPSHOT
-- Foto hari ini saja (riwayat tumbuh dari eksekusi harian/ per 30 menit).
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_ES_SNAPSHOT';
SET @run = LAST_INSERT_ID();
INSERT INTO fact_es_snapshot (date_key, domain, severity, open_count, new_count, resolved_count, avg_certainty, load_run_id)
SELECT CAST(DATE_FORMAT(CURDATE(),'%Y%m%d') AS UNSIGNED), domain, severity,
       SUM(status IN ('open','acknowledged','in_progress')), SUM(DATE(created_at) = CURDATE()),
       SUM(resolved_at IS NOT NULL AND DATE(resolved_at) = CURDATE()), AVG(certainty), @run
FROM db_neo_apparel.es_inferences GROUP BY domain, severity
ON DUPLICATE KEY UPDATE open_count = VALUES(open_count), new_count = VALUES(new_count), resolved_count = VALUES(resolved_count),
    avg_certainty = VALUES(avg_certainty), load_run_id = VALUES(load_run_id);
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ------------------------------------------------------------- FACT_KMS_DAILY
INSERT INTO eis_etl_runs (job_id, triggered_by) SELECT id, 'manual' FROM eis_etl_jobs WHERE job_code = 'FACT_KMS_DAILY';
SET @run = LAST_INSERT_ID();
DELETE FROM fact_kms_daily;
INSERT INTO fact_kms_daily (date_key, articles_published_total, articles_published_new, requests_open, requests_fulfilled, knowledge_views, load_run_id)
SELECT dd.date_key,
  (SELECT COUNT(*) FROM db_neo_apparel_kms.kms_knowledge_items k WHERE k.status = 'published' AND k.published_at < dd.full_date + INTERVAL 1 DAY),
  (SELECT COUNT(*) FROM db_neo_apparel_kms.kms_knowledge_items k WHERE k.status = 'published' AND DATE(k.published_at) = dd.full_date),
  (SELECT COUNT(*) FROM db_neo_apparel_kms.kms_knowledge_requests r WHERE r.created_at < dd.full_date + INTERVAL 1 DAY
                                                                      AND (r.status IN ('open','in_progress') OR (r.status = 'fulfilled' AND r.updated_at >= dd.full_date + INTERVAL 1 DAY))),
  (SELECT COUNT(*) FROM db_neo_apparel_kms.kms_knowledge_requests r WHERE r.status = 'fulfilled' AND DATE(r.updated_at) = dd.full_date),
  (SELECT COUNT(*) FROM db_neo_apparel_kms.kms_access_logs l WHERE l.action = 'view' AND DATE(l.created_at) = dd.full_date),
  @run
FROM dim_date dd WHERE dd.full_date BETWEEN @etl_from AND @etl_to;
SET @n = ROW_COUNT();
UPDATE eis_etl_runs SET finished_at = NOW(), status = 'success', rows_read = @n, rows_written = @n WHERE id = @run;

-- ---------------------------------------------------------------- Ringkasan
SELECT 'dim_product' AS tabel, COUNT(*) AS baris FROM dim_product UNION ALL
SELECT 'dim_customer', COUNT(*) FROM dim_customer UNION ALL
SELECT 'dim_geography', COUNT(*) FROM dim_geography UNION ALL
SELECT 'dim_supplier', COUNT(*) FROM dim_supplier UNION ALL
SELECT 'fact_orders', COUNT(*) FROM fact_orders UNION ALL
SELECT 'fact_sales_item', COUNT(*) FROM fact_sales_item UNION ALL
SELECT 'fact_inventory_daily', COUNT(*) FROM fact_inventory_daily UNION ALL
SELECT 'fact_procurement', COUNT(*) FROM fact_procurement UNION ALL
SELECT 'fact_returns', COUNT(*) FROM fact_returns UNION ALL
SELECT 'fact_reviews', COUNT(*) FROM fact_reviews UNION ALL
SELECT 'fact_ops_daily', COUNT(*) FROM fact_ops_daily UNION ALL
SELECT 'fact_es_snapshot', COUNT(*) FROM fact_es_snapshot UNION ALL
SELECT 'fact_kms_daily', COUNT(*) FROM fact_kms_daily;
