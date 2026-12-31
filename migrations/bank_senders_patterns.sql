-- ============================================================
-- Bank SMS regex patterns — corrected seed / repair migration
-- Database: expense_tracker (MySQL 8 / MariaDB)
-- Target table: bank_senders
--
-- RELATION TO base_schema.sql
--   migrations/base_schema.sql creates the empty `bank_senders` table (and the
--   rest of the core schema). This file then seeds/repairs the regex rows inside
--   it. Apply order for a fresh rebuild:
--     1. migrations/base_schema.sql
--     2. migrations/bank_senders_patterns.sql   <- this file
--     3. migrations/shared_budgets.sql          (via tests/apply_migration.php)
--   One command runs all three stages in order:
--     php tests/apply_migration.php
--   Full commands and verification steps: migrations/README.md
--   Skip this file and every bank SMS is rejected as "Unknown sender ID",
--   because sms_engine.php only recognises sender IDs present in this table.
--
-- WHY THIS FILE EXISTS
--   The original bank_senders seed lost every backslash (e.g. "Rs.? ([d,]+.?d*)"
--   instead of "Rs\.?\s*([\d,]+\.?\d*)") and stored unescaped "/" in the date
--   patterns. sms_engine.php wraps these fragments in PHP delimited regexes
--   ('/' . $pattern . '/i'), so the damage made every bank SMS unparseable
--   ("Could not parse transaction details from SMS").
--
-- ESCAPING NOTES
--   MySQL string literals treat "\" as an escape character, which is exactly how
--   the patterns were mangled. Every regex backslash is therefore written as
--   "\\" here. Literal "/" characters inside the date patterns are written as
--   "\/", because sms_engine.php embeds the fragment in "/.../i" delimiters.
--   Do not "tidy" these strings; run the verification query at the bottom.
--
-- IDEMPOTENT
--   Safe to apply any number of times. Existing senders are updated in place,
--   missing senders are inserted, no rows are duplicated and is_active / ids are
--   preserved. Apply with:
--     mysql -u root expense_tracker < migrations/bank_senders_patterns.sql
-- ============================================================

DROP TEMPORARY TABLE IF EXISTS `_bank_senders_seed`;

