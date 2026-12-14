-- ============================================================
-- MIGRASI 10 — OAS v2.7
-- Preferensi notifikasi + antrean email, tag & retensi dokumen,
-- absensi, dan cuti. Aman dijalankan ulang.
-- ============================================================

CREATE TABLE IF NOT EXISTS notification_prefs (
  user_id INT UNSIGNED NOT NULL,
  type    VARCHAR(30) NOT NULL,
  in_app  TINYINT(1) NOT NULL DEFAULT 1,
  email   TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, type),
  CONSTRAINT fk_nprefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS email_outbox (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED DEFAULT NULL,
  to_email   VARCHAR(190) NOT NULL,
  subject    VARCHAR(250) NOT NULL,
  body       TEXT NOT NULL,
  status     ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  error      VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at    DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_outbox_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------- DOKUMEN: TAG + RETENSI ----------
CREATE TABLE IF NOT EXISTS document_tags (
  document_id BIGINT UNSIGNED NOT NULL,
  tag         VARCHAR(30) NOT NULL,
  PRIMARY KEY (document_id, tag),
  KEY idx_doctag_tag (tag),
  CONSTRAINT fk_doctag_doc FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
ALTER TABLE documents ADD COLUMN IF NOT EXISTS retention_until DATE DEFAULT NULL;
ALTER TABLE documents ADD COLUMN IF NOT EXISTS retention_notified TINYINT(1) NOT NULL DEFAULT 0;

-- ---------- ABSENSI ----------
CREATE TABLE IF NOT EXISTS attendance (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  work_date  DATE NOT NULL,
  clock_in   DATETIME NOT NULL,
  clock_out  DATETIME DEFAULT NULL,
  note       VARCHAR(200) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attendance_day (user_id, work_date),
  KEY idx_attendance_date (work_date),
  CONSTRAINT fk_attendance_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------- CUTI ----------
CREATE TABLE IF NOT EXISTS leave_requests (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id       INT UNSIGNED NOT NULL,
  kind          ENUM('annual','sick','other') NOT NULL DEFAULT 'annual',
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  days          SMALLINT UNSIGNED NOT NULL,
  reason        VARCHAR(300) DEFAULT NULL,
  status        ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  decided_by    INT UNSIGNED DEFAULT NULL,
  decided_at    DATETIME DEFAULT NULL,
  decision_note VARCHAR(300) DEFAULT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_leave_user (user_id, start_date),
  KEY idx_leave_status (status, start_date),
  CONSTRAINT fk_leave_user    FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_leave_decider FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
