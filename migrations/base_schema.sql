-- ============================================================
-- Expense Tracker — base schema (core tables)
-- Database: expense_tracker (MySQL 8 / MariaDB)
--
-- Rebuilds the application database from scratch. Apply in this order:
--
--   1. migrations/base_schema.sql            <- this file  (core tables)
--   2. migrations/bank_senders_patterns.sql  <- bank SMS regex seed/repair
--   3. migrations/shared_budgets.sql         <- shared budgets & splitting
--
--   1 and 2 are idempotent (safe to re-run on an existing database);
--   3 adds the shared-budget tables/columns and is applied through
--   tests/apply_migration.php, which skips objects that already exist.
--
-- RELATION TO bank_senders_patterns.sql
--   This file only creates the empty `bank_senders` table. The regex rows that
--   let sms_engine.php parse bank SMS live in migrations/bank_senders_patterns.sql.
--   A freshly built database has zero bank senders until step 2 is applied, and
--   every SMS is rejected as "Unknown sender ID" until then.
--
-- APPLY
--   One command rebuilds all three stages in order:
--     php tests/apply_migration.php
--   Full guide: migrations/README.md
--   Standalone use is still supported:
--     mysql -u root < migrations/base_schema.sql
--     mysql -u root expense_tracker < migrations/bank_senders_patterns.sql
--     php tests/apply_migration.php
-- ============================================================

CREATE DATABASE IF NOT EXISTS `expense_tracker`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `expense_tracker`;

-- 1) Accounts ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id`             int(11)      NOT NULL AUTO_INCREMENT,
  `name`           varchar(100) NOT NULL,
  `email`          varchar(100) NOT NULL,
  `password`       varchar(255) NOT NULL,              -- password_hash() output
  `created_at`     timestamp    NOT NULL DEFAULT current_timestamp(),
  `email_verified` tinyint(1)   NOT NULL DEFAULT 0,
  `mobile_number`  varchar(15)  DEFAULT NULL,          -- for SMS tracking
  `onboarding_completed`   tinyint(1)  NOT NULL DEFAULT 0,
  `onboarding_step`        varchar(20) NOT NULL DEFAULT 'profile',
  `onboarding_completed_at` datetime   DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `idx_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2) Personal expenses ------------------------------------------------
--    workspace_id / split_type are added by shared_budgets.sql (step 3).
CREATE TABLE IF NOT EXISTS `expenses` (
  `id`           int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`      int(11)       DEFAULT NULL,
  `title`        varchar(100)  NOT NULL,
  `amount`       decimal(10,2) NOT NULL,
  `category`     varchar(50)   DEFAULT NULL,
  `expense_date` date          DEFAULT NULL,
  `description`  text          DEFAULT NULL,
  `created_at`   timestamp     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_expenses_user` (`user_id`),
  CONSTRAINT `expenses_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3) Per-user preferences (monthly budget) ----------------------------
CREATE TABLE IF NOT EXISTS `user_settings` (
  `id`             int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`        int(11)       NOT NULL,
  `monthly_budget` decimal(10,2) DEFAULT 0.00,
  `created_at`     timestamp     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4) Login OTPs (hashed, single-use, 5-minute expiry) -----------------
CREATE TABLE IF NOT EXISTS `otp_verification` (
  `id`         int(11)      NOT NULL AUTO_INCREMENT,
  `email`      varchar(100) NOT NULL,
  `otp`        varchar(255) NOT NULL,                  -- argon2 hash, never plaintext
  `expires_at` datetime     DEFAULT NULL,
  `attempts`   int(11)      DEFAULT 0,
  `created_at` timestamp    NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_otp_email` (`email`),
  KEY `idx_otp_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5) Rate-limit counters (login, OTP, profile, SMS API) ---------------
CREATE TABLE IF NOT EXISTS `rate_limits` (
  `id`           int(11)      NOT NULL AUTO_INCREMENT,
  `identifier`   varchar(255) NOT NULL,
  `action_type`  varchar(50)  NOT NULL,
  `attempts`     int(11)      DEFAULT 1,
  `window_start` timestamp    NOT NULL DEFAULT current_timestamp(),
  `blocked_until` datetime    DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_identifier` (`identifier`,`action_type`),
  KEY `idx_blocked` (`blocked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6) SMS transactions captured from the Android app ------------------
