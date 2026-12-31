<?php
/**
 * One-command database rebuild / migration applier.
 *
 * Usage: php tests/apply_migration.php
 *
 * Database settings come from environment variables:
 *   ET_DB_HOST, ET_DB_USER, ET_DB_PASS, ET_DB_NAME
 *
 * Applies, in order:
 *   1. migrations/base_schema.sql           — database + 13 core tables (incl. Piggy Bank)
 *   2. migrations/bank_senders_patterns.sql — bank SMS regex seed/repair
 *   3. shared_budgets schema upgrade        — workspaces, splits, settlements
 *
 * Safe to re-run: steps 1 and 2 use IF NOT EXISTS / update-in-place, and step 3
 * checks every column, table, index and FK before creating it. See
 * migrations/README.md for the full rebuild procedure.
 */

$DB_HOST   = getenv('ET_DB_HOST') ?: 'localhost';
$DB_USER   = getenv('ET_DB_USER') ?: 'root';
$DB_PASS   = getenv('ET_DB_PASS') ?: '';
$DB_NAME   = getenv('ET_DB_NAME') ?: 'expense_tracker';
$MIGRATIONS_DIR = dirname(__DIR__) . '/migrations';

$failures = 0;

function info(string $msg): void
{
    echo $msg . PHP_EOL;
}

/** Run a .sql file that may contain many statements. */
function applySqlFile(mysqli $conn, string $path): bool
{
    if (!is_file($path)) {
        echo "FAIL  " . basename($path) . " — file not found\n";
        return false;
    }
    $sql = file_get_contents($path);
    if ($sql === false || trim($sql) === '') {
        echo "FAIL  " . basename($path) . " — could not read file\n";
        return false;
    }
    if (!$conn->multi_query($sql)) {
        echo "FAIL  " . basename($path) . " — " . $conn->error . "\n";
        return false;
    }
    do {
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->more_results() && $conn->next_result());
    if ($conn->error) {
        echo "FAIL  " . basename($path) . " — " . $conn->error . "\n";
        return false;
    }
    echo "OK    " . basename($path) . "\n";
    return true;
}

function colExists(mysqli $conn, string $table, string $col): bool
{
    $stmt = $conn->prepare("SELECT COUNT(*) c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?");
    $stmt->bind_param('sss', $GLOBALS['DB_NAME'], $table, $col);
    $stmt->execute();
    $c = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $c > 0;
}

function tableExists(mysqli $conn, string $table): bool
{
    $stmt = $conn->prepare("SELECT COUNT(*) c FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=? AND TABLE_NAME=?");
    $stmt->bind_param('ss', $GLOBALS['DB_NAME'], $table);
    $stmt->execute();
    $c = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $c > 0;
}

function fkExists(mysqli $conn, string $table, string $fk): bool
{
    $stmt = $conn->prepare("SELECT COUNT(*) c FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME=? AND CONSTRAINT_NAME=?");
    $stmt->bind_param('sss', $GLOBALS['DB_NAME'], $table, $fk);
    $stmt->execute();
    $c = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $c > 0;
}

function idxExists(mysqli $conn, string $table, string $idx): bool
{
    $stmt = $conn->prepare("SELECT COUNT(*) c FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME=?");
    $stmt->bind_param('sss', $GLOBALS['DB_NAME'], $table, $idx);
    $stmt->execute();
    $c = (int) $stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $c > 0;
}

function run(mysqli $conn, string $label, string $sql): void
{
    if ($conn->query($sql) === true) {
        echo "OK    $label\n";
    } else {
        $GLOBALS['failures']++;
        echo "FAIL  $label — " . $conn->error . "\n";
    }
}

// ── Connect without selecting a database: base_schema.sql creates it ─────
$conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS);
if ($conn->connect_error) {
    fwrite(STDERR, 'MySQL connection failed: ' . $conn->connect_error . PHP_EOL);
    exit(2);
}
$conn->set_charset('utf8mb4');

// ════════════════════════════════════════════════════════════════════
info('== 1/5  Core schema (migrations/base_schema.sql) ==');
// ════════════════════════════════════════════════════════════════════
if (!applySqlFile($conn, $MIGRATIONS_DIR . '/base_schema.sql')) {
    $failures++;
}
if (!$conn->select_db($DB_NAME)) {
    fwrite(STDERR, "Cannot select database '$DB_NAME': " . $conn->error . PHP_EOL);
    exit(2);
}

// ════════════════════════════════════════════════════════════════════
info('');
info('== 2/5  Bank SMS patterns (migrations/bank_senders_patterns.sql) ==');
// ════════════════════════════════════════════════════════════════════
if (!applySqlFile($conn, $MIGRATIONS_DIR . '/bank_senders_patterns.sql')) {
    $failures++;
}

