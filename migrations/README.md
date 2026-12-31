# Database rebuild procedure

Expense Tracker stores everything in the MySQL database `expense_tracker`.
`tests/apply_migration.php` rebuilds it from scratch in one command.

## One command (recommended)

From the project root (`C:\xampp\htdocs\ExpenseTracker`), with XAMPP MySQL running:

```bat
C:\xampp\php\php.exe tests\apply_migration.php
```

That single command applies all three stages in the correct order:

| # | File | What it does |
|---|------|--------------|
| 1 | `migrations/base_schema.sql` | Creates the database and the 13 core tables (`users`, `expenses`, `incomes`, `user_settings`, `otp_verification`, `rate_limits`, `sms_transactions`, `sms_api_tokens`, `login_tokens`, `bank_senders`, `savings_goals`, `savings_transactions`, `savings_settings`). |
| 2 | `migrations/bank_senders_patterns.sql` | Seeds the bank SMS regex rows in `bank_senders`. Without them every SMS is rejected as "Unknown sender ID". |
| 3 | `migrations/shared_budgets.sql` | Adds shared-budget tables and columns (`workspaces`, `workspace_members`, `workspace_invites`, `expense_splits`, `settlements`, plus `expenses.workspace_id` / `expenses.split_type`). |
| 4 | `migrations/bank_accounts.sql` | Adds Bank Account Management tables (`bank_accounts`, `bank_transactions`) and links `expenses.bank_account_id` / `incomes.bank_account_id` to them. |
| 5 | `migrations/onboarding.sql` | Adds `users.onboarding_completed`, `users.onboarding_step` and `users.onboarding_completed_at`; marks existing accounts as verified and onboarded once. |

It is safe to re-run: steps 1–2 are idempotent (`IF NOT EXISTS`, update-in-place)
and steps 3–5 skip any column, table, index or FK that already exists.

### Wipe first (optional)

To truly start over, delete the database before rebuilding — **this deletes all
users, expenses and settings**:

```bat
C:\xampp\mysql\bin\mysql.exe -u root -e "DROP DATABASE IF EXISTS expense_tracker;"
C:\xampp\php\php.exe tests\apply_migration.php
```

Without the drop, the same command simply upgrades an existing database in place,
which is what you want after pulling new migrations.

### Prerequisites

- XAMPP MySQL running (Control Panel → MySQL → Start).
- MySQL root with no password, matching `config/database.php`
  (`localhost`, user `root`, empty password). Edit that file first if your
  credentials differ.

## Expected output

```
== 1/3  Core schema (migrations/base_schema.sql) ==
OK    base_schema.sql
== 2/3  Bank SMS patterns (migrations/bank_senders_patterns.sql) ==
OK    bank_senders_patterns.sql
      bank senders: 12, patterns missing escapes: 0
== 3/3  Shared budgets (migrations/shared_budgets.sql) ==
...
Database 'expense_tracker': 18 tables, 12 bank senders
DONE  database rebuilt / migrated successfully
```

On an existing database step 3 prints `skip` lines instead of `OK` — that is
normal. Any `FAIL` line makes the script exit with status 1.

## Manual alternative

Only needed if the PHP runner cannot be used:

```bat
C:\xampp\mysql\bin\mysql.exe -u root < migrations\base_schema.sql
C:\xampp\mysql\bin\mysql.exe -u root expense_tracker < migrations\bank_senders_patterns.sql
C:\xampp\php\php.exe tests\apply_migration.php
```

The third step must still go through the PHP runner; running
`shared_budgets.sql` twice via the mysql client fails on already-existing
columns.

## Check the result

```bat
C:\xampp\mysql\bin\mysql.exe -u root -e "USE expense_tracker; SHOW TABLES;"
```

Expected: 18 tables. Then open
<http://localhost:8080/ExpenseTracker/dbtest.php> — it must print
"Database Connected Successfully".

## After rebuilding

- The database has no users or expenses. Register through `register.php`, then
  log in with the OTP flow.
- OTPs are emailed via `mail_config.php`. A leftover `.otp_capture_enabled` file
  in the project root disables real email and writes codes to
  `otp_test_capture.txt` — delete it for real OTP delivery.
- Receipt scanning uses the key in `config/ocr_config.php` (OCR.space). The
  shared demo key is limited to 500 requests/day; add your own key for reliable
  scanning.
