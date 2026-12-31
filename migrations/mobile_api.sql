-- ============================================================
-- Expense Tracker — Native mobile REST API tokens
-- ============================================================
-- Adds one table used by the Android app (and any future client):
--   api_tokens — opaque bearer tokens, stored only as SHA-256 hashes.
--
-- * The plain token is returned once when the user logs in / verifies an OTP.
-- * Only token_hash is stored. Tokens expire after 30 days, are revoked on
--   logout / password change, and are never shared with the website sessions.
-- * No new user, expense, income, bank or savings tables are created. The API
--   reuses the existing database and domain classes.
--
-- Apply (recommended): C:\xampp\php\php.exe tests\apply_migration.php
-- Manual apply:        mysql -u root expense_tracker < migrations/mobile_api.sql
-- Safe to re-run: CREATE TABLE IF NOT EXISTS only.
-- ============================================================

USE `expense_tracker`;

CREATE TABLE IF NOT EXISTS `api_tokens` (
  `id`            int(11)      NOT NULL AUTO_INCREMENT,
  `user_id`       int(11)      NOT NULL,
  `token_hash`    char(64)     NOT NULL,
  `device_name`   varchar(100) DEFAULT NULL,
  `expires_at`    datetime     NOT NULL,
  `revoked_at`    datetime     DEFAULT NULL,
  `last_used_at`  datetime     DEFAULT NULL,
  `created_at`    timestamp    NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_api_token_hash` (`token_hash`),
  KEY `idx_api_tokens_user` (`user_id`),
  KEY `idx_api_tokens_expiry` (`expires_at`),
  CONSTRAINT `fk_api_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
