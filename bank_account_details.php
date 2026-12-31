<?php
/**
 * Complete details + ledger of one bank account (owner only).
 */
include("config/database.php");
require_once __DIR__ . '/config/banking.php';

Security::requireAuth();

$user_id = Security::getUserId();
$id = Security::validateInt($_GET['id'] ?? $_POST['id'] ?? 0) ?: 0;
if (!$id) {
    header("Location: bank_accounts.php");
    exit();
}

$account = Banking::getAccount($conn, $user_id, $id);
if (!$account) {
    Banking::flash('Bank account not found.', 'danger');
    header("Location: bank_accounts.php");
    exit();
}

// ── Actions ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::verifyCsrf();
    $action = (string) ($_POST['action'] ?? '');
    $target = 'bank_account_details.php?id=' . $id;

    if ($action === 'default') {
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
        header("Location: bank_accounts.php");
        exit();
    }
    header("Location: " . $target);
    exit();
}

$flash = Banking::takeFlash();

$transactions = Security::fetchAll($conn,
    "SELECT * FROM bank_transactions WHERE bank_account_id = ? AND user_id = ?
      ORDER BY transaction_date DESC, id DESC LIMIT 300",
    [$id, $user_id], "ii");

$totals = Security::fetchOne($conn,
    "SELECT
        COALESCE(SUM(CASE WHEN transaction_type = 'credit' AND source_type = 'income' THEN amount ELSE 0 END), 0) AS income,
        COALESCE(SUM(CASE WHEN transaction_type = 'debit'  AND source_type = 'expense' THEN amount ELSE 0 END), 0) AS expense
       FROM bank_transactions WHERE bank_account_id = ? AND user_id = ?",
    [$id, $user_id], "ii");

