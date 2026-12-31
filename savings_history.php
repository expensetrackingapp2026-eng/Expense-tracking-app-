<?php
/**
 * Savings transaction history — every deposit and withdrawal, filterable.
 */
include("config/database.php");
require_once __DIR__ . '/config/savings.php';

Security::requireAuth();
$user_id = Security::getUserId();

$goal_id = Security::validateInt($_GET['goal_id'] ?? 0) ?: 0;
$type = $_GET['type'] ?? 'all';
if (!in_array($type, ['all', 'deposit', 'withdrawal'], true)) $type = 'all';

$from_valid = Security::validateDate($_GET['from'] ?? '');
$from = $from_valid === false ? '' : $from_valid;
$to_valid = Security::validateDate($_GET['to'] ?? '');
$to = $to_valid === false ? '' : $to_valid;

$filters = ['goal_id' => $goal_id, 'type' => $type === 'all' ? '' : $type, 'from' => $from, 'to' => $to];
$rows = Savings::transactions($conn, $user_id, $filters, 200);

$goals = Security::fetchAll($conn, "SELECT id, goal_name, icon FROM savings_goals WHERE user_id = ? ORDER BY goal_name ASC", [$user_id], "i");

$deposit_total = 0.0;
$withdraw_total = 0.0;
foreach ($rows as $r) {
    if ($r['transaction_type'] === 'deposit') $deposit_total += (float) $r['amount'];
    else $withdraw_total += (float) $r['amount'];
}

$fmt = function ($v) { return Savings::money($v); };
$icons = Savings::icons();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Savings History - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'piggy'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Piggy Bank</div>
    <h1>Savings history</h1>
    <div class="sub">Every deposit into and withdrawal from your goals.</div>
  </div>
  <div class="d-flex gap-2">
    <a href="piggy_bank.php" class="btn btn-secondary">← Piggy Bank</a>
    <a href="create_goal.php" class="btn btn-success">+ New goal</a>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Records shown</h6>
      <div class="stat-value"><?php echo count($rows); ?></div>
      <div class="stat-sub">latest 200</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Deposited</h6>
      <div class="stat-value pos">₹<?php echo $fmt($deposit_total); ?></div>
      <div class="stat-sub">in this view</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Withdrawn</h6>
      <div class="stat-value">₹<?php echo $fmt($withdraw_total); ?></div>
      <div class="stat-sub">in this view</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Net moved</h6>
      <div class="stat-value">₹<?php echo $fmt($deposit_total - $withdraw_total); ?></div>
      <div class="stat-sub">deposits − withdrawals</div>
    </div>
  </div>
</div>

<div class="card mb-3">
  <div class="card-body">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-12 col-md-3">
        <label>Goal</label>
        <select name="goal_id" class="form-control">
          <option value="0">All goals</option>
          <?php foreach ($goals as $g) { ?>
          <option value="<?php echo (int) $g['id']; ?>"<?php echo $goal_id === (int) $g['id'] ? ' selected' : ''; ?>>
            <?php echo Savings::iconEmoji($g['icon']); ?> <?php echo htmlspecialchars($g['goal_name']); ?>
          </option>
          <?php } ?>
        </select>
      </div>
      <div class="col-6 col-md-2">
        <label>Type</label>
        <select name="type" class="form-control">
          <option value="all"<?php echo $type === 'all' ? ' selected' : ''; ?>>All</option>
          <option value="deposit"<?php echo $type === 'deposit' ? ' selected' : ''; ?>>Deposits</option>
          <option value="withdrawal"<?php echo $type === 'withdrawal' ? ' selected' : ''; ?>>Withdrawals</option>
        </select>
      </div>
      <div class="col-6 col-md-2">
        <label>From</label>
        <input type="date" name="from" class="form-control" value="<?php echo htmlspecialchars($from); ?>">
      </div>
      <div class="col-6 col-md-2">
        <label>To</label>
        <input type="date" name="to" class="form-control" value="<?php echo htmlspecialchars($to); ?>">
      </div>
      <div class="col-6 col-md-3 d-flex gap-2">
        <button type="submit" class="btn btn-success w-100">Filter</button>
        <a href="savings_history.php" class="btn btn-secondary">Reset</a>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header"><h5 class="mb-0">Transactions</h5></div>
  <div class="card-body p-0">
    <?php if (empty($rows)) { ?>
      <div class="empty-state py-5">
        <div class="icon">🧾</div>
        <h5>No savings transactions yet</h5>
        <p class="text-muted mb-2">Deposits and withdrawals will appear here.</p>
        <a href="piggy_bank.php" class="btn btn-success">Open Piggy Bank</a>
      </div>
    <?php } else { ?>
    <div class="table-responsive">
      <table class="table table-striped mb-0 align-middle">
        <thead>
          <tr>
            <th>Transaction ID</th>
            <th>Goal</th>
            <th>Type</th>
            <th class="text-end">Amount</th>
            <th>Date &amp; time</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r) { ?>
          <tr>
            <td class="mono">#<?php echo str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT); ?></td>
            <td>
              <a href="goal_details.php?id=<?php echo (int) $r['goal_id']; ?>">
                <?php echo Savings::iconEmoji($r['icon']); ?> <?php echo htmlspecialchars($r['goal_name']); ?>
              </a>
            </td>
            <td>
              <span class="type-pill <?php echo $r['transaction_type'] === 'deposit' ? 'in' : 'out'; ?>">
                <?php echo $r['transaction_type'] === 'deposit' ? 'DEPOSIT' : 'WITHDRAWAL'; ?>
              </span>
            </td>
            <td class="text-end" style="color: <?php echo $r['transaction_type'] === 'deposit' ? 'var(--expense)' : 'var(--income)'; ?>;">
              <?php echo $r['transaction_type'] === 'deposit' ? '−' : '+'; ?>₹<?php echo $fmt($r['amount']); ?>
            </td>
            <td><?php echo date('d M Y, h:i A', strtotime($r['transaction_date'])); ?></td>
            <td><span class="badge-status done">Completed</span></td>
          </tr>
          <?php } ?>
        </tbody>
      </table>
    </div>
    <?php } ?>
  </div>
</div>

<div class="tabbar-spacer"></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
