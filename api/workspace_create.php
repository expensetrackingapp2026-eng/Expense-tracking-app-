<?php
/**
 * POST api/workspace_create.php   { name }
 * Creates a shared budget workspace; caller becomes owner.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('POST');
$uid = wsAuth();
Security::verifyCsrf();
wsRate('workspace_create', 10, 3600);

$name = Security::sanitizeString($_POST['name'] ?? '');
if (strlen($name) < 2 || strlen($name) > 100) {
    jout(['success' => false, 'error' => 'Workspace name must be 2–100 characters.'], 400);
}

$conn->begin_transaction();
try {
    $wsId = Security::insert($conn,
        "INSERT INTO workspaces(name, created_by) VALUES(?, ?)",
        [$name, $uid], 'si');
    if (!$wsId) throw new Exception('workspace insert failed');

    $ok = Security::execute($conn,
        "INSERT INTO workspace_members(workspace_id, user_id, role, status) VALUES(?, ?, 'owner', 'active')",
        [$wsId, $uid], 'ii');
    if (!$ok) throw new Exception('member insert failed');

    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    error_log('[WS CREATE] ' . $e->getMessage());
    jout(['success' => false, 'error' => 'Could not create the workspace. Please try again.'], 500);
}

jout(['success' => true, 'workspace' => ['id' => $wsId, 'name' => $name, 'version' => 1]]);
