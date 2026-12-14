-- Neo Apparel v2.8 — DSS pemilihan supplier: tautan evaluasi→PO, jejak pembatalan/penerbitan PO.
-- Aman dijalankan ulang. Jalankan pada db_neo_apparel.
ALTER TABLE supplier_purchase_orders
  ADD COLUMN IF NOT EXISTS evaluation_id BIGINT(20) NULL AFTER supplier_id,
  ADD COLUMN IF NOT EXISTS ordered_by INT(10) UNSIGNED NULL AFTER created_by,
  ADD COLUMN IF NOT EXISTS ordered_at DATETIME NULL AFTER ordered_by,
  ADD INDEX IF NOT EXISTS idx_supplier_po_evaluation (evaluation_id);

ALTER TABLE dss_evaluations
  ADD COLUMN IF NOT EXISTS cancelled_by INT(10) UNSIGNED NULL AFTER approved_at,
  ADD COLUMN IF NOT EXISTS cancelled_at DATETIME NULL AFTER cancelled_by,
  ADD COLUMN IF NOT EXISTS cancel_reason VARCHAR(500) NULL AFTER cancelled_at;
