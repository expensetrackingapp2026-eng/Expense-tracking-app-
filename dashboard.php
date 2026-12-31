<?php
/**
 * Dashboard — balance, monthly totals, charts, recent activity.
 * Data comes from the expenses and incomes ledgers; nothing is hard-coded.
 */
include("config/database.php");
require_once __DIR__ . '/config/savings.php';

Security::requireAuth();

$user_id   = Security::getUserId();
$user_name = Security::getUserName();
$today = date('Y-m-d');
$month = date('Y-m');

// ── Monthly budget (set from this page or budget.php) ──────────────
if (isset($_POST['set_budget'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('set_budget', 10, 60);
    if (!$rate['allowed']) {
        header("Location: dashboard.php");
        exit();
    }

    $budget = filter_var($_POST['budget'] ?? 0, FILTER_VALIDATE_FLOAT);
    if ($budget === false || $budget < 0 || $budget > 99999999.99) {
        header("Location: dashboard.php");
        exit();
    }
    $budget = round($budget, 2);

    $existing = Security::fetchOne($conn, "SELECT user_id FROM user_settings WHERE user_id = ?", [$user_id], "i");
    if ($existing) {
        Security::execute($conn, "UPDATE user_settings SET monthly_budget = ? WHERE user_id = ?", [$budget, $user_id], "di");
    } else {
        Security::insert($conn, "INSERT INTO user_settings(user_id, monthly_budget) VALUES(?, ?)", [$user_id, $budget], "id");
    }
    header("Location: dashboard.php");
    exit();
}

$settings = Security::fetchOne($conn, "SELECT monthly_budget FROM user_settings WHERE user_id = ?", [$user_id], "i");
$budget = $settings ? (float) $settings['monthly_budget'] : 0.0;

// ── Optional history filters (?from=&to=&category=) ────────────────
$from_valid = Security::validateDate($_GET['from'] ?? '');
$filter_from = $from_valid === false ? '' : $from_valid;
$to_valid = Security::validateDate($_GET['to'] ?? '');
$filter_to = $to_valid === false ? '' : $to_valid;
$category_valid = Security::validateCategory($_GET['category'] ?? '');
$filter_category = $category_valid === false ? '' : $category_valid;
$has_filter = ($filter_from !== '' || $filter_to !== '' || $filter_category !== '');

$filter_where = "user_id = ?";
$filter_params = [$user_id];
$filter_types = "i";
if ($filter_from !== '') { $filter_where .= " AND expense_date >= ?"; $filter_params[] = $filter_from; $filter_types .= "s"; }
if ($filter_to !== '')   { $filter_where .= " AND expense_date <= ?"; $filter_params[] = $filter_to;   $filter_types .= "s"; }
if ($filter_category !== '') { $filter_where .= " AND category = ?"; $filter_params[] = $filter_category; $filter_types .= "s"; }

$filter_stats = Security::fetchOne($conn,
    "SELECT COUNT(*) AS f_count, COALESCE(SUM(amount),0) AS f_amount FROM expenses WHERE $filter_where",
    $filter_params, $filter_types);
$filtered = $has_filter
    ? Security::fetchAll($conn, "SELECT * FROM expenses WHERE $filter_where ORDER BY expense_date DESC, id DESC LIMIT 50", $filter_params, $filter_types)
    : [];

// ── Ledger totals ──────────────────────────────────────────────────
$expense_all = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ?", [$user_id], "i");
$income_all  = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ?", [$user_id], "i");
$expense_month = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date LIKE ?",
    [$user_id, $month . '%'], "is");
$income_month = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM incomes WHERE user_id = ? AND income_date LIKE ?",
    [$user_id, $month . '%'], "is");
$expense_today = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date = ?",
    [$user_id, $today], "is");

$balance_all   = (float) $income_all['t'] - (float) $expense_all['t'];
$remaining     = $budget - (float) $expense_month['t'];
$budget_pct    = $budget > 0 ? min(100, ((float) $expense_month['t'] / $budget) * 100) : 0;
$savings_month = (float) $income_month['t'] - (float) $expense_month['t'];

// ── Piggy Bank (locked savings reduce the spendable balance) ───────
$piggy = Savings::summary($conn, $user_id);
$piggy_available = Savings::availableBalance($conn, $user_id);

