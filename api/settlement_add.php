<?php
/**
 * POST api/settlement_add.php   { workspace_id, to_user_id, amount, note? }
 * Records ME paying another member to settle debt (payer = me).
 * Adjusts balances: net[me] += amount, net[to] -= amount.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('POST');
$uid = wsAuth();
Security::verifyCsrf();
wsRate('settlement_add', 30, 60);

$wsId = wsId();
wsActiveMember($conn, $wsId, $uid);

$toId = Security::validateInt($_POST['to_user_id'] ?? '');
$amount = Security::validateAmount($_POST['amount'] ?? '');
$note = Security::sanitizeString($_POST['note'] ?? '');

if (!$toId || $toId === $uid) {
    jout(['success' => false, 'error' => 'Choose who you paid.'], 400);
}
// payee must have a membership row (active, or 'left' — you can still repay them)
$payee = wsMembership($conn, $wsId, $toId);
if (!$payee) {
    jout(['success' => false, 'error' => 'That person is not part of this budget.'], 400);
}
if ($amount === false) {
    jout(['success' => false, 'error' => 'Enter a valid amount between ₹0.01 and ₹99,999,999.99.'], 400);
}
if (strlen($note) > 255) {
    jout(['success' => false, 'error' => 'Note must be 255 characters or fewer.'], 400);
}

$id = Security::insert($conn,
    "INSERT INTO settlements(workspace_id, payer_id, payee_id, amount, note, created_by) VALUES(?, ?, ?, ?, ?, ?)",
    [$wsId, $uid, $toId, $amount, $note !== '' ? $note : null, $uid],
    'iiissi');
if (!$id) {
    jout(['success' => false, 'error' => 'Could not record the settlement. Please try again.'], 500);
}

wsBump($conn, $wsId);
$version = (int) Security::fetchOne($conn, "SELECT version FROM workspaces WHERE id = ?", [$wsId], 'i')['version'];
jout(['success' => true, 'settlement_id' => $id, 'version' => $version]);