CREATE TEMPORARY TABLE `_bank_senders_seed` (
  bank_name       VARCHAR(100) NOT NULL,
  sender_id       VARCHAR(50)  NOT NULL,
  sms_type        VARCHAR(20)  DEFAULT 'transaction',
  amount_pattern  VARCHAR(255) NOT NULL,
  date_pattern    VARCHAR(255) NOT NULL,
  txnid_pattern   VARCHAR(255) DEFAULT NULL,
  merchant_pattern VARCHAR(255) DEFAULT NULL,
  balance_pattern VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (sender_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `_bank_senders_seed`
  (bank_name, sender_id, sms_type, amount_pattern, date_pattern,
   txnid_pattern, merchant_pattern, balance_pattern)
VALUES
  -- State Bank of India (Rs | d/m/Y or d-m-Y | "Ref No:" numeric | Avl Bal)
  ('State Bank of India', 'VK-SBIINB', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}\\/\\d{2}\\/\\d{4}|\\d{2}-\\d{2}-\\d{4})',
   'Ref No[:\\s]*(\\d+)',
   '(?:to|at|from)\\s+([A-Z][A-Za-z\\s]+)',
   'Avl Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  ('State Bank of India', 'SBIINB', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}\\/\\d{2}\\/\\d{4}|\\d{2}-\\d{2}-\\d{4})',
   'Ref No[:\\s]*(\\d+)',
   '(?:to|at|from)\\s+([A-Z][A-Za-z\\s]+)',
   'Avl Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  -- HDFC Bank (Rs | d/m/Y | "Ref:" word | Bal)
  ('HDFC Bank', 'AD-HDFCBK', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}\\/\\d{2}\\/\\d{4})',
   'Ref[:\\s]*(\\w+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  ('HDFC Bank', 'VM-HDFCBK', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}\\/\\d{2}\\/\\d{4})',
   'Ref[:\\s]*(\\w+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  -- ICICI Bank (INR | d-m-Y | "Ref:" word | Bal INR)
  ('ICICI Bank', 'VM-ICICIB', 'transaction',
   'INR\\s+([\\d,]+\\.?\\d*)',
   '(\\d{2}-\\d{2}-\\d{4})',
   'Ref[:\\s]*(\\w+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*INR\\s+([\\d,]+\\.?\\d*)'),

  ('ICICI Bank', 'BZ-ICICIB', 'transaction',
   'INR\\s+([\\d,]+\\.?\\d*)',
   '(\\d{2}-\\d{2}-\\d{4})',
   'Ref[:\\s]*(\\w+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*INR\\s+([\\d,]+\\.?\\d*)'),

  -- Axis Bank (Rs | d-m-Y | "Ref:" word | Bal)
  ('Axis Bank', 'BZ-AXISBK', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}-\\d{2}-\\d{4})',
   'Ref[:\\s]*(\\w+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  -- Kotak Mahindra Bank (Rs | d-m-Y | "Ref:" word | Bal)
  ('Kotak Mahindra Bank', 'BZ-KOTAKB', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}-\\d{2}-\\d{4})',
   'Ref[:\\s]*(\\w+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  -- Bank of Baroda (Rs | d/m/Y | "Ref:" numeric | Bal)
  ('Bank of Baroda', 'BZ-BOBMBK', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}\\/\\d{2}\\/\\d{4})',
   'Ref[:\\s]*(\\d+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  -- Punjab National Bank (Rs | d/m/Y | "Ref:" numeric | Avl Bal)
  ('Punjab National Bank', 'BZ-PNBINB', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}\\/\\d{2}\\/\\d{4})',
   'Ref[:\\s]*(\\d+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Avl Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  -- IDBI Bank (Rs | d-m-Y | "Ref:" word | Bal)
  ('IDBI Bank', 'BZ-IDBIBK', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}-\\d{2}-\\d{4})',
   'Ref[:\\s]*(\\w+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)'),

  -- Canara Bank (Rs | d/m/Y | "Ref:" numeric | Bal)
  ('Canara Bank', 'BZ-CANBK', 'transaction',
   'Rs\\.?\\s*([\\d,]+\\.?\\d*)',
   '(\\d{2}\\/\\d{2}\\/\\d{4})',
   'Ref[:\\s]*(\\d+)',
   '(?:to|at|from)\\s+(\\w[\\w\\s]*\\w)',
   'Bal[:\\s]*Rs\\.?\\s*([\\d,]+\\.?\\d*)');

-- 1) Repair rows that already exist (patterns only: ids, names, is_active kept)
UPDATE bank_senders b
  JOIN `_bank_senders_seed` s ON s.sender_id = b.sender_id
   SET b.amount_pattern   = s.amount_pattern,
       b.date_pattern     = s.date_pattern,
       b.txnid_pattern    = s.txnid_pattern,
       b.merchant_pattern = s.merchant_pattern,
       b.balance_pattern  = s.balance_pattern;

-- 2) Insert senders that are missing (fresh database / partial seed)
INSERT INTO bank_senders
  (bank_name, sender_id, sms_type, amount_pattern, date_pattern,
   txnid_pattern, merchant_pattern, balance_pattern, is_active)
SELECT s.bank_name, s.sender_id, s.sms_type, s.amount_pattern, s.date_pattern,
       s.txnid_pattern, s.merchant_pattern, s.balance_pattern, 1
  FROM `_bank_senders_seed` s
 WHERE NOT EXISTS (SELECT 1 FROM bank_senders b WHERE b.sender_id = s.sender_id);

DROP TEMPORARY TABLE `_bank_senders_seed`;

-- 3) Verification — click the results, both counters must read 0
--    senders_total      : expected 12 senders registered
--    missing_backslashes: rows whose patterns lost their "\" escapes
--    unescaped_slashes  : date patterns using "/" without the "\/" escape
--    CHAR(92) is "\", used here so this check never depends on SQL-level
--    backslash escaping (the very bug this migration repairs).
SELECT
  (SELECT COUNT(*) FROM bank_senders) AS senders_total,
  (SELECT COUNT(*) FROM bank_senders
    WHERE INSTR(amount_pattern, CHAR(92)) = 0
       OR (txnid_pattern IS NOT NULL AND INSTR(txnid_pattern, CHAR(92)) = 0)) AS missing_backslashes,
  (SELECT COUNT(*) FROM bank_senders
    WHERE date_pattern LIKE '%/%'
      AND INSTR(date_pattern, CONCAT(CHAR(92), '/')) = 0) AS unescaped_slashes;