// Verification uses CHAR(92) for "\" so it never depends on SQL escaping.
$senders = (int) $conn->query("SELECT COUNT(*) c FROM bank_senders")->fetch_assoc()['c'];
$missingEscapes = (int) $conn->query(
    "SELECT COUNT(*) c FROM bank_senders
      WHERE INSTR(amount_pattern, CHAR(92)) = 0
         OR (txnid_pattern IS NOT NULL AND INSTR(txnid_pattern, CHAR(92)) = 0)
         OR (date_pattern LIKE '%/%' AND INSTR(date_pattern, CONCAT(CHAR(92), '/')) = 0)"
)->fetch_assoc()['c'];
printf("      bank senders: %d, patterns missing escapes: %d\n", $senders, $missingEscapes);
if ($senders < 1) {
    $failures++;
    echo "FAIL  bank_senders is empty — SMS parsing will reject every message\n";
} elseif ($missingEscapes > 0) {
    $failures++;
    echo "FAIL  $missingEscapes bank_senders row(s) lost regex escapes\n";
}

// ════════════════════════════════════════════════════════════════════
info('');
info('== 3/5  Shared budgets (migrations/shared_budgets.sql) ==');
// ════════════════════════════════════════════════════════════════════

// ── expenses columns ────────────────────────────────────────────────
if (!colExists($conn, 'expenses', 'workspace_id')) {
    run($conn, 'expenses.workspace_id', "ALTER TABLE expenses ADD COLUMN workspace_id INT NULL DEFAULT NULL");
} else echo "skip  expenses.workspace_id\n";
if (!colExists($conn, 'expenses', 'split_type')) {
    run($conn, 'expenses.split_type', "ALTER TABLE expenses ADD COLUMN split_type ENUM('equal','exact','percent','shares') NOT NULL DEFAULT 'equal'");
} else echo "skip  expenses.split_type\n";
if (!idxExists($conn, 'expenses', 'idx_expenses_workspace')) {
    run($conn, 'index idx_expenses_workspace', "CREATE INDEX idx_expenses_workspace ON expenses(workspace_id)");
} else echo "skip  idx_expenses_workspace\n";

