-- ============================================================
-- Expense Tracker — Bank Account Management migration
-- ============================================================
-- Adds:
--   * bank_accounts      — user-entered bank accounts (manual ledger)
--   * bank_transactions  — audit trail + balance-after for every change
--
-- Links to existing tables (applied by tests/apply_migration.php):
--   * expenses.bank_account_id -> bank_accounts.id (ON DELETE SET NULL)
--   * incomes.bank_account_id  -> bank_accounts.id (ON DELETE SET NULL)
--
-- Apply (recommended):
--   C:\xampp\php\php.exe tests\apply_migration.php
--
-- Manual apply of the tables only:
--   C:\xampp\mysql\bin\mysql.exe -u root expense_tracker < migrations\bank_accounts.sql
--   (then add the two link columns with tests/apply_migration.php)
--
-- Safe to re-run: CREATE TABLE IF NOT EXISTS only.
--
-- Security notes:
--   * No passwords, ATM PINs, CVVs or OTPs are stored anywhere.
--   * provider_type / external_account_ref / last_synced_at are placeholders
--     for a future RBI Account Aggregator connector. Manual accounts use
--     provider_type = 'manual'. No real bank connection is simulated.
-- ============================================================

USE `expense_tracker`;

-- 1) Bank accounts ----------------------------------------------------
CREATE TABLE IF NOT EXISTS `bank_accounts` (
  `id`                   int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`              int(11)       NOT NULL,
  `bank_name`            varchar(100)  NOT NULL,
  `account_holder_name`  varchar(100)  NOT NULL,
  `account_number`       varchar(34)   NOT NULL,            -- 8-18 digits, masked in UI
  `ifsc_code`            varchar(11)   NOT NULL,            -- validated IFSC (AAAA0XXXXXX)
  `account_type`         enum('Savings','Current','Salary','Other') NOT NULL DEFAULT 'Savings',
  `branch_name`          varchar(150)  NOT NULL,
  `opening_balance`      decimal(14,2) NOT NULL DEFAULT 0.00,
  `current_balance`      decimal(14,2) NOT NULL DEFAULT 0.00,
  `nickname`             varchar(100)  DEFAULT NULL,
  `is_default`           tinyint(1)    NOT NULL DEFAULT 0,
  `is_active`            tinyint(1)    NOT NULL DEFAULT 1,
  `provider_type`        enum('manual','account_aggregator') NOT NULL DEFAULT 'manual',
  `external_account_ref` varchar(128)  DEFAULT NULL,        -- future AA account reference
  `last_synced_at`       datetime      DEFAULT NULL,        -- future AA sync time
  `created_at`           timestamp     NOT NULL DEFAULT current_timestamp(),
  `updated_at`           timestamp     NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bank_user_account` (`user_id`,`account_number`),
  KEY `idx_bank_user` (`user_id`),
  KEY `idx_bank_user_active` (`user_id`,`is_active`),
  CONSTRAINT `fk_bank_accounts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2) Bank transactions (ledger) --------------------------------------
--    source_type = 'expense' / 'income' links to expenses.id / incomes.id.
--    UNIQUE (source_type, source_id) guarantees one ledger row per source,
--    so a balance can never be deducted twice for the same transaction.
--    Opening balance rows use source_type = 'opening_balance',
--    source_id = bank_accounts.id.
CREATE TABLE IF NOT EXISTS `bank_transactions` (
  `id`                int(11)       NOT NULL AUTO_INCREMENT,
  `user_id`           int(11)       NOT NULL,
  `bank_account_id`   int(11)       NOT NULL,
  `transaction_type`  enum('credit','debit') NOT NULL,
  `source_type`       enum('expense','income','opening_balance','adjustment','transfer') NOT NULL DEFAULT 'adjustment',
  `source_id`         int(11)       DEFAULT NULL,
  `amount`            decimal(14,2) NOT NULL,
  `balance_after`     decimal(14,2) NOT NULL,
  `transaction_date`  date          NOT NULL,
  `description`       varchar(255)  DEFAULT NULL,
  `created_at`        timestamp     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bank_txn_source` (`source_type`,`source_id`),
  KEY `idx_bt_user_date` (`user_id`,`transaction_date`),
  KEY `idx_bt_account` (`bank_account_id`),
  KEY `idx_bt_source` (`source_type`,`source_id`),
  CONSTRAINT `fk_bt_account` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bt_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3) Link columns on existing ledgers ---------------------------------
--    Applied with existence checks by tests/apply_migration.php, because
--    MySQL 8 does not support ADD COLUMN IF NOT EXISTS. If you apply by hand
--    on an older database, run these once:
--
-- ALTER TABLE `expenses` ADD COLUMN `bank_account_id` int(11) DEFAULT NULL;
-- ALTER TABLE `expenses` ADD KEY `idx_expenses_bank_account` (`bank_account_id`);
-- ALTER TABLE `expenses` ADD CONSTRAINT `fk_expenses_bank_account`
--   FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts` (`id`) ON DELETE SET NULL;
--
-- ALTER TABLE `incomes` ADD COLUMN `bank_account_id` int(11) DEFAULT NULL;
-- ALTER TABLE `incomes` ADD KEY `idx_incomes_bank_account` (`bank_account_id`);
-- ALTER TABLE `incomes` ADD CONSTRAINT `fk_incomes_bank_account`
--   FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts` (`id`) ON DELETE SET NULL;
