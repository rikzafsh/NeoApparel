-- Laporan bulanan MIS: arsip snapshot dan permintaan laporan
USE db_neo_apparel;
CREATE TABLE IF NOT EXISTS `monthly_reports` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `period_month` date NOT NULL COMMENT 'tanggal 1 pada bulan laporan',
  `source` enum('manual','request','auto') NOT NULL DEFAULT 'manual',
  `data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`data`)),
  `generated_by` int(10) unsigned DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_monthly_reports_period` (`period_month`,`created_at`),
  CONSTRAINT `fk_monthly_reports_user` FOREIGN KEY (`generated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `report_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `requester_id` int(10) unsigned NOT NULL,
  `period_month` date NOT NULL,
  `purpose` varchar(300) NOT NULL,
  `status` enum('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `decided_by` int(10) unsigned DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(300) DEFAULT NULL,
  `report_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_report_requests_status` (`status`,`created_at`),
  KEY `idx_report_requests_requester` (`requester_id`,`created_at`),
  CONSTRAINT `fk_report_requests_requester` FOREIGN KEY (`requester_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_report_requests_decider` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_report_requests_report` FOREIGN KEY (`report_id`) REFERENCES `monthly_reports` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
