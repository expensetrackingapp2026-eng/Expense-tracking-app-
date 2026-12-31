<?php
/**
 * POST api/workspace_leave.php   { workspace_id }
 * Active member leaves. If an owner leaves and others remain,
 * the earliest-joined remaining member is promoted to owner.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('POST');
$uid = wsAuth();
Security::verifyCsrf();
wsRate('workspace_leave', 10, 3600);

$wsId = wsId();
$me = wsActiveMember($conn, $wsId, $uid);

$others = Security::fetchAll($conn,
    "SELECT user_id, role FROM workspace_members
     WHERE workspace_id = ? AND status = 'active' AND user_id <> ?
     ORDER BY joined_at ASC, id ASC",
    [$wsId, $uid], 'ii');

$conn->begin_transaction();
try {
    if ($me['role'] === 'owner' && count($others) > 0) {
        // promote the earliest-joined remaining member
        Security::execute($conn,
            "UPDATE workspace_members SET role = 'owner' WHERE workspace_id = ? AND user_id = ?",
            [$wsId, (int) $others[0]['user_id']], 'ii');
    }
    Security::execute($conn,
        "UPDATE workspace_members SET status = 'left' WHERE workspace_id = ? AND user_id = ?",
        [$wsId, $uid], 'ii');
    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    jout(['success' => false, 'error' => 'Could not leave the workspace. Please try again.'], 500);
}

wsBump($conn, $wsId);
jout(['success' => true, 'workspace_id' => $wsId]);
