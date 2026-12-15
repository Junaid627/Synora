-- Phase 11: security and admin improvements. Run once in phpMyAdmin -> synora -> SQL.
ALTER TABLE users
  MODIFY role ENUM('user','moderator','admin','bot') NOT NULL DEFAULT 'user',
  ADD COLUMN suspended_reason VARCHAR(255) NULL,
  ADD COLUMN suspended_at DATETIME NULL,
  ADD COLUMN last_login_at DATETIME NULL,
  ADD COLUMN last_login_ip VARCHAR(45) NULL;
ALTER TABLE reports
  ADD COLUMN message_excerpt VARCHAR(1000) NULL,
  ADD COLUMN resolution_note VARCHAR(500) NULL,
  ADD COLUMN reviewed_at DATETIME NULL;
ALTER TABLE audit_logs ADD KEY idx_audit_logs_action (action, created_at);
