<?php
/**
 * Bank Account Dashboard — totals, account cards, recent transactions and
 * account-wise income / expense. All data is entered manually by the user;
 * no real bank connection is simulated.
 */
include("config/database.php");
require_once __DIR__ . '/config/banking.php';

Security::requireAuth();

$user_id = Security::getUserId();
$user_name = Security::getUserName();

// ── Actions (set default, activate/deactivate, delete) ─────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::verifyCsrf();

    $action = (string) ($_POST['action'] ?? '');
    $id = Security::validateInt($_POST['id'] ?? 0);

    if (!$id) {
        Banking::flash('Invalid bank account.', 'danger');
    } elseif ($action === 'default') {
        $res = Banking::setDefault($conn, $user_id, $id);
        Banking::flash($res['ok'] ? 'Default bank account updated.' : $res['error'], $res['ok'] ? 'success' : 'danger');
    } elseif ($action === 'toggle') {
        $res = Banking::toggleActive($conn, $user_id, $id);
        if ($res['ok']) {
            Banking::flash($res['is_active'] ? 'Bank account activated.' : 'Bank account deactivated.');
        } else {
            Banking::flash($res['error'], 'danger');
        }
    } elseif ($action === 'delete') {
        $res = Banking::deleteAccount($conn, $user_id, $id);
        Banking::flash($res['ok'] ? 'Bank account deleted.' : $res['error'], $res['ok'] ? 'success' : 'danger');
    } else {
        Banking::flash('Unknown action.', 'danger');
    }
    header("Location: bank_accounts.php");
    exit();
}

$flash = Banking::takeFlash();

$accounts = Banking::accountsForUser($conn, $user_id);
$total_accounts = count($accounts);
$active_accounts = 0;
$total_available = 0.0;
$default_account_id = 0;
foreach ($accounts as $a) {
    if ((int) $a['is_active'] === 1) {
        $active_accounts++;
        $total_available += (float) $a['current_balance'];
    }
    if ((int) $a['is_default'] === 1) $default_account_id = (int) $a['id'];
}
$total_available = round($total_available, 2);

// Account-wise income and expenses (all time, from the bank ledger).
$stats_rows = Security::fetchAll($conn,
    "SELECT bank_account_id,
            COALESCE(SUM(CASE WHEN transaction_type = 'credit' AND source_type = 'income' THEN amount ELSE 0 END), 0) AS income,
            COALESCE(SUM(CASE WHEN transaction_type = 'debit'  AND source_type = 'expense' THEN amount ELSE 0 END), 0) AS expense,
            COUNT(CASE WHEN source_type IN ('income','expense') THEN 1 END) AS txn_count
       FROM bank_transactions
      WHERE user_id = ?
      GROUP BY bank_account_id",
    [$user_id], "i");
$stats = [];
$bank_income_total = 0.0;
$bank_expense_total = 0.0;
foreach ($stats_rows as $r) {
    $bid = (int) $r['bank_account_id'];
    $stats[$bid] = [
        'income' => (float) $r['income'],
        'expense' => (float) $r['expense'],
        'count' => (int) $r['txn_count'],
    ];
    $bank_income_total += (float) $r['income'];
    $bank_expense_total += (float) $r['expense'];
}

// Recent bank transactions (credits, debits and opening balance entries).
$recent = Security::fetchAll($conn,
    "SELECT bt.*, ba.bank_name, ba.nickname, ba.account_number
       FROM bank_transactions bt
       JOIN bank_accounts ba ON ba.id = bt.bank_account_id AND ba.user_id = bt.user_id
      WHERE bt.user_id = ?
      ORDER BY bt.transaction_date DESC, bt.id DESC
      LIMIT 8",
    [$user_id], "i");

