-- ============================================================================
-- Migration: Add Google OAuth 2.0 support to `admin_users`
-- Non-destructive & idempotent for MySQL 5.7+ / 8.0+ / MariaDB
-- Preserves all existing administrator records, IDs, roles, emails, and statuses.
-- ============================================================================

-- 1. Add nullable unique `google_sub` column if not already present
SET @col_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'admin_users'
    AND COLUMN_NAME = 'google_sub'
);

SET @add_col_sql := IF(
  @col_exists = 0,
  'ALTER TABLE `admin_users` ADD COLUMN `google_sub` VARCHAR(64) NULL UNIQUE AFTER `email`',
  'SELECT ''Column google_sub already exists on admin_users'' AS status'
);

PREPARE stmt_add_col FROM @add_col_sql;
EXECUTE stmt_add_col;
DEALLOCATE PREPARE stmt_add_col;

-- 2. Allow NULL in `password_hash` for Google OAuth administrators
ALTER TABLE `admin_users`
  MODIFY COLUMN `password_hash` VARCHAR(255) NULL DEFAULT NULL;
