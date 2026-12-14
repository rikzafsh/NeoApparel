-- Perbaikan OAS: alasan pembatalan pesanan, waktu keputusan approval, komentar tugas
USE db_neo_apparel;
ALTER TABLE `orders`    ADD COLUMN IF NOT EXISTS `cancel_reason` varchar(255) DEFAULT NULL AFTER `notes`;
ALTER TABLE `approvals` ADD COLUMN IF NOT EXISTS `decided_at` datetime DEFAULT NULL AFTER `comments`;
CREATE TABLE IF NOT EXISTS `task_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `task_id` bigint(20) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `body` varchar(1000) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_task_comments_task` (`task_id`,`created_at`),
  CONSTRAINT `fk_task_comments_task` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_task_comments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Izinkan pengajuan ulang ke approver yang sama (riwayat keputusan dipertahankan)
ALTER TABLE `approvals` DROP INDEX `uq_document_approver`, ADD KEY `idx_approvals_doc_approver` (`document_id`,`approver_id`);