$fmt = function ($v) { return number_format((float) $v, 2); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?php echo htmlspecialchars(Security::csrfToken()); ?>">
<title>Bank Accounts - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'bank_accounts'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Banking · Manual ledger</div>
    <h3>Bank accounts</h3>
    <div class="sub">Track your accounts, balances and spending in one place.</div>
  </div>
  <div class="chip-row">
    <a href="bank_account_form.php" class="btn btn-success btn-add-bank">+ Add Bank Account</a>
    <a href="view_expense.php" class="btn btn-secondary btn-sm">View transactions</a>
  </div>
</div>

<?php if ($flash) { ?>
<div class="alert alert-<?php echo $flash['type'] === 'danger' ? 'danger' : 'success'; ?>">
  <?php echo htmlspecialchars($flash['msg']); ?>
</div>
<?php } ?>

<!-- Hero: total available balance -->
<div class="balance-hero bank-hero mb-3">
  <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
    <div>
      <div class="bh-label">Total available balance</div>
      <div class="bh-amount" style="color: <?php echo $total_available >= 0 ? 'var(--text-primary)' : 'var(--expense)'; ?>;">
        ₹<?php echo $fmt($total_available); ?>
      </div>
      <div class="bh-split">
        <div>
          <div class="k">Bank accounts</div>
          <div class="v"><?php echo $total_accounts; ?> total · <?php echo $active_accounts; ?> active</div>
        </div>
        <div>
          <div class="k">Income (bank ledger)</div>
          <div class="v in">₹<?php echo $fmt($bank_income_total); ?></div>
        </div>
        <div>
          <div class="k">Expenses (bank ledger)</div>
          <div class="v out">₹<?php echo $fmt($bank_expense_total); ?></div>
        </div>
      </div>
    </div>
    <a href="bank_account_form.php" class="chip">+ Add Bank Account</a>
  </div>
</div>

<!-- Stat cards -->
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="stat-card">
      <div class="stat-ico">🏦</div>
      <h6>Total bank accounts</h6>
      <div class="stat-value"><?php echo $total_accounts; ?></div>
      <div class="stat-sub"><?php echo $active_accounts; ?> active</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card income">
      <div class="stat-ico">💰</div>
      <h6>Total available balance</h6>
      <div class="stat-value <?php echo $total_available >= 0 ? 'pos' : 'neg'; ?>">₹<?php echo $fmt($total_available); ?></div>
      <div class="stat-sub">active accounts</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card expense">
      <div class="stat-ico">📤</div>
      <h6>Bank expenses</h6>
      <div class="stat-value neg">₹<?php echo $fmt($bank_expense_total); ?></div>
      <div class="stat-sub">all time</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card">
      <div class="stat-ico">📥</div>
      <h6>Bank income</h6>
      <div class="stat-value pos">₹<?php echo $fmt($bank_income_total); ?></div>
      <div class="stat-sub">all time</div>
    </div>
  </div>
</div>

<!-- Account cards -->
<div class="d-flex justify-content-between align-items-center mb-2">
  <h5 class="mb-0">Your bank accounts</h5>
  <span class="text-muted" style="font-size: .78rem;">Account numbers are masked</span>
</div>

<?php if (empty($accounts)) { ?>
<div class="card mb-3">
  <div class="card-body">
    <div class="empty-state py-4">
      <div class="icon">🏦</div>
      <p class="mb-1">No bank accounts added yet.</p>
      <p class="mb-0" style="font-size: .82rem;">Add your first account to track balances and link your expenses and income.</p>
      <a href="bank_account_form.php" class="btn btn-success btn-sm">+ Add Bank Account</a>
    </div>
  </div>
</div>
<?php } else { ?>
<div class="row g-3 mb-3">
  <?php foreach ($accounts as $a) {
      $aid = (int) $a['id'];
      $is_active = (int) $a['is_active'] === 1;
      $is_default = (int) $a['is_default'] === 1;
      $st = $stats[$aid] ?? ['income' => 0.0, 'expense' => 0.0, 'count' => 0];
      $nick = trim((string) ($a['nickname'] ?? ''));
  ?>
  <div class="col-12 col-md-6 col-xl-4">
    <div class="bank-card<?php echo $is_active ? '' : ' inactive'; ?><?php echo $is_default ? ' is-default' : ''; ?>">
      <div class="bank-card-top">
        <div class="bank-chip bank-logo" title="<?php echo htmlspecialchars($a['bank_name']); ?>"><?php echo htmlspecialchars(Banking::bankCode($a['bank_name'])); ?></div>
        <div class="bank-titles">
          <div class="bank-name"><?php echo htmlspecialchars($a['bank_name']); ?></div>
          <?php if ($nick !== '') { ?><div class="bank-nick"><?php echo htmlspecialchars($nick); ?></div><?php } ?>
        </div>
        <div class="bank-badges">
          <?php if ($is_default) { ?><span class="bank-badge default">Default</span><?php } ?>
          <?php if ($is_active) { ?><span class="bank-badge on">Active</span><?php } else { ?><span class="bank-badge off">Inactive</span><?php } ?>
        </div>
      </div>

      <div class="bank-number-row">
        <span class="bank-masked mono"><?php echo htmlspecialchars(Banking::maskAccount($a['account_number'])); ?></span>
        <span class="bank-type-pill"><?php echo htmlspecialchars($a['account_type']); ?></span>
      </div>

      <div class="bank-balance-block">
        <span class="bank-bal-label">Current balance</span>
        <span class="bank-balance <?php echo (float) $a['current_balance'] < 0 ? 'neg' : ''; ?>">₹<?php echo $fmt($a['current_balance']); ?></span>
      </div>

      <div class="bank-meta">
        <div><span>Holder</span><b><?php echo htmlspecialchars($a['account_holder_name']); ?></b></div>
        <div><span>IFSC</span><b class="mono"><?php echo htmlspecialchars($a['ifsc_code']); ?></b></div>
        <div><span>Branch</span><b><?php echo htmlspecialchars($a['branch_name']); ?></b></div>
        <div><span>Opening</span><b>₹<?php echo $fmt($a['opening_balance']); ?></b></div>
        <div><span>Status</span><b><?php echo $is_active ? 'Active' : 'Inactive'; ?></b></div>
        <div><span>Added on</span><b><?php echo htmlspecialchars(date('d M Y', strtotime((string) $a['created_at']))); ?></b></div>
      </div>

      <div class="bank-flow">
        <div class="in"><span>Income</span><b>+₹<?php echo $fmt($st['income']); ?></b></div>
        <div class="out"><span>Expenses</span><b>−₹<?php echo $fmt($st['expense']); ?></b></div>
        <div class="cnt"><span>Txns</span><b><?php echo (int) $st['count']; ?></b></div>
      </div>

      <div class="bank-actions">
        <a href="bank_account_details.php?id=<?php echo $aid; ?>" class="btn btn-secondary btn-sm">View details</a>
        <a href="bank_account_form.php?id=<?php echo $aid; ?>" class="btn btn-secondary btn-sm">Edit</a>
        <?php if ($is_active && !$is_default) { ?>
        <form method="POST" class="d-inline">
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="action" value="default">
          <input type="hidden" name="id" value="<?php echo $aid; ?>">
          <button type="submit" class="btn btn-secondary btn-sm">Set default</button>
        </form>
        <?php } ?>
        <form method="POST" class="d-inline">
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="action" value="toggle">
          <input type="hidden" name="id" value="<?php echo $aid; ?>">
          <button type="submit" class="btn btn-secondary btn-sm"><?php echo $is_active ? 'Deactivate' : 'Activate'; ?></button>
        </form>
        <?php if ($st['count'] === 0) { ?>
        <form method="POST" class="d-inline" onsubmit="return confirm('Delete this bank account? This cannot be undone.');">
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?php echo $aid; ?>">
          <button type="submit" class="btn btn-danger btn-sm">Delete</button>
        </form>
        <?php } else { ?>
        <span class="chip" title="Accounts with linked transactions cannot be deleted. Deactivate instead.">Delete locked</span>
        <?php } ?>
      </div>
    </div>
  </div>
  <?php } ?>
</div>
<?php } ?>

<div class="row g-3 mb-3">
  <!-- Account-wise income & expenses -->
  <div class="col-lg-6">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Account-wise income &amp; expenses</h5>
        <span class="text-muted" style="font-size: .78rem;">All time</span>
      </div>
      <div class="card-body p-0">
        <?php if (empty($accounts)) { ?>
        <div class="empty-state py-4"><div class="icon">📊</div><p class="mb-0">No accounts to summarise yet.</p></div>
        <?php } else { ?>
        <div class="table-responsive">
          <table class="table table-striped mb-0 align-middle bank-table">
            <thead>
              <tr><th>Account</th><th class="text-end">Income</th><th class="text-end">Expenses</th><th class="text-end">Net</th></tr>
            </thead>
            <tbody>
              <?php foreach ($accounts as $a) {
                  $aid = (int) $a['id'];
                  $st = $stats[$aid] ?? ['income' => 0.0, 'expense' => 0.0, 'count' => 0];
                  $net = $st['income'] - $st['expense'];
              ?>
              <tr>
                <td>
                  <a href="bank_account_details.php?id=<?php echo $aid; ?>" class="text-decoration-none">
                    <b><?php echo htmlspecialchars(Banking::displayName($a)); ?></b>
                  </a>
                  <div class="text-muted" style="font-size: .74rem;">
                    <?php echo htmlspecialchars($a['bank_name']); ?> · <?php echo htmlspecialchars(Banking::maskAccount($a['account_number'])); ?>
                  </div>
                </td>
                <td class="text-end" style="color: var(--income);">+₹<?php echo $fmt($st['income']); ?></td>
                <td class="text-end" style="color: var(--expense);">−₹<?php echo $fmt($st['expense']); ?></td>
                <td class="text-end fw-semibold" style="color: <?php echo $net >= 0 ? 'var(--income)' : 'var(--expense)'; ?>;">
                  ₹<?php echo $fmt($net); ?>
                </td>
              </tr>
              <?php } ?>
            </tbody>
          </table>
        </div>
        <?php } ?>
      </div>
    </div>
  </div>

  <!-- Recent bank transactions -->
  <div class="col-lg-6">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Recent transactions</h5>
        <span class="text-muted" style="font-size: .78rem;">Latest 8</span>
      </div>
      <div class="card-body p-0 px-3">
        <?php if (empty($recent)) { ?>
        <div class="empty-state py-4">
          <div class="icon">🧾</div>
          <p class="mb-1">No bank transactions yet.</p>
          <p class="mb-0" style="font-size: .8rem;">Link a bank account when you add an expense or income.</p>
        </div>
        <?php } else { ?>
        <div class="txn-list">
          <?php foreach ($recent as $t) {
              $is_credit = $t['transaction_type'] === 'credit';
              $label = Banking::displayName(['nickname' => $t['nickname'], 'bank_name' => $t['bank_name']]);
              $title = trim((string) ($t['description'] ?? ''));
              if ($title === '') $title = $t['source_type'] === 'opening_balance' ? 'Opening balance' : ucfirst($t['source_type']);
          ?>
          <div class="txn">
            <div class="txn-ico <?php echo $is_credit ? 'income' : 'expense'; ?>"><?php echo $t['source_type'] === 'opening_balance' ? '🏁' : ($is_credit ? '＋' : '−'); ?></div>
            <div class="txn-main">
              <div class="txn-title"><?php echo htmlspecialchars($title); ?></div>
              <div class="txn-sub">
                <?php echo htmlspecialchars($label); ?> · <?php echo htmlspecialchars(Banking::maskAccount($t['account_number'])); ?>
                · <?php echo htmlspecialchars((string) $t['transaction_date']); ?>
              </div>
            </div>
            <div class="txn-amt <?php echo $is_credit ? 'income' : 'expense'; ?>">
              <?php echo $is_credit ? '+' : '−'; ?>₹<?php echo $fmt($t['amount']); ?>
            </div>
          </div>
          <?php } ?>
        </div>
        <?php } ?>
      </div>
    </div>
  </div>
</div>

<div class="card mb-3">
  <div class="card-body d-flex justify-content-between align-items-center gap-3 flex-wrap">
    <div style="max-width: 720px;">
      <div class="eyebrow">Security &amp; privacy</div>
      <p class="mb-0" style="font-size: .84rem; color: var(--text-secondary);">
        Balances are based only on the numbers you enter and the transactions you record here.
        We never ask for or store internet banking passwords, ATM PINs, CVVs or OTPs,
        and we do not connect to your bank.
      </p>
    </div>
    <span class="chip">Manual accounts only</span>
  </div>
</div>

<a href="dashboard.php" class="btn btn-secondary">← Back to dashboard</a>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
