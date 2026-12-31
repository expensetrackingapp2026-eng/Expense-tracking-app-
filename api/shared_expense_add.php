<?php
/**
 * POST api/shared_expense_add.php
 *   workspace_id, title, amount, category, expense_date, description,
 *   split_type = equal|exact|percent|shares,
 *   payer_id?   (default: me; must be an active member),
 *   splits      = JSON [{"user_id":12,"value":33.34}, ...]  (value used by exact/percent/shares)
 *
 * Money math is done in integer paisa by SplitEngine so shares always
 * sum to exactly the charged amount. Everything runs in one transaction.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('POST');
$uid = wsAuth();
Security::verifyCsrf();
wsRate('shared_expense_add', 30, 60);

$wsId = wsId();
wsActiveMember($conn, $wsId, $uid);

$title = Security::sanitizeString($_POST['title'] ?? '');
$amount = Security::validateAmount($_POST['amount'] ?? '');
$category = Security::validateCategory($_POST['category'] ?? '');
$date = Security::validateDate($_POST['expense_date'] ?? '');
$description = Security::sanitizeString($_POST['description'] ?? '');
$splitType = $_POST['split_type'] ?? 'equal';
$allowedTypes = ['equal', 'exact', 'percent', 'shares'];

if (strlen($title) < 1 || strlen($title) > 100) {
    jout(['success' => false, 'error' => 'Title must be 1–100 characters.'], 400);
}
if ($amount === false) {
    jout(['success' => false, 'error' => 'Enter a valid amount between ₹0.01 and ₹99,999,999.99.'], 400);
}
if (!$category) {
    jout(['success' => false, 'error' => 'Select a valid category.'], 400);
}
if (!$date) {
    jout(['success' => false, 'error' => 'Enter a valid date.'], 400);
}
if (!in_array($splitType, $allowedTypes, true)) {
    jout(['success' => false, 'error' => 'Invalid split type.'], 400);
}

// ── Active members = the only valid participants / payers ───────────
$activeRows = Security::fetchAll($conn,
    "SELECT user_id FROM workspace_members WHERE workspace_id = ? AND status = 'active'",
    [$wsId], 'i');
$active = [];
foreach ($activeRows as $r) $active[(int) $r['user_id']] = true;
if (count($active) === 0) {
    jout(['success' => false, 'error' => 'This budget has no active members.'], 409);
}

// ── Payer ───────────────────────────────────────────────────────────
$payerId = isset($_POST['payer_id']) && $_POST['payer_id'] !== '' ? Security::validateInt($_POST['payer_id']) : $uid;
if (!$payerId || !isset($active[$payerId])) {
    jout(['success' => false, 'error' => 'The payer must be an active member of this budget.'], 400);
}

// ── Participants ────────────────────────────────────────────────────
$ids = [];
$values = [];
$raw = trim((string) ($_POST['splits'] ?? ''));
if ($raw !== '') {
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        jout(['success' => false, 'error' => 'Malformed split data.'], 400);
    }
    foreach ($decoded as $row) {
        $pid = (int) ($row['user_id'] ?? 0);
        if ($pid <= 0) jout(['success' => false, 'error' => 'Invalid participant.'], 400);
        if (isset($values[$pid])) jout(['success' => false, 'error' => 'Duplicate participant.'], 400);
        if (!isset($active[$pid])) {
            jout(['success' => false, 'error' => 'All participants must be active members of this budget.'], 400);
        }
        $ids[] = $pid;
        $values[$pid] = $row['value'] ?? null;
    }
}
if (count($ids) === 0 && $splitType === 'equal') {
    $ids = array_keys($active); // default: split equally among everyone
}
if (count($ids) === 0) {
    jout(['success' => false, 'error' => 'Choose at least one participant.'], 400);
}

// ── Compute shares (integer paisa; throws SplitException on mismatch) ─
try {
    $shares = SplitEngine::computeShares($splitType, SplitEngine::toPaisa($amount), $ids, $values);
} catch (SplitException $e) {
    jout(['success' => false, 'error' => $e->getMessage()], 422);
}

// ── Persist in one transaction ──────────────────────────────────────
$conn->begin_transaction();
try {
    $expenseId = Security::insert($conn,
        "INSERT INTO expenses(user_id, title, amount, category, expense_date, description, workspace_id, split_type)
         VALUES(?, ?, ?, ?, ?, ?, ?, ?)",
        [$payerId, $title, $amount, $category, $date, $description, $wsId, $splitType],
        'isdsssis');
    if (!$expenseId) throw new Exception('expense insert failed');

    foreach ($shares as $pid => $paisa) {
        $ok = Security::execute($conn,
            "INSERT INTO expense_splits(expense_id, user_id, share_amount) VALUES(?, ?, ?)",
            [$expenseId, $pid, $paisa / 100], 'iis');
        if (!$ok) throw new Exception('split insert failed');
    }
    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    error_log('[SHARED ADD] ' . $e->getMessage());
    jout(['success' => false, 'error' => 'Could not save the shared expense. Please try again.'], 500);
}

wsBump($conn, $wsId);

$version = (int) Security::fetchOne($conn, "SELECT version FROM workspaces WHERE id = ?", [$wsId], 'i')['version'];
jout(['success' => true, 'expense_id' => $expenseId, 'version' => $version]);