// ── workspaces ──────────────────────────────────────────────────────
if (!tableExists($conn, 'workspaces')) {
    run($conn, 'table workspaces', "CREATE TABLE workspaces (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        created_by INT NOT NULL,
        version INT NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_ws_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} else echo "skip  workspaces\n";

if (!fkExists($conn, 'expenses', 'fk_expenses_workspace')) {
    run($conn, 'fk expenses->workspaces', "ALTER TABLE expenses ADD CONSTRAINT fk_expenses_workspace FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL");
} else echo "skip  fk_expenses_workspace\n";

// ── workspace_members ───────────────────────────────────────────────
if (!tableExists($conn, 'workspace_members')) {
    run($conn, 'table workspace_members', "CREATE TABLE workspace_members (
        id INT AUTO_INCREMENT PRIMARY KEY,
        workspace_id INT NOT NULL,
        user_id INT NOT NULL,
        role ENUM('owner','member') NOT NULL DEFAULT 'member',
        status ENUM('active','left') NOT NULL DEFAULT 'active',
        joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ws_user (workspace_id, user_id),
        KEY idx_members_user (user_id),
        CONSTRAINT fk_mem_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
        CONSTRAINT fk_mem_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} else echo "skip  workspace_members\n";

// ── workspace_invites ───────────────────────────────────────────────
if (!tableExists($conn, 'workspace_invites')) {
    run($conn, 'table workspace_invites', "CREATE TABLE workspace_invites (
        id INT AUTO_INCREMENT PRIMARY KEY,
        workspace_id INT NOT NULL,
        invited_by INT NOT NULL,
        email VARCHAR(100) NOT NULL,
        token CHAR(64) NOT NULL,
        status ENUM('pending','accepted','declined','revoked') NOT NULL DEFAULT 'pending',
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_inv_token (token),
        KEY idx_inv_email (email, status),
        KEY idx_inv_ws (workspace_id),
        CONSTRAINT fk_inv_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
        CONSTRAINT fk_inv_user FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} else echo "skip  workspace_invites\n";

// ── expense_splits ──────────────────────────────────────────────────
if (!tableExists($conn, 'expense_splits')) {
    run($conn, 'table expense_splits', "CREATE TABLE expense_splits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        expense_id INT NOT NULL,
        user_id INT NOT NULL,
        share_amount DECIMAL(10,2) NOT NULL,
        UNIQUE KEY uq_split (expense_id, user_id),
        KEY idx_split_user (user_id),
        CONSTRAINT fk_split_expense FOREIGN KEY (expense_id) REFERENCES expenses(id) ON DELETE CASCADE,
        CONSTRAINT fk_split_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} else echo "skip  expense_splits\n";

// ── settlements ─────────────────────────────────────────────────────
if (!tableExists($conn, 'settlements')) {
    run($conn, 'table settlements', "CREATE TABLE settlements (
        id INT AUTO_INCREMENT PRIMARY KEY,
        workspace_id INT NOT NULL,
        payer_id INT NOT NULL,
        payee_id INT NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        note VARCHAR(255) NULL,
        created_by INT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_set_ws (workspace_id),
        CONSTRAINT fk_set_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
        CONSTRAINT fk_set_payer FOREIGN KEY (payer_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_set_payee FOREIGN KEY (payee_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_set_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} else echo "skip  settlements\n";

// ════════════════════════════════════════════════════════════════════
info('');
info('== 4/5  Bank accounts (migrations/bank_accounts.sql) ==');
// ════════════════════════════════════════════════════════════════════
if (!applySqlFile($conn, $MIGRATIONS_DIR . '/bank_accounts.sql')) {
    $failures++;
}

// Bank account types: add Salary and Other to the enum on existing databases.
$typeCol = $conn->query("SELECT COLUMN_TYPE ct FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA='" . $conn->real_escape_string($DB_NAME) . "'
      AND TABLE_NAME='bank_accounts' AND COLUMN_NAME='account_type'")->fetch_assoc();
if ($typeCol && strpos((string) $typeCol['ct'], "'Salary'") === false) {
    run($conn, 'bank_accounts.account_type enum',
        "ALTER TABLE `bank_accounts` MODIFY COLUMN `account_type` ENUM('Savings','Current','Salary','Other') NOT NULL DEFAULT 'Savings'");
} else echo "skip  bank_accounts.account_type enum\n";

// ── link columns on existing ledgers ────────────────────────────────
foreach (['expenses', 'incomes'] as $ledgerTable) {
    if (!colExists($conn, $ledgerTable, 'bank_account_id')) {
        run($conn, "$ledgerTable.bank_account_id",
            "ALTER TABLE `$ledgerTable` ADD COLUMN `bank_account_id` INT NULL DEFAULT NULL");
    } else echo "skip  $ledgerTable.bank_account_id\n";

    $idxName = 'idx_' . $ledgerTable . '_bank_account';
    if (!idxExists($conn, $ledgerTable, $idxName)) {
        run($conn, "index $idxName", "CREATE INDEX `$idxName` ON `$ledgerTable`(`bank_account_id`)");
    } else echo "skip  $idxName\n";

    $fkName = 'fk_' . $ledgerTable . '_bank_account';
    if (!fkExists($conn, $ledgerTable, $fkName)) {
        run($conn, "fk " . $ledgerTable . "->bank_accounts",
            "ALTER TABLE `$ledgerTable` ADD CONSTRAINT `$fkName` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts`(`id`) ON DELETE SET NULL");
    } else echo "skip  $fkName\n";
}

// ════════════════════════════════════════════════════════════════════
info('');
info('== 5/5  Onboarding / email verification (migrations/onboarding.sql) ==');
// ════════════════════════════════════════════════════════════════════

$onboardingColIsNew = !colExists($conn, 'users', 'onboarding_completed');
if ($onboardingColIsNew) {
    run($conn, 'users.onboarding_completed',
        "ALTER TABLE `users` ADD COLUMN `onboarding_completed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `mobile_number`");
} else echo "skip  users.onboarding_completed\n";
if (!colExists($conn, 'users', 'onboarding_step')) {
    run($conn, 'users.onboarding_step',
        "ALTER TABLE `users` ADD COLUMN `onboarding_step` VARCHAR(20) NOT NULL DEFAULT 'profile' AFTER `onboarding_completed`");
} else echo "skip  users.onboarding_step\n";
if (!colExists($conn, 'users', 'onboarding_completed_at')) {
    run($conn, 'users.onboarding_completed_at',
        "ALTER TABLE `users` ADD COLUMN `onboarding_completed_at` DATETIME NULL DEFAULT NULL AFTER `onboarding_step`");
} else echo "skip  users.onboarding_completed_at\n";

// Existing accounts predate the verification + onboarding flow. Mark them as
// verified and onboarded once (only when the columns are first added) so they
// go straight to the dashboard and are not asked to onboard again.
if ($onboardingColIsNew) {
    run($conn, 'backfill existing users (verified + onboarded)',
        "UPDATE `users` SET `email_verified` = 1, `onboarding_completed` = 1, `onboarding_step` = 'done', `onboarding_completed_at` = NOW()");
} else echo "skip  existing-user backfill\n";

// ════════════════════════════════════════════════════════════════════
info('');
info('== 6/6  Mobile REST API tokens (migrations/mobile_api.sql) ==');
// ════════════════════════════════════════════════════════════════════
if (!applySqlFile($conn, $MIGRATIONS_DIR . '/mobile_api.sql')) {
    $failures++;
}

// ════════════════════════════════════════════════════════════════════
info('');
$tableCount = (int) $conn->query("SELECT COUNT(*) c FROM information_schema.TABLES
    WHERE TABLE_SCHEMA='" . $conn->real_escape_string($DB_NAME) . "'")->fetch_assoc()['c'];
printf("Database '%s': %d tables, %d bank senders\n", $DB_NAME, $tableCount, $senders);
if ($failures === 0) {
    info('DONE  database rebuilt / migrated successfully');
} else {
    info("DONE  with $failures failure(s) — see FAIL lines above");
}
$conn->close();
exit($failures === 0 ? 0 : 1);
