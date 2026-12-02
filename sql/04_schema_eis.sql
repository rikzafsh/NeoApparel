-- ============================================================================
-- EIS (Executive Information System) - Neo Apparel
-- Database terpisah: db_neo_apparel_eis
--
-- Arsitektur  : data mart bintang (dim_* / fact_*) + lapisan eksekutif (eis_*)
-- Sumber data : db_neo_apparel (TPS, OAS, DSS, Expert System) dan db_neo_apparel_kms
-- Konvensi    : sama seperti KMS - rujukan ke tabel sumber disimpan sebagai angka
--               (user_id, order_id, ...) TANPA foreign key lintas database.
--               Foreign key hanya dipakai DI DALAM db_neo_apparel_eis.
-- ============================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

CREATE DATABASE IF NOT EXISTS `db_neo_apparel_eis` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `db_neo_apparel_eis`;

-- ============================================================================
-- A. DIMENSI
-- ============================================================================

CREATE TABLE IF NOT EXISTS `dim_date` (
  `date_key` int(10) unsigned NOT NULL COMMENT 'YYYYMMDD',
  `full_date` date NOT NULL,
  `day_of_week` tinyint(3) unsigned NOT NULL COMMENT '1=Senin ... 7=Minggu',
  `day_name` varchar(12) NOT NULL,
  `day_of_month` tinyint(3) unsigned NOT NULL,
  `week_start` date NOT NULL COMMENT 'Senin minggu tersebut',
  `iso_week` tinyint(3) unsigned NOT NULL,
  `month_num` tinyint(3) unsigned NOT NULL,
  `month_name` varchar(12) NOT NULL,
  `month_start` date NOT NULL,
  `quarter_num` tinyint(3) unsigned NOT NULL,
  `year_num` smallint(5) unsigned NOT NULL,
  `is_weekend` tinyint(1) NOT NULL DEFAULT 0,
  `is_month_end` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`date_key`),
  UNIQUE KEY `uq_dim_date_full` (`full_date`),
  KEY `idx_dim_date_month` (`month_start`),
  KEY `idx_dim_date_week` (`week_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Tingkat variasi (SKU). product_key = 0 untuk "tidak diketahui" (variasi sudah dihapus di TPS).
CREATE TABLE IF NOT EXISTS `dim_product` (
  `product_key` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `variation_id` int(10) unsigned NOT NULL COMMENT 'product_variations.id (TPS)',
  `product_id` int(10) unsigned NOT NULL COMMENT 'products.id (TPS)',
  `sku` varchar(100) NOT NULL,
  `product_name` varchar(150) NOT NULL,
  `brand_name` varchar(100) DEFAULT NULL,
  `category_name` varchar(100) NOT NULL DEFAULT 'Tanpa kategori' COMMENT 'kategori utama (alfabetis pertama)',
  `color` varchar(50) DEFAULT NULL,
  `size` varchar(20) DEFAULT NULL,
  `seller_id` int(10) unsigned DEFAULT NULL,
  `seller_name` varchar(100) DEFAULT NULL,
  `list_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `unit_cost_est` decimal(14,2) DEFAULT NULL COMMENT 'estimasi HPP: biaya PO terakhir, atau harga supplier termurah',
  `cost_basis` enum('po_last','supplier_offer','none') NOT NULL DEFAULT 'none',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`product_key`),
  UNIQUE KEY `uq_dim_product_variation` (`variation_id`),
  KEY `idx_dim_product_product` (`product_id`),
  KEY `idx_dim_product_category` (`category_name`),
  KEY `idx_dim_product_seller` (`seller_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `dim_geography` (
  `geo_key` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `city` varchar(100) NOT NULL,
  `province` varchar(100) NOT NULL,
  `country` varchar(100) NOT NULL DEFAULT 'Indonesia',
  PRIMARY KEY (`geo_key`),
  UNIQUE KEY `uq_dim_geo` (`city`,`province`,`country`),
  KEY `idx_dim_geo_province` (`province`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `dim_customer` (
  `customer_key` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL COMMENT 'users.id (TPS)',
  `customer_name` varchar(100) NOT NULL,
  `geo_key` int(10) unsigned DEFAULT NULL COMMENT 'kota pada pesanan terakhir',
  `registered_at` datetime DEFAULT NULL,
  `first_order_date` date DEFAULT NULL COMMENT 'pesanan berbayar pertama',
  `last_order_date` date DEFAULT NULL,
  `lifetime_orders` int(10) unsigned NOT NULL DEFAULT 0,
  `lifetime_value` decimal(14,2) NOT NULL DEFAULT 0.00,
  `recency_days` int(10) unsigned DEFAULT NULL,
  `segment` enum('prospect','new','repeat','loyal','at_risk','lost') NOT NULL DEFAULT 'prospect',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`customer_key`),
  UNIQUE KEY `uq_dim_customer_user` (`user_id`),
  KEY `idx_dim_customer_segment` (`segment`),
  KEY `idx_dim_customer_first_order` (`first_order_date`),
  KEY `idx_dim_customer_geo` (`geo_key`),
  CONSTRAINT `fk_dim_customer_geo` FOREIGN KEY (`geo_key`) REFERENCES `dim_geography` (`geo_key`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `dim_supplier` (
  `supplier_key` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `supplier_id` int(10) unsigned NOT NULL COMMENT 'suppliers.id (TPS/DSS)',
  `supplier_code` varchar(30) NOT NULL,
  `supplier_name` varchar(180) NOT NULL,
  `city` varchar(100) DEFAULT NULL,
  `province` varchar(100) DEFAULT NULL,
  `payment_terms_days` smallint(5) unsigned NOT NULL DEFAULT 0,
  `status` enum('active','inactive','blacklisted') NOT NULL DEFAULT 'active',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`supplier_key`),
  UNIQUE KEY `uq_dim_supplier_id` (`supplier_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `dim_payment_method` (
  `payment_method_key` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `method_code` varchar(30) NOT NULL,
  `method_label` varchar(60) NOT NULL,
  `method_group` enum('transfer','digital','card','cash','unknown') NOT NULL DEFAULT 'unknown',
  PRIMARY KEY (`payment_method_key`),
  UNIQUE KEY `uq_dim_payment_method` (`method_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `dim_courier` (
  `courier_key` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `courier_name` varchar(50) NOT NULL,
  PRIMARY KEY (`courier_key`),
  UNIQUE KEY `uq_dim_courier` (`courier_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================================
-- B. FAKTA
-- ============================================================================

-- Grain: 1 baris = 1 pesanan (TPS.orders)
CREATE TABLE IF NOT EXISTS `fact_orders` (
  `order_id` bigint(20) unsigned NOT NULL COMMENT 'orders.id (TPS)',
  `order_number` varchar(50) NOT NULL,
  `date_key` int(10) unsigned NOT NULL COMMENT 'tanggal pesanan dibuat',
  `customer_key` int(10) unsigned NOT NULL DEFAULT 0,
  `geo_key` int(10) unsigned DEFAULT NULL,
  `payment_method_key` smallint(5) unsigned DEFAULT NULL,
  `courier_key` smallint(5) unsigned DEFAULT NULL,
  `status` enum('pending','processing','shipped','completed','cancelled') NOT NULL,
  `payment_status` varchar(30) NOT NULL,
  `item_lines` int(10) unsigned NOT NULL DEFAULT 0,
  `units` int(10) unsigned NOT NULL DEFAULT 0,
  `gross_amount` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'subtotal sebelum diskon & ongkir',
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `shipping_cost` decimal(14,2) NOT NULL DEFAULT 0.00,
  `net_revenue` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'orders.total_price - konsisten dengan omzet MIS',
  `is_revenue` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'lunas & tidak dibatalkan (definisi omzet MIS)',
  `is_cancelled` tinyint(1) NOT NULL DEFAULT 0,
  `is_completed` tinyint(1) NOT NULL DEFAULT 0,
  `has_coupon` tinyint(1) NOT NULL DEFAULT 0,
  `paid_date_key` int(10) unsigned DEFAULT NULL,
  `shipped_date_key` int(10) unsigned DEFAULT NULL,
  `delivered_date_key` int(10) unsigned DEFAULT NULL,
  `hours_to_pay` decimal(10,2) DEFAULT NULL,
  `hours_to_ship` decimal(10,2) DEFAULT NULL COMMENT 'dari pembayaran sampai dikirim',
  `ship_within_sla` tinyint(1) DEFAULT NULL COMMENT '1 = <=48 jam, 0 = melanggar, NULL = belum dinilai',
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`order_id`),
  KEY `idx_fact_orders_date` (`date_key`,`is_revenue`),
  KEY `idx_fact_orders_customer` (`customer_key`),
  KEY `idx_fact_orders_geo` (`geo_key`),
  KEY `idx_fact_orders_paymethod` (`payment_method_key`),
  KEY `idx_fact_orders_status` (`status`),
  KEY `idx_fact_orders_run` (`load_run_id`),
  CONSTRAINT `fk_fact_orders_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_orders_customer` FOREIGN KEY (`customer_key`) REFERENCES `dim_customer` (`customer_key`) ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_orders_geo` FOREIGN KEY (`geo_key`) REFERENCES `dim_geography` (`geo_key`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_orders_paymethod` FOREIGN KEY (`payment_method_key`) REFERENCES `dim_payment_method` (`payment_method_key`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_orders_courier` FOREIGN KEY (`courier_key`) REFERENCES `dim_courier` (`courier_key`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: 1 baris = 1 item pesanan (TPS.order_items)
CREATE TABLE IF NOT EXISTS `fact_sales_item` (
  `order_item_id` bigint(20) unsigned NOT NULL COMMENT 'order_items.id (TPS)',
  `order_id` bigint(20) unsigned NOT NULL,
  `date_key` int(10) unsigned NOT NULL,
  `product_key` int(10) unsigned NOT NULL DEFAULT 0,
  `customer_key` int(10) unsigned NOT NULL DEFAULT 0,
  `geo_key` int(10) unsigned DEFAULT NULL,
  `quantity` int(11) NOT NULL,
  `unit_price` decimal(12,2) NOT NULL,
  `line_gross` decimal(14,2) NOT NULL COMMENT 'quantity x unit_price',
  `discount_alloc` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'diskon pesanan dialokasikan proporsional',
  `line_net` decimal(14,2) NOT NULL COMMENT 'line_gross - discount_alloc (tanpa ongkir)',
  `unit_cost` decimal(14,2) DEFAULT NULL COMMENT 'estimasi HPP saat ETL',
  `cogs` decimal(14,2) DEFAULT NULL,
  `gross_profit` decimal(14,2) DEFAULT NULL,
  `is_revenue` tinyint(1) NOT NULL DEFAULT 0,
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`order_item_id`),
  KEY `idx_fact_sales_date_product` (`date_key`,`product_key`),
  KEY `idx_fact_sales_product` (`product_key`),
  KEY `idx_fact_sales_order` (`order_id`),
  KEY `idx_fact_sales_customer` (`customer_key`),
  CONSTRAINT `fk_fact_sales_order` FOREIGN KEY (`order_id`) REFERENCES `fact_orders` (`order_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_sales_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_sales_product` FOREIGN KEY (`product_key`) REFERENCES `dim_product` (`product_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: variasi x hari (stok akhir hari, direkonstruksi dari inventory_movements)
CREATE TABLE IF NOT EXISTS `fact_inventory_daily` (
  `date_key` int(10) unsigned NOT NULL,
  `product_key` int(10) unsigned NOT NULL,
  `stock_end` int(11) NOT NULL DEFAULT 0,
  `units_in` int(11) NOT NULL DEFAULT 0 COMMENT 'purchase + restock + return + adjustment positif',
  `units_out` int(11) NOT NULL DEFAULT 0,
  `units_sold` int(11) NOT NULL DEFAULT 0,
  `stock_value_cost` decimal(16,2) DEFAULT NULL,
  `stock_value_retail` decimal(16,2) DEFAULT NULL,
  `is_stockout` tinyint(1) NOT NULL DEFAULT 0,
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`date_key`,`product_key`),
  KEY `idx_fact_inv_product` (`product_key`),
  CONSTRAINT `fk_fact_inv_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_inv_product` FOREIGN KEY (`product_key`) REFERENCES `dim_product` (`product_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: 1 baris = 1 item PO ke supplier (DSS/pengadaan)
CREATE TABLE IF NOT EXISTS `fact_procurement` (
  `po_item_id` bigint(20) unsigned NOT NULL COMMENT 'supplier_purchase_order_items.id',
  `purchase_order_id` bigint(20) unsigned NOT NULL,
  `po_number` varchar(80) NOT NULL,
  `order_date_key` int(10) unsigned NOT NULL,
  `expected_date_key` int(10) unsigned DEFAULT NULL,
  `received_date_key` int(10) unsigned DEFAULT NULL,
  `supplier_key` int(10) unsigned NOT NULL,
  `product_key` int(10) unsigned NOT NULL DEFAULT 0,
  `po_status` varchar(30) NOT NULL,
  `qty_ordered` int(10) unsigned NOT NULL DEFAULT 0,
  `qty_received` int(10) unsigned NOT NULL DEFAULT 0,
  `qty_accepted` int(10) unsigned NOT NULL DEFAULT 0,
  `unit_cost` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `lead_time_days` int(11) DEFAULT NULL COMMENT 'aktual: tanggal terima - tanggal pesan',
  `is_on_time` tinyint(1) DEFAULT NULL COMMENT 'NULL = belum diterima',
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`po_item_id`),
  KEY `idx_fact_proc_received` (`received_date_key`),
  KEY `idx_fact_proc_order` (`order_date_key`),
  KEY `idx_fact_proc_supplier` (`supplier_key`),
  KEY `idx_fact_proc_product` (`product_key`),
  CONSTRAINT `fk_fact_proc_supplier` FOREIGN KEY (`supplier_key`) REFERENCES `dim_supplier` (`supplier_key`) ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_proc_product` FOREIGN KEY (`product_key`) REFERENCES `dim_product` (`product_key`) ON UPDATE CASCADE,
  CONSTRAINT `fk_fact_proc_order_date` FOREIGN KEY (`order_date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: 1 baris = 1 permintaan retur
CREATE TABLE IF NOT EXISTS `fact_returns` (
  `return_id` bigint(20) unsigned NOT NULL COMMENT 'returns.id (TPS)',
  `order_id` bigint(20) unsigned NOT NULL,
  `date_key` int(10) unsigned NOT NULL COMMENT 'tanggal diajukan',
  `customer_key` int(10) unsigned NOT NULL DEFAULT 0,
  `status` varchar(30) NOT NULL,
  `units_returned` int(10) unsigned NOT NULL DEFAULT 0,
  `defective_units` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'kondisi damaged/defective',
  `refund_amount` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'refund berstatus success',
  `days_to_complete` int(11) DEFAULT NULL,
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`return_id`),
  KEY `idx_fact_returns_date` (`date_key`),
  KEY `idx_fact_returns_order` (`order_id`),
  KEY `idx_fact_returns_customer` (`customer_key`),
  CONSTRAINT `fk_fact_returns_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: 1 baris = 1 ulasan produk (rujukan ke produk, bukan variasi)
CREATE TABLE IF NOT EXISTS `fact_reviews` (
  `review_id` bigint(20) unsigned NOT NULL COMMENT 'product_reviews.id (TPS)',
  `date_key` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL COMMENT 'join ke dim_product.product_id (bukan unik)',
  `customer_key` int(10) unsigned NOT NULL DEFAULT 0,
  `rating` tinyint(3) unsigned NOT NULL,
  `has_comment` tinyint(1) NOT NULL DEFAULT 0,
  `is_verified_purchase` tinyint(1) NOT NULL DEFAULT 0,
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`review_id`),
  KEY `idx_fact_reviews_date` (`date_key`),
  KEY `idx_fact_reviews_product` (`product_id`),
  CONSTRAINT `fk_fact_reviews_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: 1 baris = 1 hari (OAS: tugas & persetujuan)
CREATE TABLE IF NOT EXISTS `fact_ops_daily` (
  `date_key` int(10) unsigned NOT NULL,
  `tasks_created` int(10) unsigned NOT NULL DEFAULT 0,
  `tasks_completed` int(10) unsigned NOT NULL DEFAULT 0,
  `tasks_completed_ontime` int(10) unsigned NOT NULL DEFAULT 0,
  `tasks_open` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'posisi akhir hari',
  `tasks_overdue_open` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'posisi akhir hari',
  `approvals_pending` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'posisi akhir hari',
  `approvals_decided` int(10) unsigned NOT NULL DEFAULT 0,
  `documents_created` int(10) unsigned NOT NULL DEFAULT 0,
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`date_key`),
  CONSTRAINT `fk_fact_ops_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: hari x domain x severity (foto harian temuan Expert System; tidak bisa direkonstruksi mundur)
CREATE TABLE IF NOT EXISTS `fact_es_snapshot` (
  `date_key` int(10) unsigned NOT NULL,
  `domain` varchar(10) NOT NULL COMMENT 'TPS, OAS, KMS, MIS, DSS, STYLE, CROSS',
  `severity` varchar(10) NOT NULL,
  `open_count` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'open/acknowledged/in_progress',
  `new_count` int(10) unsigned NOT NULL DEFAULT 0,
  `resolved_count` int(10) unsigned NOT NULL DEFAULT 0,
  `avg_certainty` decimal(4,3) DEFAULT NULL,
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`date_key`,`domain`,`severity`),
  KEY `idx_fact_es_severity` (`severity`,`date_key`),
  CONSTRAINT `fk_fact_es_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: 1 baris = 1 hari (KMS)
CREATE TABLE IF NOT EXISTS `fact_kms_daily` (
  `date_key` int(10) unsigned NOT NULL,
  `articles_published_total` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'kumulatif',
  `articles_published_new` int(10) unsigned NOT NULL DEFAULT 0,
  `requests_open` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'celah pengetahuan, posisi akhir hari',
  `requests_fulfilled` int(10) unsigned NOT NULL DEFAULT 0,
  `knowledge_views` int(10) unsigned NOT NULL DEFAULT 0,
  `load_run_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`date_key`),
  CONSTRAINT `fk_fact_kms_date` FOREIGN KEY (`date_key`) REFERENCES `dim_date` (`date_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================================
-- C. KERANGKA KPI (Balanced Scorecard)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `eis_perspectives` (
  `id` tinyint(3) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL,
  `name` varchar(80) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `sort_order` tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_perspective_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_kpi_definitions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `perspective_id` tinyint(3) unsigned NOT NULL,
  `source_module` enum('TPS','OAS','KMS','MIS','DSS','ES','CROSS') NOT NULL,
  `unit` enum('rupiah','count','percent','days','hours','rating','ratio') NOT NULL DEFAULT 'count',
  `direction` enum('higher_better','lower_better') NOT NULL DEFAULT 'higher_better',
  `aggregation` enum('sum','avg','last','ratio') NOT NULL DEFAULT 'sum' COMMENT 'cara menggabungkan periode harian ke bulanan',
  `compute_method` enum('sql','derived','manual') NOT NULL DEFAULT 'sql',
  `compute_sql` text DEFAULT NULL COMMENT 'SELECT ... AS v dengan parameter :d1 :d2 (date_key), :p1 :p2 (tanggal), :days',
  `derived_from` varchar(120) DEFAULT NULL COMMENT 'untuk compute_method=derived, mis. REV/TARGET',
  `default_target` decimal(18,4) DEFAULT NULL COMMENT 'target bila tidak ada baris di eis_kpi_targets',
  `green_at_pct` decimal(5,2) NOT NULL DEFAULT 100.00 COMMENT 'pencapaian >= ini = hijau',
  `amber_at_pct` decimal(5,2) NOT NULL DEFAULT 90.00 COMMENT 'pencapaian >= ini = kuning, selain itu merah',
  `drillable_by` longtext DEFAULT NULL CHECK (`drillable_by` IS NULL OR json_valid(`drillable_by`)),
  `owner_role` varchar(30) NOT NULL DEFAULT 'manager',
  `refresh_frequency` enum('realtime','hourly','daily','weekly','monthly') NOT NULL DEFAULT 'daily',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_kpi_code` (`code`),
  KEY `idx_eis_kpi_perspective` (`perspective_id`,`sort_order`),
  KEY `idx_eis_kpi_source` (`source_module`),
  CONSTRAINT `fk_eis_kpi_perspective` FOREIGN KEY (`perspective_id`) REFERENCES `eis_perspectives` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_kpi_targets` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `kpi_id` int(10) unsigned NOT NULL,
  `period_type` enum('day','week','month','quarter','year') NOT NULL DEFAULT 'month',
  `period_start` date NOT NULL,
  `target_value` decimal(18,4) NOT NULL,
  `stretch_value` decimal(18,4) DEFAULT NULL,
  `source` enum('manual','sales_targets','import') NOT NULL DEFAULT 'manual',
  `created_by_user_id` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_target` (`kpi_id`,`period_type`,`period_start`),
  CONSTRAINT `fk_eis_target_kpi` FOREIGN KEY (`kpi_id`) REFERENCES `eis_kpi_definitions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Grain: KPI x periode x irisan (slice). slice_type='all' = angka total perusahaan.
CREATE TABLE IF NOT EXISTS `eis_kpi_snapshots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kpi_id` int(10) unsigned NOT NULL,
  `period_type` enum('day','week','month','quarter','year') NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `slice_type` varchar(30) NOT NULL DEFAULT 'all' COMMENT 'all | category | province | supplier | ...',
  `slice_key` varchar(100) NOT NULL DEFAULT '',
  `actual_value` decimal(18,4) DEFAULT NULL,
  `target_value` decimal(18,4) DEFAULT NULL,
  `attainment_pct` decimal(9,2) DEFAULT NULL,
  `status` enum('green','amber','red','none') NOT NULL DEFAULT 'none',
  `prev_value` decimal(18,4) DEFAULT NULL COMMENT 'periode sebelumnya',
  `delta_pct` decimal(9,2) DEFAULT NULL,
  `yoy_value` decimal(18,4) DEFAULT NULL,
  `run_id` bigint(20) unsigned DEFAULT NULL,
  `computed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_snapshot` (`kpi_id`,`period_type`,`period_start`,`slice_type`,`slice_key`),
  KEY `idx_eis_snapshot_period` (`period_type`,`period_start`),
  KEY `idx_eis_snapshot_status` (`status`,`period_type`,`period_start`),
  KEY `idx_eis_snapshot_run` (`run_id`),
  CONSTRAINT `fk_eis_snapshot_kpi` FOREIGN KEY (`kpi_id`) REFERENCES `eis_kpi_definitions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================================
-- D. STRATEGI: SASARAN & INISIATIF
-- ============================================================================

CREATE TABLE IF NOT EXISTS `eis_objectives` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) NOT NULL,
  `perspective_id` tinyint(3) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `owner_user_id` int(10) unsigned DEFAULT NULL COMMENT 'users.id (TPS)',
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `status` enum('draft','active','achieved','cancelled') NOT NULL DEFAULT 'draft',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_objective_code` (`code`),
  KEY `idx_eis_objective_perspective` (`perspective_id`),
  KEY `idx_eis_objective_status` (`status`,`end_date`),
  CONSTRAINT `fk_eis_objective_perspective` FOREIGN KEY (`perspective_id`) REFERENCES `eis_perspectives` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_objective_kpis` (
  `objective_id` int(10) unsigned NOT NULL,
  `kpi_id` int(10) unsigned NOT NULL,
  `weight_pct` decimal(5,2) NOT NULL DEFAULT 100.00,
  PRIMARY KEY (`objective_id`,`kpi_id`),
  KEY `idx_eis_objkpi_kpi` (`kpi_id`),
  CONSTRAINT `fk_eis_objkpi_objective` FOREIGN KEY (`objective_id`) REFERENCES `eis_objectives` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_eis_objkpi_kpi` FOREIGN KEY (`kpi_id`) REFERENCES `eis_kpi_definitions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Inisiatif dapat ditautkan ke tugas OAS, artikel KMS, atau temuan Expert System
CREATE TABLE IF NOT EXISTS `eis_initiatives` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `objective_id` int(10) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `owner_user_id` int(10) unsigned DEFAULT NULL,
  `status` enum('planned','in_progress','done','blocked','cancelled') NOT NULL DEFAULT 'planned',
  `progress_pct` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `start_date` date DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `budget_amount` decimal(14,2) DEFAULT NULL,
  `oas_task_id` bigint(20) unsigned DEFAULT NULL,
  `kms_knowledge_id` bigint(20) unsigned DEFAULT NULL,
  `es_inference_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_eis_initiative_objective` (`objective_id`),
  KEY `idx_eis_initiative_status` (`status`,`due_date`),
  CONSTRAINT `fk_eis_initiative_objective` FOREIGN KEY (`objective_id`) REFERENCES `eis_objectives` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================================
-- E. PRESENTASI EKSEKUTIF
-- ============================================================================

CREATE TABLE IF NOT EXISTS `eis_dashboards` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `title` varchar(120) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_dashboard_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Peran yang boleh melihat dashboard (nama peran sama dengan roles.name di TPS)
CREATE TABLE IF NOT EXISTS `eis_dashboard_roles` (
  `dashboard_id` int(10) unsigned NOT NULL,
  `role_name` varchar(50) NOT NULL,
  PRIMARY KEY (`dashboard_id`,`role_name`),
  CONSTRAINT `fk_eis_dashrole_dashboard` FOREIGN KEY (`dashboard_id`) REFERENCES `eis_dashboards` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_dashboard_widgets` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `dashboard_id` int(10) unsigned NOT NULL,
  `widget_type` enum('kpi_card','trend_line','bar','donut','table','gauge','scorecard','alert_list','briefing','initiative_list') NOT NULL,
  `title` varchar(120) DEFAULT NULL,
  `kpi_id` int(10) unsigned DEFAULT NULL,
  `config` longtext DEFAULT NULL CHECK (`config` IS NULL OR json_valid(`config`)),
  `row_no` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `col_no` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `col_span` tinyint(3) unsigned NOT NULL DEFAULT 3 COMMENT 'grid 12 kolom',
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_eis_widget_dashboard` (`dashboard_id`,`sort_order`),
  KEY `idx_eis_widget_kpi` (`kpi_id`),
  CONSTRAINT `fk_eis_widget_dashboard` FOREIGN KEY (`dashboard_id`) REFERENCES `eis_dashboards` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_eis_widget_kpi` FOREIGN KEY (`kpi_id`) REFERENCES `eis_kpi_definitions` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_user_prefs` (
  `user_id` int(10) unsigned NOT NULL COMMENT 'users.id (TPS)',
  `default_dashboard_id` int(10) unsigned DEFAULT NULL,
  `default_period` enum('day','week','month','quarter','year') NOT NULL DEFAULT 'month',
  `digest_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`),
  KEY `idx_eis_prefs_dashboard` (`default_dashboard_id`),
  CONSTRAINT `fk_eis_prefs_dashboard` FOREIGN KEY (`default_dashboard_id`) REFERENCES `eis_dashboards` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_user_favorites` (
  `user_id` int(10) unsigned NOT NULL,
  `kpi_id` int(10) unsigned NOT NULL,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`,`kpi_id`),
  KEY `idx_eis_fav_kpi` (`kpi_id`),
  CONSTRAINT `fk_eis_fav_kpi` FOREIGN KEY (`kpi_id`) REFERENCES `eis_kpi_definitions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Catatan eksekutif pada grafik/KPI (mis. "lonjakan karena kampanye 11.11")
CREATE TABLE IF NOT EXISTS `eis_annotations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kpi_id` int(10) unsigned DEFAULT NULL COMMENT 'NULL = catatan umum perusahaan',
  `annotation_date` date NOT NULL,
  `note` varchar(500) NOT NULL,
  `visibility` enum('management','all_staff') NOT NULL DEFAULT 'management',
  `created_by_user_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_eis_annotation_kpi_date` (`kpi_id`,`annotation_date`),
  CONSTRAINT `fk_eis_annotation_kpi` FOREIGN KEY (`kpi_id`) REFERENCES `eis_kpi_definitions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Ringkasan eksekutif berkala (harian/mingguan/bulanan)
CREATE TABLE IF NOT EXISTS `eis_briefings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `period_type` enum('day','week','month','quarter') NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `title` varchar(200) NOT NULL,
  `summary_text` text NOT NULL,
  `highlights` longtext DEFAULT NULL CHECK (`highlights` IS NULL OR json_valid(`highlights`)),
  `risks` longtext DEFAULT NULL CHECK (`risks` IS NULL OR json_valid(`risks`)),
  `generated_by` enum('system','manual') NOT NULL DEFAULT 'system',
  `status` enum('draft','published') NOT NULL DEFAULT 'draft',
  `created_by_user_id` int(10) unsigned DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_briefing_period` (`period_type`,`period_start`,`generated_by`),
  KEY `idx_eis_briefing_status` (`status`,`period_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Peringatan eksekutif: gabungan pelanggaran KPI, temuan Expert System, dan masalah kualitas data
CREATE TABLE IF NOT EXISTS `eis_alerts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fingerprint` char(40) NOT NULL COMMENT 'sha1(source_type|source_ref|kpi_id|periode) agar idempoten',
  `source_type` enum('kpi','es_inference','data_quality','manual') NOT NULL,
  `source_ref` bigint(20) unsigned DEFAULT NULL COMMENT 'es_inferences.id / dq result id / snapshot id',
  `kpi_id` int(10) unsigned DEFAULT NULL,
  `severity` enum('info','warning','high','critical') NOT NULL DEFAULT 'warning',
  `title` varchar(255) NOT NULL,
  `message` text DEFAULT NULL,
  `status` enum('open','acknowledged','resolved','dismissed') NOT NULL DEFAULT 'open',
  `raised_at` datetime NOT NULL DEFAULT current_timestamp(),
  `acknowledged_by_user_id` int(10) unsigned DEFAULT NULL,
  `acknowledged_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolution_note` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_alert_fingerprint` (`fingerprint`),
  KEY `idx_eis_alert_status` (`status`,`severity`,`raised_at`),
  KEY `idx_eis_alert_kpi` (`kpi_id`),
  CONSTRAINT `fk_eis_alert_kpi` FOREIGN KEY (`kpi_id`) REFERENCES `eis_kpi_definitions` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Jejak akses eksekutif (siapa melihat/mengunduh apa)
CREATE TABLE IF NOT EXISTS `eis_access_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `dashboard_id` int(10) unsigned DEFAULT NULL,
  `kpi_id` int(10) unsigned DEFAULT NULL,
  `action` enum('view','drill','export','annotate') NOT NULL DEFAULT 'view',
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_eis_access_user` (`user_id`,`created_at`),
  KEY `idx_eis_access_dashboard` (`dashboard_id`),
  KEY `idx_eis_access_kpi` (`kpi_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================================
-- F. TATA KELOLA ETL & KUALITAS DATA
-- ============================================================================

CREATE TABLE IF NOT EXISTS `eis_etl_jobs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `job_code` varchar(40) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `source_module` enum('TPS','OAS','KMS','DSS','ES','SYSTEM') NOT NULL,
  `target_table` varchar(60) NOT NULL,
  `load_type` enum('full','incremental','snapshot') NOT NULL DEFAULT 'incremental',
  `run_order` smallint(5) unsigned NOT NULL DEFAULT 100 COMMENT 'dimensi dulu, fakta kemudian, KPI terakhir',
  `schedule_cron` varchar(60) DEFAULT NULL,
  `watermark_value` varchar(60) DEFAULT NULL COMMENT 'mis. updated_at terbesar yang sudah dimuat',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_etl_job_code` (`job_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_etl_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_id` int(10) unsigned NOT NULL,
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `finished_at` datetime DEFAULT NULL,
  `status` enum('running','success','partial','failed') NOT NULL DEFAULT 'running',
  `triggered_by` enum('cron','manual','event') NOT NULL DEFAULT 'cron',
  `window_start` datetime DEFAULT NULL,
  `window_end` datetime DEFAULT NULL,
  `rows_read` int(10) unsigned NOT NULL DEFAULT 0,
  `rows_written` int(10) unsigned NOT NULL DEFAULT 0,
  `rows_rejected` int(10) unsigned NOT NULL DEFAULT 0,
  `error_message` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_eis_etl_run_job` (`job_id`,`started_at`),
  KEY `idx_eis_etl_run_status` (`status`),
  CONSTRAINT `fk_eis_etl_run_job` FOREIGN KEY (`job_id`) REFERENCES `eis_etl_jobs` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_dq_rules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `rule_code` varchar(40) NOT NULL,
  `description` varchar(255) NOT NULL,
  `target_table` varchar(60) NOT NULL,
  `check_sql` text NOT NULL COMMENT 'SELECT yang mengembalikan 1 angka: jumlah pelanggaran (0 = lulus)',
  `tolerance` decimal(14,4) NOT NULL DEFAULT 0 COMMENT 'pelanggaran <= toleransi dianggap lulus',
  `severity` enum('info','warning','high','critical') NOT NULL DEFAULT 'warning',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_eis_dq_rule_code` (`rule_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `eis_dq_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `rule_id` int(10) unsigned NOT NULL,
  `run_id` bigint(20) unsigned DEFAULT NULL,
  `violations` decimal(18,4) NOT NULL DEFAULT 0,
  `status` enum('pass','fail') NOT NULL,
  `checked_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_eis_dq_result_rule` (`rule_id`,`checked_at`),
  KEY `idx_eis_dq_result_status` (`status`,`checked_at`),
  CONSTRAINT `fk_eis_dq_result_rule` FOREIGN KEY (`rule_id`) REFERENCES `eis_dq_rules` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ============================================================================
-- G. VIEW UNTUK LAYAR EKSEKUTIF
-- ============================================================================

-- Scorecard: snapshot bulanan terbaru per KPI (total perusahaan)
CREATE OR REPLACE VIEW `v_eis_scorecard` AS
SELECT p.code AS perspective_code, p.name AS perspective_name, p.sort_order AS perspective_order,
       k.id AS kpi_id, k.code AS kpi_code, k.name AS kpi_name, k.unit, k.direction, k.sort_order AS kpi_order,
       s.period_start, s.period_end, s.actual_value, s.target_value, s.attainment_pct, s.status,
       s.prev_value, s.delta_pct
FROM eis_kpi_definitions k
JOIN eis_perspectives p ON p.id = k.perspective_id
LEFT JOIN eis_kpi_snapshots s
  ON s.kpi_id = k.id AND s.period_type = 'month' AND s.slice_type = 'all' AND s.slice_key = ''
 AND s.period_start = (SELECT MAX(s2.period_start) FROM eis_kpi_snapshots s2
                       WHERE s2.kpi_id = k.id AND s2.period_type = 'month' AND s2.slice_type = 'all' AND s2.slice_key = '')
WHERE k.is_active = 1;

-- Omzet harian + 7 hari bergerak (tren utama dashboard)
CREATE OR REPLACE VIEW `v_eis_daily_revenue` AS
SELECT d.full_date, d.date_key,
       COUNT(CASE WHEN f.is_revenue = 1 THEN 1 END) AS orders_paid,
       COALESCE(SUM(CASE WHEN f.is_revenue = 1 THEN f.net_revenue END), 0) AS revenue,
       COALESCE(SUM(CASE WHEN f.is_revenue = 1 THEN f.units END), 0) AS units
FROM dim_date d
LEFT JOIN fact_orders f ON f.date_key = d.date_key
WHERE d.full_date <= CURDATE()
GROUP BY d.full_date, d.date_key;

-- Omzet & margin per kategori per bulan
CREATE OR REPLACE VIEW `v_eis_category_monthly` AS
SELECT d.month_start, p.category_name,
       SUM(s.quantity) AS units, SUM(s.line_net) AS merchandise_net,
       SUM(s.gross_profit) AS gross_profit,
       ROUND(100 * SUM(s.gross_profit) / NULLIF(SUM(CASE WHEN s.gross_profit IS NOT NULL THEN s.line_net END), 0), 2) AS gross_margin_pct
FROM fact_sales_item s
JOIN dim_date d ON d.date_key = s.date_key
JOIN dim_product p ON p.product_key = s.product_key
WHERE s.is_revenue = 1
GROUP BY d.month_start, p.category_name;

-- Peringatan aktif untuk widget "perlu perhatian"
CREATE OR REPLACE VIEW `v_eis_open_alerts` AS
SELECT a.id, a.severity, a.source_type, a.title, a.message, a.raised_at, k.code AS kpi_code
FROM eis_alerts a LEFT JOIN eis_kpi_definitions k ON k.id = a.kpi_id
WHERE a.status IN ('open','acknowledged');

SET FOREIGN_KEY_CHECKS = 1;