CREATE TABLE IF NOT EXISTS `sms_transactions` (
  `id`               int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`          int(11)       NOT NULL,
  `sender_id`        varchar(50)   NOT NULL,
  `sms_body`         text          NOT NULL,
  `amount`           decimal(10,2) DEFAULT NULL,
  `transaction_type` enum('income','expense','unknown') DEFAULT 'unknown',
  `merchant`         varchar(255)  DEFAULT NULL,
  `transaction_id`   varchar(100)  DEFAULT NULL,
  `bank_name`        varchar(100)  DEFAULT NULL,
  `transaction_date` datetime      DEFAULT NULL,
  `balance`          decimal(10,2) DEFAULT NULL,
  `confidence_score` int(11)       DEFAULT 0,
  `status`           enum('pending','verified','rejected','auto_verified') DEFAULT 'pending',
  `bank_sender_id`   int(11)       DEFAULT NULL,       -- bank_senders.id (soft ref)
  `verified_at`      datetime      DEFAULT NULL,
  `created_at`       timestamp     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_status` (`status`),
  KEY `idx_transaction_id` (`transaction_id`),
  KEY `idx_sms_user_status` (`user_id`,`status`),
  KEY `idx_sms_txn_id` (`transaction_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 7) API tokens used by the Android SMS forwarder --------------------
CREATE TABLE IF NOT EXISTS `sms_api_tokens` (
  `id`          int(11)      NOT NULL AUTO_INCREMENT,
  `user_id`     int(11)      NOT NULL,
  `api_token`   varchar(64)  NOT NULL,
  `device_name` varchar(100) DEFAULT NULL,
  `is_active`   tinyint(1)   DEFAULT 1,
  `last_used`   datetime     DEFAULT NULL,
  `created_at`  timestamp    NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_token` (`api_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 8) Bank sender IDs + SMS parsing regexes ---------------------------
--    Structure only: the rows are seeded by bank_senders_patterns.sql (step 2).
--    amount/date/txnid/merchant/balance patterns are PHP regex fragments used
--    with "/" delimiters in sms_engine.php, so they must keep their "\" and
--    "\/" escapes. See the header of bank_senders_patterns.sql.
CREATE TABLE IF NOT EXISTS `login_tokens` (
  `id`          int(11)      NOT NULL AUTO_INCREMENT,
  `user_id`     int(11)      NOT NULL,
  `token_hash`  char(64)     NOT NULL,                -- SHA-256 of the emailed token
  `expires_at`  datetime     NOT NULL,
  `used_at`     datetime     DEFAULT NULL,             -- set on first use: single-use
  `created_at`  timestamp    NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_login_token` (`token_hash`),
  KEY `idx_login_user` (`user_id`),
  CONSTRAINT `fk_login_token_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `incomes` (
  `id`           int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`      int(11)       DEFAULT NULL,
  `title`        varchar(100)  NOT NULL,
  `amount`       decimal(10,2) NOT NULL,
  `category`     varchar(50)   DEFAULT 'Salary',
  `income_date`  date          DEFAULT NULL,
  `description`  text          DEFAULT NULL,
  `created_at`   timestamp     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_incomes_user` (`user_id`),
  KEY `idx_incomes_date` (`income_date`),
  CONSTRAINT `fk_incomes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `bank_senders` (
  `id`               int(11)      NOT NULL AUTO_INCREMENT,
  `bank_name`        varchar(100) NOT NULL,
  `sender_id`        varchar(50)  NOT NULL,
  `sms_type`         varchar(20)  DEFAULT 'transaction',
  `amount_pattern`   varchar(255) NOT NULL,
  `date_pattern`     varchar(255) NOT NULL,
  `txnid_pattern`    varchar(255) DEFAULT NULL,
  `merchant_pattern` varchar(255) DEFAULT NULL,
  `balance_pattern`  varchar(255) DEFAULT NULL,
  `is_active`        tinyint(1)   DEFAULT 1,
  `created_at`       timestamp    NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 11) Piggy Bank — locked savings goals ------------------------------
--     Full notes and indexes live in migrations/piggy_bank.sql, which is
--     identical and safe to re-run on an existing database.
CREATE TABLE IF NOT EXISTS `savings_goals` (
  `id`            int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`       int(11)       NOT NULL,
  `goal_name`     varchar(100)  NOT NULL,
  `description`   varchar(500)  DEFAULT NULL,
  `category`      varchar(50)   NOT NULL DEFAULT 'Other',
  `icon`          varchar(20)   NOT NULL DEFAULT 'piggy',
  `target_amount` decimal(12,2) NOT NULL,
  `saved_amount`  decimal(12,2) NOT NULL DEFAULT 0.00,
  `target_date`   date          DEFAULT NULL,
  `status`        enum('active','completed') NOT NULL DEFAULT 'active',
  `completed_at`  datetime      DEFAULT NULL,
  `created_at`    timestamp     NOT NULL DEFAULT current_timestamp(),
  `updated_at`    timestamp     NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_savings_goals_user` (`user_id`,`status`),
  KEY `idx_savings_goals_target` (`target_date`),
  CONSTRAINT `fk_savings_goals_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_goal_target_positive` CHECK (`target_amount` > 0),
  CONSTRAINT `chk_goal_saved_non_negative` CHECK (`saved_amount` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `savings_transactions` (
  `id`                int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`           int(11)       NOT NULL,
  `goal_id`           int(11)       NOT NULL,
  `transaction_type`  enum('deposit','withdrawal') NOT NULL,
  `amount`            decimal(12,2) NOT NULL,
  `balance_after`     decimal(12,2) NOT NULL,
  `transaction_date`  datetime      NOT NULL DEFAULT current_timestamp(),
  `description`       varchar(255)  DEFAULT NULL,
  `request_id`        char(36)      DEFAULT NULL,
  `created_at`        timestamp     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_savings_request` (`request_id`),
  KEY `idx_savings_txn_user_date` (`user_id`,`transaction_date`),
  KEY `idx_savings_txn_goal` (`goal_id`),
  KEY `idx_savings_txn_type` (`transaction_type`),
  CONSTRAINT `fk_savings_txn_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_savings_txn_goal` FOREIGN KEY (`goal_id`) REFERENCES `savings_goals` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_savings_txn_amount_positive` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `savings_settings` (
  `id`                  int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`             int(11)       NOT NULL,
  `auto_save_enabled`   tinyint(1)    NOT NULL DEFAULT 0,
  `auto_save_amount`    decimal(12,2) NOT NULL DEFAULT 0.00,
  `auto_save_frequency` enum('daily','weekly','monthly','custom') NOT NULL DEFAULT 'monthly',
  `created_at`          timestamp     NOT NULL DEFAULT current_timestamp(),
  `updated_at`          timestamp     NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_savings_settings_user` (`user_id`),
  CONSTRAINT `fk_savings_settings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