// Savings progress across active goals (dashboard card).
$savings_goal_totals = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(target_amount),0) AS target, COALESCE(SUM(saved_amount),0) AS saved
       FROM savings_goals WHERE user_id = ? AND status = 'active'",
    [$user_id], "i");
$savings_target = (float) ($savings_goal_totals['target'] ?? 0);
$savings_saved  = (float) ($savings_goal_totals['saved'] ?? 0);
$savings_pct    = $savings_target > 0 ? min(100, ($savings_saved / $savings_target) * 100) : 0;
$piggy_next_goal = Security::fetchOne($conn,
    "SELECT id FROM savings_goals WHERE user_id = ? AND status = 'active' ORDER BY created_at DESC LIMIT 1",
    [$user_id], "i");

// ── Weekly series (last 7 days) ────────────────────────────────────
$week_labels = $week_expense = $week_income = [];
for ($i = 6; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i days"));
    $week_labels[] = date('D', strtotime($day));
    $e = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ? AND expense_date = ?", [$user_id, $day], "is");
    $n = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ? AND income_date = ?", [$user_id, $day], "is");
    $week_expense[] = round((float) $e['t'], 2);
    $week_income[]  = round((float) $n['t'], 2);
}

// ── Monthly series (last 6 months) ─────────────────────────────────
$month_labels = $month_expense = $month_income = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $month_labels[] = date('M', strtotime("-$i months"));
    $e = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ? AND expense_date LIKE ?", [$user_id, $m . '%'], "is");
    $n = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ? AND income_date LIKE ?", [$user_id, $m . '%'], "is");
    $month_expense[] = round((float) $e['t'], 2);
    $month_income[]  = round((float) $n['t'], 2);
}

// ── Category breakdown (this month) ────────────────────────────────
$cat_rows = Security::fetchAll($conn,
    "SELECT category, COALESCE(SUM(amount),0) AS total, COUNT(*) AS c
       FROM expenses WHERE user_id = ? AND expense_date LIKE ?
      GROUP BY category ORDER BY total DESC",
    [$user_id, $month . '%'], "is");
$cat_labels = $cat_values = [];
foreach ($cat_rows as $r) { $cat_labels[] = $r['category']; $cat_values[] = round((float) $r['total'], 2); }

// ── Recent activity across both ledgers ────────────────────────────
$recent = Security::fetchAll($conn,
    "SELECT 'expense' AS kind, id, title, category, amount, expense_date AS txn_date FROM expenses WHERE user_id = ?
     UNION ALL
     SELECT 'income' AS kind, id, title, category, amount, income_date AS txn_date FROM incomes WHERE user_id = ?
     ORDER BY txn_date DESC, id DESC LIMIT 6",
    [$user_id, $user_id], "ii");

$sms_pending = Security::fetchOne($conn,
    "SELECT COUNT(*) AS c FROM sms_transactions WHERE user_id = ? AND status = 'pending'", [$user_id], "i");
$sms_pending_count = (int) $sms_pending['c'];

$mobile_row = Security::fetchOne($conn, "SELECT mobile_number FROM users WHERE id = ?", [$user_id], "i");

$cat_icons = ['Food' => '🍜', 'Travel' => '🚕', 'Shopping' => '🛍️', 'Bills' => '🧾', 'Others' => '✨'];
$inc_icons = ['Salary' => '💼', 'Freelance' => '🧑‍💻', 'Business' => '🏢', 'Investments' => '📈', 'Gifts' => '🎁', 'Other' => '➕'];

