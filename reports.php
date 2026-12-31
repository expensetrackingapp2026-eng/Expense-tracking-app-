<?php
/**
 * Financial reports — month detail plus a 12-month comparison for the year.
 * Everything is aggregated from the expenses and incomes ledgers.
 */
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();

$month = (string) ($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$year = substr($month, 0, 4);

$month_start = $month . '-01';
$month_end   = date('Y-m-t', strtotime($month_start));
$month_label = date('F Y', strtotime($month_start));

$expense = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date BETWEEN ? AND ?",
    [$user_id, $month_start, $month_end], "iss");
$income = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM incomes WHERE user_id = ? AND income_date BETWEEN ? AND ?",
    [$user_id, $month_start, $month_end], "iss");
$net = (float) $income['t'] - (float) $expense['t'];

$cats = Security::fetchAll($conn,
    "SELECT category, COALESCE(SUM(amount),0) AS total, COUNT(*) AS c
       FROM expenses WHERE user_id = ? AND expense_date BETWEEN ? AND ?
      GROUP BY category ORDER BY total DESC",
    [$user_id, $month_start, $month_end], "iss");

$top = Security::fetchAll($conn,
    "SELECT title, category, amount, expense_date FROM expenses
      WHERE user_id = ? AND expense_date BETWEEN ? AND ?
      ORDER BY amount DESC LIMIT 5",
    [$user_id, $month_start, $month_end], "iss");

// 12 months of the selected year.
$year_rows = [];
$year_expense = $year_income = $year_labels = [];
$year_exp_total = $year_inc_total = 0.0;
for ($m = 1; $m <= 12; $m++) {
    $ym = sprintf('%s-%02d', $year, $m);
    $e = Security::fetchOne($conn,
        "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ? AND expense_date LIKE ?", [$user_id, $ym . '%'], "is");
    $n = Security::fetchOne($conn,
        "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ? AND income_date LIKE ?", [$user_id, $ym . '%'], "is");
    $year_labels[] = date('M', strtotime($ym . '-01'));
    $year_expense[] = round((float) $e['t'], 2);
    $year_income[] = round((float) $n['t'], 2);
    $year_exp_total += (float) $e['t'];
    $year_inc_total += (float) $n['t'];
    $year_rows[] = ['month' => $ym, 'label' => date('F', strtotime($ym . '-01')),
                    'expense' => (float) $e['t'], 'income' => (float) $n['t']];
}

$cat_labels = $cat_values = [];
foreach ($cats as $c) { $cat_labels[] = $c['category']; $cat_values[] = round((float) $c['total'], 2); }

