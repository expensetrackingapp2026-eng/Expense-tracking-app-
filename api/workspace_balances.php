<?php
/**
 * GET api/workspace_balances.php?id=<workspace_id>
 * Group balances only: per-member net + minimum "who owes whom" transfers.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('GET');
$uid = wsAuth();

$wsId = wsId();
wsActiveMember($conn, $wsId, $uid);

$state = wsState($conn, $wsId, $uid);
$ws = Security::fetchOne($conn, "SELECT name, version FROM workspaces WHERE id = ?", [$wsId], 'i');

jout([
    'success'    => true,
    'workspace'  => ['id' => $wsId, 'name' => $ws['name'], 'version' => (int) $ws['version']],
    'members'    => $state['members'],
    'transfers'  => $state['transfers'],
    'my_paisa'   => $state['workspace']['my_paisa'],
]);