$fmt = function ($value) { return number_format((float) $value, 2); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body>

<?php $active = 'dashboard'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Overview · <?php echo date('F Y'); ?></div>
    <h3>Welcome, <span style="color: var(--accent);"><?php echo htmlspecialchars($user_name); ?></span></h3>
    <div class="sub">Here is how your money is moving this month.</div>
  </div>
  <div class="chip-row">
    <a href="add_expense.php" class="btn btn-success btn-sm">+ Add expense</a>
    <a href="add_income.php" class="btn btn-secondary btn-sm">+ Add income</a>
    <?php if ($sms_pending_count > 0) { ?>
    <a href="sms_pending.php" class="chip warn"><?php echo $sms_pending_count; ?> SMS to review</a>
    <?php } ?>
  </div>
</div>

<?php if (isset($_GET['onboarding'])) { ?>
<div class="alert alert-success" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
  <span>🎉 <strong>Your account is ready.</strong> <?php echo isset($_GET['bank_added']) ? 'Your bank account was added. ' : ''; ?>Start by adding your first income or expense.</span>
  <a href="add_income.php" class="chip">+ Add income</a>
  <a href="add_expense.php" class="chip">+ Add expense</a>
</div>
<?php } ?>

<?php if (!$mobile_row || !$mobile_row['mobile_number']) { ?>
<div class="alert alert-warning" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
  <span>⚠️ <strong>No mobile number set.</strong></span>
  <span>Add one to enable bank-SMS tracking.</span>
  <a href="edit_profile.php" class="chip">Add mobile</a>
</div>
<?php } ?>

<!-- Hero: total balance -->
<div class="balance-hero mb-3">
  <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
    <div>
      <div class="bh-label">Total balance</div>
      <div class="bh-amount" style="color: <?php echo $balance_all >= 0 ? 'var(--text-primary)' : 'var(--expense)'; ?>;">
        ₹<?php echo $fmt($balance_all); ?>
      </div>
      <div class="bh-split">
        <div>
          <div class="k">Income (all time)</div>
          <div class="v in">₹<?php echo $fmt($income_all['t']); ?></div>
        </div>
        <div>
          <div class="k">Expenses (all time)</div>
          <div class="v out">₹<?php echo $fmt($expense_all['t']); ?></div>
        </div>
        <div>
          <div class="k">Saved this month</div>
          <div class="v <?php echo $savings_month >= 0 ? 'in' : 'out'; ?>">₹<?php echo $fmt($savings_month); ?></div>
        </div>
      </div>
    </div>
    <a href="reports.php" class="chip">Monthly report →</a>
  </div>

  <?php if ($budget > 0) { ?>
  <div class="mt-4">
    <div class="br-head d-flex justify-content-between">
      <span class="k">Monthly budget</span>
      <span class="k"><?php echo $fmt($expense_month['t']); ?> / <?php echo $fmt($budget); ?> · <?php echo round($budget_pct); ?>%</span>
    </div>
    <div class="progress" style="height: 8px;">
      <div class="progress-bar" role="progressbar"
           style="width: <?php echo round($budget_pct, 1); ?>%; background: <?php echo $budget_pct >= 90 ? 'var(--expense)' : 'var(--accent)'; ?>;"
           aria-valuenow="<?php echo round($budget_pct); ?>" aria-valuemin="0" aria-valuemax="100"></div>
    </div>
  </div>
  <?php } ?>
</div>

<!-- Piggy Bank strip -->
<div class="dash-piggy mb-3">
  <div class="d-flex align-items-center gap-3">
    <div class="dp-ico">🐷</div>
    <div>
      <div class="dp-title">Piggy Bank · ₹<?php echo $fmt($piggy['total_saved']); ?> saved</div>
      <div class="dp-sub">
        <?php if ((int) $piggy['goals'] === 0) { ?>
          No savings goals yet — set one aside and lock it in.
        <?php } else { ?>
          ₹<?php echo $fmt($piggy['locked']); ?> locked in <?php echo (int) $piggy['active']; ?> active goal<?php echo (int) $piggy['active'] === 1 ? '' : 's'; ?>
          · <?php echo (int) $piggy['completed']; ?> completed
        <?php } ?>
        · Available balance <b>₹<?php echo $fmt($piggy_available); ?></b>
      </div>
    </div>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <?php if ($piggy_next_goal) { ?>
    <a href="add_savings.php?id=<?php echo (int) $piggy_next_goal['id']; ?>" class="chip">+ Add savings</a>
    <?php } else { ?>
    <a href="create_goal.php" class="chip">+ New goal</a>
    <?php } ?>
    <a href="piggy_bank.php" class="btn btn-success btn-sm">Open Piggy Bank</a>
  </div>
</div>

<!-- Stat cards -->
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="stat-card income">
      <div class="stat-ico">📥</div>
      <h6>Income this month</h6>
      <div class="stat-value pos">₹<?php echo $fmt($income_month['t']); ?></div>
      <div class="stat-sub"><?php echo (int) $income_month['c']; ?> entries</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card expense">
      <div class="stat-ico">📤</div>
      <h6>Expenses this month</h6>
      <div class="stat-value neg">₹<?php echo $fmt($expense_month['t']); ?></div>
      <div class="stat-sub"><?php echo (int) $expense_month['c']; ?> transactions</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card <?php echo ($budget > 0 && $remaining < 0) ? 'warn' : ''; ?>">
      <div class="stat-ico">💳</div>
      <h6>Remaining balance</h6>
      <div class="stat-value <?php echo $remaining >= 0 ? 'pos' : 'neg'; ?>">₹<?php echo $fmt($remaining); ?></div>
      <div class="stat-sub">of ₹<?php echo $fmt($budget); ?> budget</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card">
      <div class="stat-ico">📅</div>
      <h6>Today</h6>
      <div class="stat-value">₹<?php echo $fmt($expense_today['t']); ?></div>
      <div class="stat-sub"><?php echo (int) $expense_today['c']; ?> transactions</div>
    </div>
  </div>
</div>

<!-- Charts -->
<div class="row g-3 mb-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">This week</h5>
        <span class="text-muted" style="font-size: .78rem;">Last 7 days</span>
      </div>
      <div class="card-body">
        <div class="chart-box" style="height: 250px;"><canvas id="weekChart"></canvas></div>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Where it goes</h5>
        <span class="text-muted" style="font-size: .78rem;">This month</span>
      </div>
      <div class="card-body">
        <?php if (empty($cat_rows)) { ?>
          <div class="empty-state py-5"><div class="icon">🍩</div><p class="mb-0">No expenses this month yet.</p></div>
        <?php } else { ?>
          <div class="chart-box" style="height: 190px;"><canvas id="categoryChart"></canvas></div>
          <div class="mt-3">
            <?php foreach ($cat_rows as $r) {
                $share = (float) $expense_month['t'] > 0 ? ((float) $r['total'] / (float) $expense_month['t']) * 100 : 0; ?>
            <div class="budget-row">
              <div class="br-head">
                <span class="br-name"><?php echo $cat_icons[$r['category']] ?? '•'; ?> <?php echo htmlspecialchars($r['category']); ?></span>
                <span class="br-val"><b>₹<?php echo $fmt($r['total']); ?></b> · <?php echo round($share); ?>%</span>
              </div>
              <div class="progress" style="height: 5px;">
                <div class="progress-bar" style="width: <?php echo round($share, 1); ?>%; background: var(--accent);"></div>
              </div>
            </div>
            <?php } ?>
          </div>
        <?php } ?>
      </div>
    </div>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Income vs expenses</h5>
        <span class="text-muted" style="font-size: .78rem;">Last 6 months</span>
      </div>
      <div class="card-body">
        <div class="chart-box" style="height: 250px;"><canvas id="monthlyChart"></canvas></div>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Monthly budget</h5>
        <a href="budget.php" class="chip">Manage</a>
      </div>
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-end mb-2">
          <div>
            <div class="eyebrow">Spent</div>
            <div class="num">₹<?php echo $fmt($expense_month['t']); ?></div>
          </div>
          <div class="text-end">
            <div class="eyebrow">Budget</div>
            <div class="num" style="color: var(--text-secondary);">₹<?php echo $fmt($budget); ?></div>
          </div>
        </div>
        <div class="progress mb-3" style="height: 10px;">
          <div class="progress-bar" style="width: <?php echo round($budget_pct, 1); ?>%; background: <?php echo $budget_pct >= 90 ? 'var(--expense)' : 'var(--accent)'; ?>;"></div>
        </div>
        <p class="text-muted mb-3" style="font-size: .85rem;">
          <?php if ($budget <= 0) { ?>
            Set a monthly limit to track how much of it you have used.
          <?php } elseif ($remaining >= 0) { ?>
            ₹<?php echo $fmt($remaining); ?> left to spend this month.
          <?php } else { ?>
            You are ₹<?php echo $fmt(abs($remaining)); ?> over budget this month.
          <?php } ?>
        </p>
        <form method="POST" class="d-flex gap-2">
          <?php echo Security::csrfField(); ?>
          <input type="number" name="budget" class="form-control" step="0.01" min="0" max="99999999.99"
                 placeholder="Monthly budget" value="<?php echo $budget > 0 ? $fmt($budget) : ''; ?>" required>
          <button type="submit" name="set_budget" class="btn btn-success">Save</button>
        </form>
      </div>
    </div>
  </div>
</div>

<!-- Monthly expense chart + savings progress -->
<div class="row g-3 mb-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Monthly expenses</h5>
        <span class="text-muted" style="font-size: .78rem;">Last 6 months</span>
      </div>
      <div class="card-body">
        <div class="chart-box" style="height: 230px;"><canvas id="monthlyExpenseChart"></canvas></div>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Savings progress</h5>
        <a href="piggy_bank.php" class="chip">Open Piggy Bank</a>
      </div>
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-end mb-2">
          <div>
            <div class="eyebrow">Saved in active goals</div>
            <div class="num">₹<?php echo $fmt($savings_saved); ?></div>
          </div>
          <div class="text-end">
            <div class="eyebrow">Target</div>
            <div class="num" style="color: var(--text-secondary);">₹<?php echo $fmt($savings_target); ?></div>
          </div>
        </div>
        <div class="progress mb-2" style="height: 10px;">
          <div class="progress-bar" role="progressbar"
               style="width: <?php echo round($savings_pct, 1); ?>%; background: var(--accent);"
               aria-valuenow="<?php echo round($savings_pct); ?>" aria-valuemin="0" aria-valuemax="100"></div>
        </div>
        <p class="text-muted mb-0" style="font-size: .85rem;">
          <?php if ($savings_target <= 0) { ?>
            No active savings goal yet. Create one to start tracking progress.
          <?php } else { ?>
            <?php echo round($savings_pct); ?>% of your active savings target reached · ₹<?php echo $fmt($piggy['locked']); ?> locked.
          <?php } ?>
        </p>
      </div>
    </div>
  </div>
</div>

<!-- Recent activity -->
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <h5 class="mb-0">Recent transactions</h5>
    <a href="view_expense.php" class="chip">View all</a>
  </div>
  <div class="card-body p-0 px-3">
    <?php if (empty($recent)) { ?>
      <div class="empty-state py-4">
        <div class="icon">💸</div>
        <p class="mb-1">Nothing recorded yet.</p>
        <a href="add_expense.php" class="chip">Add your first expense</a>
      </div>
    <?php } else { ?>
      <div class="txn-list">
        <?php foreach ($recent as $row) {
            $is_income = $row['kind'] === 'income';
            $icon = $is_income ? ($inc_icons[$row['category']] ?? '➕') : ($cat_icons[$row['category']] ?? '•'); ?>
        <a class="txn" href="<?php echo $is_income ? 'add_income.php?id=' . (int) $row['id'] : 'edit_expense.php?id=' . (int) $row['id']; ?>">
          <div class="txn-ico <?php echo $is_income ? 'income' : 'expense'; ?>"><?php echo $icon; ?></div>
          <div class="txn-main">
            <div class="txn-title"><?php echo htmlspecialchars($row['title']); ?></div>
            <div class="txn-sub"><?php echo htmlspecialchars($row['category']); ?> · <?php echo htmlspecialchars((string) $row['txn_date']); ?></div>
          </div>
          <div class="txn-amt <?php echo $is_income ? 'income' : 'expense'; ?>">
            <?php echo $is_income ? '+' : '−'; ?>₹<?php echo $fmt($row['amount']); ?>
          </div>
        </a>
        <?php } ?>
      </div>
    <?php } ?>
  </div>
</div>

<?php if ($has_filter) { ?>
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <h5 class="mb-0">Filtered expenses</h5>
    <a href="dashboard.php" class="chip">Clear filters</a>
  </div>
  <div class="card-body p-0">
    <div class="px-3 pt-3 text-muted" style="font-size: .85rem;">
      <?php echo (int) $filter_stats['f_count']; ?> results | ₹<?php echo $fmt($filter_stats['f_amount']); ?>
    </div>
    <table class="table table-striped mb-0">
      <thead><tr><th>Title</th><th>Category</th><th>Amount</th><th>Date</th></tr></thead>
      <tbody>
      <?php foreach ($filtered as $row) { ?>
        <tr>
          <td><?php echo htmlspecialchars($row['title']); ?></td>
          <td><?php echo htmlspecialchars($row['category']); ?></td>
          <td class="rupee">₹<?php echo $fmt($row['amount']); ?></td>
          <td><?php echo htmlspecialchars($row['expense_date']); ?></td>
        </tr>
      <?php } ?>
      <?php if (empty($filtered)) { ?>
        <tr><td colspan="4" class="text-center py-4">No expenses match these filters.</td></tr>
      <?php } ?>
      </tbody>
    </table>
  </div>
</div>
<?php } ?>

</div>

<script>
const CHART_COLORS = {
  accent: '#C6F24E',
  income: '#6EE7A8',
  expense: '#FF8A70',
  grid: 'rgba(233, 241, 221, 0.07)',
  tick: '#96A586'
};
const baseChart = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { labels: { color: CHART_COLORS.tick, boxWidth: 10, boxHeight: 10, usePointStyle: true, font: { size: 11 } } },
    tooltip: { backgroundColor: '#0F150A', borderColor: '#2C3620', borderWidth: 1, titleColor: '#E9F1DD', bodyColor: '#C9D6B8' }
  },
  scales: {
    x: { grid: { display: false }, ticks: { color: CHART_COLORS.tick }, border: { display: false } },
    y: { grid: { color: CHART_COLORS.grid }, ticks: { color: CHART_COLORS.tick }, border: { display: false }, beginAtZero: true }
  }
};

