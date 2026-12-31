<?php
/**
 * POST api/workspace_invite.php   { workspace_id, email }
 * Any active member can invite an existing user by email.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('POST');
$uid = wsAuth();
Security::verifyCsrf();
wsRate('workspace_invite', 20, 3600);

$wsId = wsId();
wsActiveMember($conn, $wsId, $uid);

$email = strtolower(trim($_POST['email'] ?? ''));
if (!Security::validateEmail($email)) {
    jout(['success' => false, 'error' => 'Enter a valid email address.'], 400);
}

$me = Security::fetchOne($conn, "SELECT email FROM users WHERE id = ?", [$uid], 'i');
if ($me && strtolower($me['email']) === $email) {
    jout(['success' => false, 'error' => 'You cannot invite yourself.'], 400);
}

$target = Security::fetchOne($conn, "SELECT id, name FROM users WHERE LOWER(email) = ?", [$email], 's');
if (!$target) {
    jout(['success' => false, 'error' => 'No account found with that email. Ask them to register first.'], 404);
}
$targetId = (int) $target['id'];

$existing = Security::fetchOne($conn,
    "SELECT id, status FROM workspace_members WHERE workspace_id = ? AND user_id = ?",
    [$wsId, $targetId], 'ii');
if ($existing && $existing['status'] === 'active') {
    jout(['success' => false, 'error' => $target['name'] . ' is already a member of this budget.'], 409);
}

$pending = Security::fetchOne($conn,
    "SELECT id FROM workspace_invites WHERE workspace_id = ? AND email = ? AND status = 'pending' AND expires_at > NOW()",
    [$wsId, $email], 'is');
if ($pending) {
    jout(['success' => false, 'error' => $target['name'] . ' already has a pending invite for this budget.'], 409);
}

$token = bin2hex(random_bytes(32));
$expires = date('Y-m-d H:i:s', time() + 7 * 86400);

$inviteId = Security::insert($conn,
    "INSERT INTO workspace_invites(workspace_id, invited_by, email, token, expires_at) VALUES(?, ?, ?, ?, ?)",
    [$wsId, $uid, $email, $token, $expires], 'iisss');
if (!$inviteId) {
    jout(['success' => false, 'error' => 'Could not create the invite. Please try again.'], 500);
}

wsBump($conn, $wsId); // owners/members see the new pending invite instantly

jout([
    'success' => true,
    'invite' => [
        'id' => $inviteId,
        'email' => $email,
        'name' => $target['name'],
        'token' => $token,
        'expires_at' => $expires,
        'link' => 'shared_budgets.php?token=' . $token,
    ],
]);