$cat_icons = ['Food' => '🍜', 'Travel' => '🚕', 'Shopping' => '🛍️', 'Bills' => '🧾', 'Others' => '✨'];
$fmt = function ($v) { return number_format((float) $v, 2); };
$prev_month = date('Y-m', strtotime($month_start . ' -1 month'));
$next_month = date('Y-m', strtotime($month_start . ' +1 month'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body>

<?php $active = 'reports'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Reports · <?php echo htmlspecialchars($year); ?></div>
    <h3>Monthly financial report</h3>
    <div class="sub">Income, spending and net result, month by month.</div>
  </div>
  <form method="GET" class="d-flex gap-2 align-items-end">
    <div>
      <label>Month</label>
      <input type="month" name="month" class="form-control" value="<?php echo htmlspecialchars($month); ?>" max="<?php echo date('Y-m'); ?>">
    </div>
    <button type="submit" class="btn btn-success">View</button>
  </form>
</div>

<div class="balance-hero mb-3">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
    <div>
      <div class="bh-label"><?php echo htmlspecialchars($month_label); ?> · net</div>
      <div class="bh-amount" style="color: <?php echo $net >= 0 ? 'var(--income)' : 'var(--expense)'; ?>;">
        ₹<?php echo $fmt($net); ?>
      </div>
      <div class="bh-split">
        <div><div class="k">Income</div><div class="v in">₹<?php echo $fmt($income['t']); ?></div></div>
        <div><div class="k">Expenses</div><div class="v out">₹<?php echo $fmt($expense['t']); ?></div></div>
        <div><div class="k">Transactions</div><div class="v"><?php echo (int) $expense['c'] + (int) $income['c']; ?></div></div>
      </div>
    </div>
    <div class="chip-row">
      <a class="chip" href="reports.php?month=<?php echo $prev_month; ?>">← <?php echo date('M', strtotime($prev_month . '-01')); ?></a>
      <?php if ($next_month <= date('Y-m')) { ?>
      <a class="chip" href="reports.php?month=<?php echo $next_month; ?>"><?php echo date('M', strtotime($next_month . '-01')); ?> →</a>
      <?php } ?>
    </div>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-8">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><?php echo htmlspecialchars($year); ?> at a glance</h5>
        <span class="text-muted" style="font-size: .78rem;">Income vs expenses</span>
      </div>
      <div class="card-body">
        <div class="chart-box" style="height: 280px;"><canvas id="yearChart"></canvas></div>
      </div>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Category mix · <?php echo htmlspecialchars(date('M', strtotime($month_start))); ?></h5></div>
      <div class="card-body">
        <?php if (empty($cats)) { ?>
          <div class="empty-state py-5"><div class="icon">📊</div><p class="mb-0">No expenses this month.</p></div>
        <?php } else { ?>
          <div class="chart-box" style="height: 240px;"><canvas id="mixChart"></canvas></div>
        <?php } ?>
      </div>
    </div>
  </div>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Monthly breakdown</h5></div>
      <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-striped mb-0">
          <thead><tr><th>Month</th><th class="text-end">Income</th><th class="text-end">Expenses</th><th class="text-end">Net</th></tr></thead>
          <tbody>
          <?php foreach ($year_rows as $r) {
              $row_net = $r['income'] - $r['expense'];
              $is_selected = ($r['month'] === $month); ?>
            <tr<?php echo $is_selected ? ' style="background: rgba(198,242,78,0.08);"' : ''; ?>>
              <td><a href="reports.php?month=<?php echo $r['month']; ?>" style="color: <?php echo $is_selected ? 'var(--accent)' : 'inherit'; ?>;"><?php echo $r['label']; ?></a></td>
              <td class="text-end" style="color: var(--income);">₹<?php echo $fmt($r['income']); ?></td>
              <td class="text-end" style="color: var(--expense);">₹<?php echo $fmt($r['expense']); ?></td>
              <td class="text-end" style="color: <?php echo $row_net >= 0 ? 'var(--income)' : 'var(--expense)'; ?>;">₹<?php echo $fmt($row_net); ?></td>
            </tr>
          <?php } ?>
          </tbody>
          <tfoot>
            <tr style="border-top: 1px solid var(--border-color);">
              <th>Year total</th>
              <th class="text-end">₹<?php echo $fmt($year_inc_total); ?></th>
              <th class="text-end">₹<?php echo $fmt($year_exp_total); ?></th>
              <th class="text-end">₹<?php echo $fmt($year_inc_total - $year_exp_total); ?></th>
            </tr>
          </tfoot>
        </table>
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Biggest expenses · <?php echo htmlspecialchars(date('M', strtotime($month_start))); ?></h5></div>
      <div class="card-body p-0 px-3">
        <?php if (empty($top)) { ?>
          <div class="empty-state py-4"><p class="mb-0">No expenses recorded.</p></div>
        <?php } else { ?>
          <div class="txn-list">
            <?php foreach ($top as $t) { ?>
            <a class="txn" href="view_expense.php?q=<?php echo urlencode($t['title']); ?>">
              <div class="txn-ico expense"><?php echo $cat_icons[$t['category']] ?? '•'; ?></div>
              <div class="txn-main">
                <div class="txn-title"><?php echo htmlspecialchars($t['title']); ?></div>
                <div class="txn-sub"><?php echo htmlspecialchars($t['category']); ?> · <?php echo htmlspecialchars($t['expense_date']); ?></div>
              </div>
              <div class="txn-amt expense">₹<?php echo $fmt($t['amount']); ?></div>
            </a>
            <?php } ?>
          </div>
        <?php } ?>
      </div>
    </div>
  </div>
</div>

<div class="tabbar-spacer"></div>
</div>

<script>
const money = v => '₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 0 });
new Chart(document.getElementById('yearChart'), {
  type: 'bar',
  data: {
    labels: <?php echo json_encode($year_labels); ?>,
    datasets: [
      { label: 'Income', data: <?php echo json_encode($year_income); ?>, backgroundColor: 'rgba(110,231,168,0.75)', borderRadius: 6, maxBarThickness: 16 },
      { label: 'Expenses', data: <?php echo json_encode($year_expense); ?>, backgroundColor: 'rgba(255,138,112,0.75)', borderRadius: 6, maxBarThickness: 16 }
    ]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: {
      legend: { labels: { color: '#96A586', boxWidth: 10, usePointStyle: true, font: { size: 11 } } },
      tooltip: { backgroundColor: '#0F150A', borderColor: '#2C3620', borderWidth: 1, callbacks: { label: c => c.dataset.label + ': ' + money(c.parsed.y) } }
    },
    scales: {
      x: { grid: { display: false }, ticks: { color: '#96A586' }, border: { display: false } },
      y: { grid: { color: 'rgba(233,241,221,0.07)' }, ticks: { color: '#96A586', callback: v => money(v) }, border: { display: false }, beginAtZero: true }
    }
  }
});

<?php if (!empty($cats)) { ?>
new Chart(document.getElementById('mixChart'), {
  type: 'doughnut',
  data: {
    labels: <?php echo json_encode($cat_labels); ?>,
    datasets: [{
      data: <?php echo json_encode($cat_values); ?>,
      backgroundColor: ['#C6F24E', '#6EE7A8', '#FFC978', '#FF8A70', '#9DB4FF'],
      borderColor: '#1E2615', borderWidth: 3, hoverOffset: 6
    }]
  },
  options: {
    responsive: true, maintainAspectRatio: false, cutout: '64%',
    plugins: {
      legend: { position: 'bottom', labels: { color: '#96A586', boxWidth: 9, boxHeight: 9, usePointStyle: true, font: { size: 11 } } },
      tooltip: { backgroundColor: '#0F150A', borderColor: '#2C3620', borderWidth: 1 }
    }
  }
});
<?php } ?>
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
