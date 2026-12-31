-- ============================================================
-- Piggy Bank — smart locked savings
-- Safe to re-run: every object uses IF NOT EXISTS.
--
--   mysql -u root expense_tracker < migrations/piggy_bank.sql
--
-- Money model
--   savings_goals.saved_amount is the authoritative saved balance for a goal.
--   savings_transactions is the immutable ledger behind it (deposit/withdrawal).
--   Available cash = income - expenses - SUM(saved_amount of all goals),
--   so deposits leave normal expenses untouched.
-- ============================================================
USE `expense_tracker`;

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
  `request_id`        char(36)      DEFAULT NULL,   -- idempotency key, one per submitted form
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
