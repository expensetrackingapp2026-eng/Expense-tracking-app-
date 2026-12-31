<?php
/**
 * GET api/workspace_state.php?id=<workspace_id>
 * Full workspace state: members + balances, expenses with split lines,
 * settlements, transfers (who owes whom), pending invites, version.
 * Initial page load and every refresh after an SSE "version" event.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('GET');
$uid = wsAuth();

$wsId = wsId();
$me = wsActiveMember($conn, $wsId, $uid);

$state = wsState($conn, $wsId, $uid);
$state['workspace']['role'] = $me['role'];
$state['viewer_id'] = $uid;

jout(['success' => true] + $state);
