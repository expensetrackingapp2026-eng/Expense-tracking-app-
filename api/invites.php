<?php
/**
 * GET api/invites.php
 * Pending workspace invitations addressed to my email.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('GET');
$uid = wsAuth();

$invites = Security::fetchAll($conn,
    "SELECT i.id, i.token, i.workspace_id, i.expires_at, w.name AS workspace_name, u.name AS inviter_name
     FROM workspace_invites i
     JOIN workspaces w ON w.id = i.workspace_id
     JOIN users u ON u.id = i.invited_by
     WHERE i.email = (SELECT email FROM users WHERE id = ?)
       AND i.status = 'pending' AND i.expires_at > NOW()
     ORDER BY i.id DESC",
    [$uid], 'i');

$out = [];
foreach ($invites as $i) {
    $out[] = [
        'id' => (int) $i['id'],
        'token' => $i['token'],
        'workspace_id' => (int) $i['workspace_id'],
        'workspace_name' => $i['workspace_name'],
        'inviter_name' => $i['inviter_name'],
        'expires_at' => $i['expires_at'],
    ];
}
jout(['success' => true, 'invites' => $out]);