$is_active = (int) $account['is_active'] === 1;
$is_default = (int) $account['is_default'] === 1;
$fmt = function ($v) { return number_format((float) $v, 2); };
$masked = Banking::maskAccount($account['account_number']);
$source_labels = [
    'expense' => 'Expense',
    'income' => 'Income',
    'opening_balance' => 'Opening balance',
    'adjustment' => 'Adjustment',
    'transfer' => 'Transfer',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars(Banking::displayName($account)); ?> - Bank Account</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'bank_accounts'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Bank account</div>
    <h3><?php echo htmlspecialchars(Banking::displayName($account)); ?></h3>
    <div class="sub"><?php echo htmlspecialchars($account['bank_name']); ?> · <?php echo htmlspecialchars($account['account_type']); ?> account</div>
  </div>
  <div class="chip-row">
    <a href="bank_account_form.php?id=<?php echo $id; ?>" class="btn btn-success btn-sm">Edit account</a>
    <a href="bank_accounts.php" class="btn btn-secondary btn-sm">← All accounts</a>
  </div>
</div>

<?php if ($flash) { ?>
<div class="alert alert-<?php echo $flash['type'] === 'danger' ? 'danger' : 'success'; ?>">
  <?php echo htmlspecialchars($flash['msg']); ?>
</div>
<?php } ?>

<!-- Hero -->
<div class="balance-hero bank-hero mb-3">
  <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
    <div>
      <div class="bh-label">Current balance</div>
      <div class="bh-amount" style="color: <?php echo (float) $account['current_balance'] >= 0 ? 'var(--text-primary)' : 'var(--expense)'; ?>;">
        ₹<?php echo $fmt($account['current_balance']); ?>
      </div>
      <div class="bh-split">
        <div>
          <div class="k">Opening balance</div>
          <div class="v">₹<?php echo $fmt($account['opening_balance']); ?></div>
        </div>
        <div>
          <div class="k">Income</div>
          <div class="v in">+₹<?php echo $fmt($totals['income']); ?></div>
        </div>
        <div>
          <div class="k">Expenses</div>
          <div class="v out">−₹<?php echo $fmt($totals['expense']); ?></div>
        </div>
      </div>
    </div>
    <div class="bank-badges">
      <?php if ($is_default) { ?><span class="bank-badge default">Default</span><?php } ?>
      <?php if ($is_active) { ?><span class="bank-badge on">Active</span><?php } else { ?><span class="bank-badge off">Inactive</span><?php } ?>
    </div>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Account details</h5></div>
      <div class="card-body">
        <div class="bank-detail-grid">
          <div><span>Bank name</span><b><?php echo htmlspecialchars($account['bank_name']); ?></b></div>
          <div><span>Account nickname</span><b><?php echo htmlspecialchars(trim((string) $account['nickname']) !== '' ? $account['nickname'] : '—'); ?></b></div>
          <div><span>Account holder name</span><b><?php echo htmlspecialchars($account['account_holder_name']); ?></b></div>
          <div><span>Account type</span><b><?php echo htmlspecialchars($account['account_type']); ?></b></div>
          <div>
            <span>Account number</span>
            <b class="mono"><?php echo htmlspecialchars($masked); ?></b>
          </div>
          <div><span>IFSC code</span><b class="mono"><?php echo htmlspecialchars($account['ifsc_code']); ?></b></div>
          <div><span>Branch name</span><b><?php echo htmlspecialchars($account['branch_name']); ?></b></div>
          <div><span>Opening balance</span><b>₹<?php echo $fmt($account['opening_balance']); ?></b></div>
          <div><span>Current balance</span><b>₹<?php echo $fmt($account['current_balance']); ?></b></div>
          <div><span>Default account</span><b><?php echo $is_default ? 'Yes' : 'No'; ?></b></div>
          <div><span>Status</span><b><?php echo $is_active ? 'Active' : 'Inactive'; ?></b></div>
          <div><span>Added on</span><b><?php echo htmlspecialchars(date('d M Y', strtotime((string) $account['created_at']))); ?></b></div>
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card mb-3">
      <div class="card-header"><h5 class="mb-0">Manage account</h5></div>
      <div class="card-body">
        <div class="d-flex gap-2 flex-wrap mb-3">
          <a href="bank_account_form.php?id=<?php echo $id; ?>" class="btn btn-secondary btn-sm">Edit details</a>
          <a href="add_expense.php" class="btn btn-secondary btn-sm">+ Add expense</a>
          <a href="add_income.php" class="btn btn-secondary btn-sm">+ Add income</a>
        </div>
        <div class="d-flex gap-2 flex-wrap mb-3">
          <?php if ($is_active && !$is_default) { ?>
          <form method="POST" class="d-inline">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="default">
            <button type="submit" class="btn btn-secondary btn-sm">Set as default</button>
          </form>
          <?php } ?>
          <form method="POST" class="d-inline">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="toggle">
            <button type="submit" class="btn btn-secondary btn-sm"><?php echo $is_active ? 'Deactivate account' : 'Activate account'; ?></button>
          </form>
        </div>
        <form method="POST" onsubmit="return confirm('Delete this bank account? This cannot be undone.');">
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="action" value="delete">
          <button type="submit" class="btn btn-danger btn-sm">Delete account</button>
        </form>
        <p class="text-muted mt-2 mb-0" style="font-size: .78rem;">
          Accounts with linked transactions cannot be deleted. Deactivate them instead.
        </p>
      </div>
    </div>

    <div class="card">
      <div class="card-body">
        <div class="eyebrow mb-2">Connection type</div>
        <p class="mb-2" style="font-size: .85rem; color: var(--text-secondary);">
          This is a manually managed account. No real bank connection is active.
        </p>
        <span class="chip">Manual · Account Aggregator ready</span>
      </div>
    </div>
  </div>
</div>

<!-- Ledger -->
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <h5 class="mb-0">Transaction history</h5>
    <span class="text-muted" style="font-size: .78rem;"><?php echo count($transactions); ?> entr<?php echo count($transactions) === 1 ? 'y' : 'ies'; ?></span>
  </div>
  <div class="card-body p-0">
    <?php if (empty($transactions)) { ?>
    <div class="empty-state py-4">
      <div class="icon">🧾</div>
      <p class="mb-1">No transactions for this account yet.</p>
      <p class="mb-0" style="font-size: .82rem;">Link this account when you add an expense or income.</p>
    </div>
    <?php } else { ?>
    <div class="table-responsive">
      <table class="table table-striped mb-0 align-middle bank-table">
        <thead>
          <tr>
            <th>Date</th><th>Description</th><th>Type</th>
            <th class="text-end">Amount</th><th class="text-end">Balance after</th><th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($transactions as $t) {
              $is_credit = $t['transaction_type'] === 'credit';
              $src = $t['source_type'];
              $label = $source_labels[$src] ?? ucfirst($src);
              $title = trim((string) ($t['description'] ?? ''));
              if ($title === '') $title = $label;
              $edit_href = '';
              if ($src === 'expense' && !empty($t['source_id'])) $edit_href = 'edit_expense.php?id=' . (int) $t['source_id'];
              if ($src === 'income' && !empty($t['source_id'])) $edit_href = 'add_income.php?id=' . (int) $t['source_id'];
          ?>
          <tr>
            <td style="white-space: nowrap;"><?php echo htmlspecialchars((string) $t['transaction_date']); ?></td>
            <td>
              <b><?php echo htmlspecialchars($title); ?></b>
              <div class="text-muted" style="font-size: .74rem;"><?php echo htmlspecialchars($label); ?></div>
            </td>
            <td>
              <span class="bank-badge <?php echo $is_credit ? 'on' : 'off'; ?>">
                <?php echo $is_credit ? 'Credit' : 'Debit'; ?>
              </span>
            </td>
            <td class="text-end" style="color: <?php echo $is_credit ? 'var(--income)' : 'var(--expense)'; ?>; white-space: nowrap;">
              <?php echo $is_credit ? '+' : '−'; ?>₹<?php echo $fmt($t['amount']); ?>
            </td>
            <td class="text-end">₹<?php echo $fmt($t['balance_after']); ?></td>
            <td class="text-end">
              <?php if ($edit_href !== '') { ?><a href="<?php echo $edit_href; ?>" class="chip">Open</a><?php } ?>
            </td>
          </tr>
          <?php } ?>
        </tbody>
      </table>
    </div>
    <?php } ?>
  </div>
</div>

<a href="bank_accounts.php" class="btn btn-secondary">← Back to bank accounts</a>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
