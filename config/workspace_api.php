<?php
/**
 * Shared helpers for the Shared Budgets API endpoints.
 * Requires config/database.php (session, security headers) already loaded.
 */
require_once __DIR__ . '/split_engine.php';

// ── JSON + guards ───────────────────────────────────────────────────
function jout(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit();
}

function wsMethod(string $method = 'POST'): void {
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        jout(['success' => false, 'error' => "$method required."], 405);
    }
}

function wsAuth(): int {
    if (empty($_SESSION['user_id'])) {
        jout(['success' => false, 'error' => 'Login required.'], 401);
    }
    return (int) $_SESSION['user_id'];
}

function wsRate(string $key, int $max, int $window): void {
    $rate = Security::checkRateLimit($key, $max, $window);
    if (!$rate['allowed']) {
        jout(['success' => false, 'error' => $rate['message']], 429);
    }
}

function wsId(string $field = 'workspace_id'): int {
    $val = $_REQUEST[$field] ?? $_REQUEST['id'] ?? '';
    $id = Security::validateInt($val);
    if (!$id) jout(['success' => false, 'error' => 'Invalid workspace.'], 400);
    return $id;
}

// ── Membership ──────────────────────────────────────────────────────
function wsMembership(mysqli $conn, int $wsId, int $uid): ?array {
    return Security::fetchOne($conn,
        "SELECT m.id AS member_id, m.role, m.status, m.joined_at,
                w.id, w.name, w.version, w.created_by
         FROM workspace_members m
         JOIN workspaces w ON w.id = m.workspace_id
         WHERE m.workspace_id = ? AND m.user_id = ?",
        [$wsId, $uid], 'ii');
}

function wsActiveMember(mysqli $conn, int $wsId, int $uid): array {
    $m = wsMembership($conn, $wsId, $uid);
    if (!$m || $m['status'] !== 'active') {
        jout(['success' => false, 'error' => 'You are not an active member of this budget.'], 404);
    }
    return $m;
}

function wsBump(mysqli $conn, int $wsId): void {
    Security::execute($conn, "UPDATE workspaces SET version = version + 1 WHERE id = ?", [$wsId], 'i');
}

