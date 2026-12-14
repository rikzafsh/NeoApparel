-- ============================================================
-- MIGRASI 09 — OAS v2.6
-- Pengumuman, pesan internal (last_read), kalender, persetujuan
-- bertingkat + delegasi, versi/kategori dokumen, tugas berulang.
-- Aman dijalankan ulang (IF NOT EXISTS).
-- ============================================================

-- ---------- PENGUMUMAN ----------
CREATE TABLE IF NOT EXISTS announcements (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  author_id   INT UNSIGNED NOT NULL,
  title       VARCHAR(200) NOT NULL,
  body        TEXT NOT NULL,
  pinned      TINYINT(1) NOT NULL DEFAULT 0,
  expires_at  DATETIME DEFAULT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ann_created (created_at),
  CONSTRAINT fk_ann_author FOREIGN KEY (author_id) REFERENCES users(id) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS announcement_reads (
  announcement_id BIGINT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  read_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (announcement_id, user_id),
  CONSTRAINT fk_annr_ann  FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_annr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------- PESAN INTERNAL ----------
ALTER TABLE conversation_participants ADD COLUMN IF NOT EXISTS last_read_id BIGINT UNSIGNED DEFAULT NULL;

-- ---------- KALENDER ----------
CREATE TABLE IF NOT EXISTS calendar_events (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  creator_id     INT UNSIGNED NOT NULL,
  title          VARCHAR(200) NOT NULL,
  description    TEXT DEFAULT NULL,
  location       VARCHAR(200) DEFAULT NULL,
  kind           ENUM('meeting','reminder','deadline','other') NOT NULL DEFAULT 'meeting',
  start_at       DATETIME NOT NULL,
  end_at         DATETIME NOT NULL,
  all_day        TINYINT(1) NOT NULL DEFAULT 0,
  visibility     ENUM('team','private') NOT NULL DEFAULT 'team',
  remind_minutes INT UNSIGNED DEFAULT NULL,
  reminded_at    DATETIME DEFAULT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_cal_start (start_at),
  KEY idx_cal_creator (creator_id),
  CONSTRAINT fk_cal_creator FOREIGN KEY (creator_id) REFERENCES users(id) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS calendar_attendees (
  event_id  BIGINT UNSIGNED NOT NULL,
  user_id   INT UNSIGNED NOT NULL,
  response  ENUM('pending','yes','no') NOT NULL DEFAULT 'pending',
  PRIMARY KEY (event_id, user_id),
  CONSTRAINT fk_cala_event FOREIGN KEY (event_id) REFERENCES calendar_events(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_cala_user  FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------- PERSETUJUAN BERTINGKAT + DELEGASI ----------
ALTER TABLE approvals MODIFY COLUMN status ENUM('waiting','pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending';
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS step TINYINT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS delegated_from INT UNSIGNED DEFAULT NULL;
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS due_at DATETIME DEFAULT NULL;
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS reminded_at DATETIME DEFAULT NULL;
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS escalated_at DATETIME DEFAULT NULL;

CREATE TABLE IF NOT EXISTS approval_delegations (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  delegate_id INT UNSIGNED NOT NULL,
  start_date  DATE NOT NULL,
  end_date    DATE NOT NULL,
  note        VARCHAR(200) DEFAULT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_deleg_user (user_id, start_date, end_date),
  CONSTRAINT fk_deleg_user     FOREIGN KEY (user_id)     REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_deleg_delegate FOREIGN KEY (delegate_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------- DOKUMEN: KATEGORI + VERSI ----------
-- Baris documents selalu versi TERBARU; versi lama dipindah ke document_versions.
ALTER TABLE documents ADD COLUMN IF NOT EXISTS category VARCHAR(40) NOT NULL DEFAULT 'Umum';
ALTER TABLE documents ADD COLUMN IF NOT EXISTS version_no INT UNSIGNED NOT NULL DEFAULT 1;

CREATE TABLE IF NOT EXISTS document_versions (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  document_id BIGINT UNSIGNED NOT NULL,
  version_no  INT UNSIGNED NOT NULL,
  file_path   VARCHAR(500) NOT NULL,
  file_name   VARCHAR(255) DEFAULT NULL,
  mime_type   VARCHAR(100) DEFAULT NULL,
  file_size   BIGINT UNSIGNED DEFAULT NULL,
  uploaded_by INT UNSIGNED DEFAULT NULL,
  note        VARCHAR(300) DEFAULT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_docver (document_id, version_no),
  CONSTRAINT fk_docver_doc FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_docver_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------- TUGAS BERULANG + PENGINGAT ----------
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS recur ENUM('none','daily','weekly','monthly') NOT NULL DEFAULT 'none';
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS recur_until DATE DEFAULT NULL;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS recur_parent_id BIGINT UNSIGNED DEFAULT NULL;
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS reminded_at DATETIME DEFAULT NULL;
