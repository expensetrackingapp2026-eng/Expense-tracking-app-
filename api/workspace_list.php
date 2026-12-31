<?php
/**
 * GET api/workspace_list.php
 * My workspaces (with my balance in each) + pending invites for my email.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('GET');
$uid = wsAuth();

$rows = Security::fetchAll($conn,
    "SELECT w.id, w.name, w.version, m.role,
            (SELECT COUNT(*) FROM workspace_members mm
              WHERE mm.workspace_id = w.id AND mm.status = 'active') AS member_count
     FROM workspace_members m
     JOIN workspaces w ON w.id = m.workspace_id
     WHERE m.user_id = ? AND m.status = 'active'
     ORDER BY w.id DESC",
    [$uid], 'i');

$out = [];
foreach ($rows as $r) {
    $wsId = (int) $r['id'];
    // my net balance in this workspace
    $state = wsState($conn, $wsId, $uid);
    $myPaisa = $state['workspace']['my_paisa'];
    $out[] = [
        'id' => $wsId,
        'name' => $r['name'],
        'role' => $r['role'],
        'version' => (int) $r['version'],
        'member_count' => (int) $r['member_count'],
        'my_paisa' => $myPaisa,
        'my_net' => $myPaisa / 100,
    ];
}

$invites = Security::fetchAll($conn,
    "SELECT i.id, i.token, i.workspace_id, i.expires_at, w.name AS workspace_name, u.name AS inviter_name
     FROM workspace_invites i
     JOIN workspaces w ON w.id = i.workspace_id
     JOIN users u ON u.id = i.invited_by
     WHERE i.email = (SELECT email FROM users WHERE id = ?)
       AND i.status = 'pending' AND i.expires_at > NOW()
     ORDER BY i.id DESC",
    [$uid], 'i');
$inviteOut = [];
foreach ($invites as $i) {
    $inviteOut[] = [
        'id' => (int) $i['id'],
        'token' => $i['token'],
        'workspace_id' => (int) $i['workspace_id'],
        'workspace_name' => $i['workspace_name'],
        'inviter_name' => $i['inviter_name'],
        'expires_at' => $i['expires_at'],
    ];
}

jout(['success' => true, 'workspaces' => $out, 'invites' => $inviteOut]);
