-- Layanan knowledge request: catatan penyelesaian/penolakan dan waktu selesai
USE db_neo_apparel_kms;
ALTER TABLE `kms_knowledge_requests`
  ADD COLUMN IF NOT EXISTS `resolution_note` varchar(500) DEFAULT NULL AFTER `resolved_knowledge_id`,
  ADD COLUMN IF NOT EXISTS `resolved_at` datetime DEFAULT NULL AFTER `resolution_note`;
