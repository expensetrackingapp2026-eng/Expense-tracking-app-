<?php
/**
 * POST api/shared_expense_delete.php   { expense_id }
 * Allowed: the member who paid it, or the workspace owner.
 * Splits cascade-delete; balances/transfers are recomputed live.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('POST');
$uid = wsAuth();
Security::verifyCsrf();
wsRate('shared_expense_delete', 30, 60);

$expenseId = Security::validateInt($_POST['expense_id'] ?? '');
if (!$expenseId) jout(['success' => false, 'error' => 'Invalid expense.'], 400);

$e = Security::fetchOne($conn,
    "SELECT id, user_id, workspace_id, title FROM expenses WHERE id = ?",
    [$expenseId], 'i');
if (!$e || $e['workspace_id'] === null) {
    jout(['success' => false, 'error' => 'Shared expense not found.'], 404);
}
$wsId = (int) $e['workspace_id'];

$me = wsActiveMember($conn, $wsId, $uid);
if ((int) $e['user_id'] !== $uid && $me['role'] !== 'owner') {
    jout(['success' => false, 'error' => 'Only the member who paid it (or the owner) can delete this expense.'], 403);
}

Security::execute($conn, "DELETE FROM expenses WHERE id = ?", [$expenseId], 'i');
wsBump($conn, $wsId);

jout(['success' => true, 'expense_id' => $expenseId]);
