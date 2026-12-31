<?php
/**
 * POST api/invite_respond.php   { invite_id, action: accept | decline }
 * Also accepts { token, action } for invite links.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('POST');
$uid = wsAuth();
Security::verifyCsrf();
wsRate('invite_respond', 30, 60);

$action = $_POST['action'] ?? '';
if (!in_array($action, ['accept', 'decline'], true)) {
    jout(['success' => false, 'error' => 'Action must be "accept" or "decline".'], 400);
}

$invite = null;
if (!empty($_POST['invite_id'])) {
    $inviteId = Security::validateInt($_POST['invite_id']);
    if (!$inviteId) jout(['success' => false, 'error' => 'Invalid invite.'], 400);
    $invite = Security::fetchOne($conn, "SELECT * FROM workspace_invites WHERE id = ?", [$inviteId], 'i');
} elseif (!empty($_POST['token'])) {
    $token = preg_replace('/[^a-f0-9]/', '', (string) $_POST['token']);
    if (strlen($token) !== 64) jout(['success' => false, 'error' => 'Invalid invite link.'], 400);
    $invite = Security::fetchOne($conn, "SELECT * FROM workspace_invites WHERE token = ?", [$token], 's');
}
if (!$invite) {
    jout(['success' => false, 'error' => 'Invite not found.'], 404);
}

$myEmail = Security::fetchOne($conn, "SELECT email FROM users WHERE id = ?", [$uid], 'i');
if (!$myEmail || strtolower($myEmail['email']) !== strtolower($invite['email'])) {
    jout(['success' => false, 'error' => 'This invite was sent to a different email address.'], 403);
}
if ($invite['status'] !== 'pending') {
    jout(['success' => false, 'error' => 'This invite has already been ' . $invite['status'] . '.'], 409);
}
if (strtotime($invite['expires_at']) < time()) {
    Security::execute($conn, "UPDATE workspace_invites SET status = 'revoked' WHERE id = ?", [(int) $invite['id']], 'i');
    jout(['success' => false, 'error' => 'This invite has expired. Ask the sender to invite you again.'], 410);
}

$wsId = (int) $invite['workspace_id'];

if ($action === 'decline') {
    Security::execute($conn, "UPDATE workspace_invites SET status = 'declined' WHERE id = ?", [(int) $invite['id']], 'i');
    wsBump($conn, $wsId);
    jout(['success' => true, 'action' => 'declined', 'workspace_id' => $wsId]);
}

// accept
$conn->begin_transaction();
try {
    $existing = Security::fetchOne($conn,
        "SELECT id, status FROM workspace_members WHERE workspace_id = ? AND user_id = ?",
        [$wsId, $uid], 'ii');
    if ($existing) {
        Security::execute($conn,
            "UPDATE workspace_members SET status = 'active' WHERE id = ?",
            [(int) $existing['id']], 'i');
    } else {
        Security::execute($conn,
            "INSERT INTO workspace_members(workspace_id, user_id, role, status) VALUES(?, ?, 'member', 'active')",
            [$wsId, $uid], 'ii');
    }
    Security::execute($conn, "UPDATE workspace_invites SET status = 'accepted' WHERE id = ?", [(int) $invite['id']], 'i');
    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    error_log('[INVITE ACCEPT] ' . $e->getMessage());
    jout(['success' => false, 'error' => 'Could not accept the invite. Please try again.'], 500);
}

wsBump($conn, $wsId);

jout(['success' => true, 'action' => 'accepted', 'workspace_id' => $wsId]);
