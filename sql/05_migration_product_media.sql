-- Migrasi untuk database yang sudah berjalan (tanpa menghapus data): foto produk & foto ulasan.
-- Jalankan sekali: mysql -u root < sql/05_migration_product_media.sql
SET NAMES utf8mb4;
USE `db_neo_apparel`;

-- ============================================================================
-- MEDIA PRODUK & ULASAN (foto)
-- file_key = jalur relatif di folder uploads/ tanpa varian/ekstensi, mis. products/12/a1b2c3d4e5f60718
-- Varian file: <file_key>_sm.webp, _md.webp, _lg.webp (dibuat image_lib.php)
-- ============================================================================
CREATE TABLE IF NOT EXISTS `product_images` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `color` varchar(60) DEFAULT NULL COMMENT 'NULL = berlaku untuk semua warna; selain itu cocok dengan product_variations.color',
  `file_key` varchar(120) NOT NULL,
  `width` smallint(5) unsigned NOT NULL DEFAULT 0,
  `height` smallint(5) unsigned NOT NULL DEFAULT 0,
  `bytes` int(10) unsigned NOT NULL DEFAULT 0,
  `dominant_color` char(7) DEFAULT NULL COMMENT 'warna rata-rata untuk placeholder saat memuat',
  `alt_text` varchar(160) DEFAULT NULL,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_images_key` (`file_key`),
  KEY `idx_product_images_product` (`product_id`,`sort_order`),
  KEY `idx_product_images_color` (`product_id`,`color`),
  CONSTRAINT `fk_product_images_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `review_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `review_id` bigint(20) unsigned NOT NULL,
  `file_key` varchar(120) NOT NULL,
  `width` smallint(5) unsigned NOT NULL DEFAULT 0,
  `height` smallint(5) unsigned NOT NULL DEFAULT 0,
  `bytes` int(10) unsigned NOT NULL DEFAULT 0,
  `dominant_color` char(7) DEFAULT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `reject_reason` varchar(200) DEFAULT NULL,
  `moderated_by` int(10) unsigned DEFAULT NULL,
  `moderated_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_review_images_key` (`file_key`),
  KEY `idx_review_images_review` (`review_id`),
  KEY `idx_review_images_status` (`status`,`created_at`),
  CONSTRAINT `fk_review_images_review` FOREIGN KEY (`review_id`) REFERENCES `product_reviews` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