new Chart(document.getElementById('weekChart'), {
  type: 'bar',
  data: {
    labels: <?php echo json_encode($week_labels); ?>,
    datasets: [
      { label: 'Expenses', data: <?php echo json_encode($week_expense); ?>, backgroundColor: 'rgba(255,138,112,0.75)', borderRadius: 6, maxBarThickness: 18 },
      { label: 'Income', data: <?php echo json_encode($week_income); ?>, backgroundColor: 'rgba(198,242,78,0.85)', borderRadius: 6, maxBarThickness: 18 }
    ]
  },
  options: baseChart
});

new Chart(document.getElementById('monthlyChart'), {
  type: 'line',
  data: {
    labels: <?php echo json_encode($month_labels); ?>,
    datasets: [
      { label: 'Income', data: <?php echo json_encode($month_income); ?>, borderColor: CHART_COLORS.income, backgroundColor: 'rgba(110,231,168,0.12)', fill: true, tension: 0.4, pointRadius: 3, pointBackgroundColor: CHART_COLORS.income },
      { label: 'Expenses', data: <?php echo json_encode($month_expense); ?>, borderColor: CHART_COLORS.expense, backgroundColor: 'rgba(255,138,112,0.10)', fill: true, tension: 0.4, pointRadius: 3, pointBackgroundColor: CHART_COLORS.expense }
    ]
  },
  options: baseChart
});