// ── Full workspace state (initial load + post-mutation refresh) ─────
function wsState(mysqli $conn, int $wsId, int $viewerId): array {
    $ws = Security::fetchOne($conn, "SELECT id, name, version, created_by FROM workspaces WHERE id = ?", [$wsId], 'i');

    $members = Security::fetchAll($conn,
        "SELECT m.user_id, m.role, m.status, m.joined_at, u.name, u.email
         FROM workspace_members m JOIN users u ON u.id = m.user_id
         WHERE m.workspace_id = ?
         ORDER BY m.status DESC, m.joined_at ASC, m.id ASC",
        [$wsId], 'i');

    $expenses = Security::fetchAll($conn,
        "SELECT e.id, e.user_id AS payer_id, pu.name AS payer_name, e.title, e.amount,
                e.category, e.expense_date, e.description, e.split_type, e.created_at
         FROM expenses e JOIN users pu ON pu.id = e.user_id
         WHERE e.workspace_id = ?
         ORDER BY e.expense_date DESC, e.id DESC",
        [$wsId], 'i');

    $splitRows = Security::fetchAll($conn,
        "SELECT s.expense_id, s.user_id, s.share_amount, u.name
         FROM expense_splits s
         JOIN expenses e ON e.id = s.expense_id
         JOIN users u ON u.id = s.user_id
         WHERE e.workspace_id = ?
         ORDER BY u.name ASC",
        [$wsId], 'i');
    $splitsByExpense = [];
    foreach ($splitRows as $s) {
        $splitsByExpense[(int) $s['expense_id']][] = [
            'user_id'    => (int) $s['user_id'],
            'name'       => $s['name'],
            'amount'     => (float) $s['share_amount'],
            'amount_paisa' => SplitEngine::toPaisa($s['share_amount']),
        ];
    }

    $settlements = Security::fetchAll($conn,
        "SELECT s.id, s.payer_id, pu.name AS payer_name, s.payee_id, ru.name AS payee_name,
                s.amount, s.note, s.created_at
         FROM settlements s
         JOIN users pu ON pu.id = s.payer_id
         JOIN users ru ON ru.id = s.payee_id
         WHERE s.workspace_id = ?
         ORDER BY s.id DESC LIMIT 100",
        [$wsId], 'i');

    // Balances over every user that has rows in this workspace
    $balInput = [];
    foreach ($expenses as $e) {
        $balInput[] = [
            'user_id' => (int) $e['payer_id'],
            'amount'  => $e['amount'],
            'splits'  => $splitsByExpense[(int) $e['id']] ?? [],
        ];
    }
    $setInput = [];
    foreach ($settlements as $s) {
        $setInput[] = ['payer_id' => (int) $s['payer_id'], 'payee_id' => (int) $s['payee_id'], 'amount' => $s['amount']];
    }
    $net = SplitEngine::balances($balInput, $setInput);

    $nameOf = [];
    foreach ($members as $m) $nameOf[(int) $m['user_id']] = $m['name'];
    foreach ($expenses as $e) if (!isset($nameOf[(int) $e['payer_id']])) $nameOf[(int) $e['payer_id']] = $e['payer_name'];

    $memberOut = [];
    foreach ($members as $m) {
        $uid = (int) $m['user_id'];
        $paisa = $net[$uid] ?? 0;
        $memberOut[] = [
            'user_id'  => $uid,
            'name'     => $m['name'],
            'email'    => $m['email'],
            'role'     => $m['role'],
            'status'   => $m['status'],
            'joined_at'=> $m['joined_at'],
            'net_paisa'=> $paisa,
            'net'      => $paisa / 100,
        ];
    }
    // anyone with a net balance who is not an active member (left users already listed)
    foreach ($net as $uid => $paisa) {
        if (!isset($nameOf[$uid])) $nameOf[$uid] = 'Unknown';
    }

    $transfers = [];
    foreach (SplitEngine::transfers($net) as $t) {
        $transfers[] = [
            'from'      => $t['from'],
            'to'        => $t['to'],
            'from_name' => $nameOf[$t['from']] ?? 'Unknown',
            'to_name'   => $nameOf[$t['to']] ?? 'Unknown',
            'paisa'     => $t['paisa'],
            'amount'    => $t['paisa'] / 100,
            'mine'      => ($t['from'] === $viewerId),
        ];
    }

    $expenseOut = [];
    foreach ($expenses as $e) {
        $expenseOut[] = [
            'id'          => (int) $e['id'],
            'title'       => $e['title'],
            'amount'      => (float) $e['amount'],
            'payer_id'    => (int) $e['payer_id'],
            'payer_name'  => $e['payer_name'],
            'category'    => $e['category'],
            'expense_date'=> $e['expense_date'],
            'description' => $e['description'],
            'split_type'  => $e['split_type'],
            'created_at'  => $e['created_at'],
            'splits'      => $splitsByExpense[(int) $e['id']] ?? [],
        ];
    }

    $settleOut = [];
    foreach ($settlements as $s) {
        $settleOut[] = [
            'id'         => (int) $s['id'],
            'payer_id'   => (int) $s['payer_id'],
            'payer_name' => $s['payer_name'],
            'payee_id'   => (int) $s['payee_id'],
            'payee_name' => $s['payee_name'],
            'amount'     => (float) $s['amount'],
            'note'       => $s['note'],
            'created_at' => $s['created_at'],
        ];
    }

    $invites = Security::fetchAll($conn,
        "SELECT i.id, i.email, i.status, i.expires_at, i.created_at, u.name AS inviter_name
         FROM workspace_invites i JOIN users u ON u.id = i.invited_by
         WHERE i.workspace_id = ? AND i.status = 'pending' AND i.expires_at > NOW()
         ORDER BY i.id DESC",
        [$wsId], 'i');
    $inviteOut = [];
    foreach ($invites as $i) {
        $inviteOut[] = [
            'id' => (int) $i['id'],
            'email' => $i['email'],
            'inviter_name' => $i['inviter_name'],
            'expires_at' => $i['expires_at'],
            'created_at' => $i['created_at'],
        ];
    }

    return [
        'workspace' => [
            'id'      => (int) $ws['id'],
            'name'    => $ws['name'],
            'version' => (int) $ws['version'],
            'role'    => null, // filled by caller
            'my_paisa'=> $net[$viewerId] ?? 0,
            'my_net'  => ($net[$viewerId] ?? 0) / 100,
        ],
        'members'    => $memberOut,
        'expenses'   => $expenseOut,
        'settlements'=> $settleOut,
        'transfers'  => $transfers,
        'invites'    => $inviteOut,
    ];
}