new Chart(document.getElementById('monthlyExpenseChart'), {
  type: 'bar',
  data: {
    labels: <?php echo json_encode($month_labels); ?>,
    datasets: [{ label: 'Expenses', data: <?php echo json_encode($month_expense); ?>, backgroundColor: 'rgba(255,138,112,0.75)', borderRadius: 6, maxBarThickness: 34 }]
  },
  options: baseChart
});

<?php if (!empty($cat_rows)) { ?>
new Chart(document.getElementById('categoryChart'), {
  type: 'doughnut',
  data: {
    labels: <?php echo json_encode($cat_labels); ?>,
    datasets: [{
      data: <?php echo json_encode($cat_values); ?>,
      backgroundColor: ['#C6F24E', '#6EE7A8', '#FFC978', '#FF8A70', '#9DB4FF', '#D4A0FF'],
      borderColor: '#1E2615',
      borderWidth: 3,
      hoverOffset: 6
    }]
  },
  options: {
    responsive: true,
    maintainAspectRatio: false,
    cutout: '68%',
    plugins: {
      legend: { position: 'bottom', labels: { color: CHART_COLORS.tick, boxWidth: 9, boxHeight: 9, usePointStyle: true, font: { size: 11 } } },
      tooltip: baseChart.plugins.tooltip
    }
  }
});
<?php } ?>
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
