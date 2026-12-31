<?php
/**
 * Categories — where money comes from and where it goes, for a chosen period.
 * Expense categories are the app's fixed set; income categories mirror
 * Security::incomeCategories().
 */
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();

$period = $_GET['period'] ?? 'month';
$periods = [
    'month'   => ['label' => 'This month',  'from' => date('Y-m-01'), 'to' => date('Y-m-t'), 'like' => date('Y-m') . '%'],
    'last'    => ['label' => 'Last month',  'from' => date('Y-m-01', strtotime('first day of last month')), 'to' => date('Y-m-t', strtotime('last day of last month')), 'like' => date('Y-m', strtotime('first day of last month')) . '%'],
    'year'    => ['label' => 'This year',   'from' => date('Y-01-01'), 'to' => date('Y-12-31'), 'like' => date('Y') . '%'],
    'all'     => ['label' => 'All time',    'from' => '', 'to' => '', 'like' => ''],
];
if (!isset($periods[$period])) $period = 'month';
$p = $periods[$period];

$expense_where = "user_id = ?";
$expense_params = [$user_id];
$expense_types = "i";
$income_where = "user_id = ?";
$income_params = [$user_id];
$income_types = "i";

if ($p['like'] !== '') {
    $expense_where .= " AND expense_date LIKE ?";
    $expense_params[] = $p['like'];
    $expense_types .= "s";
    $income_where .= " AND income_date LIKE ?";
    $income_params[] = $p['like'];
    $income_types .= "s";
}

$expense_total = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE $expense_where", $expense_params, $expense_types);
$income_total  = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE $income_where", $income_params, $income_types);

$expense_cats = Security::fetchAll($conn,
    "SELECT category, COALESCE(SUM(amount),0) AS total, COUNT(*) AS c
       FROM expenses WHERE $expense_where GROUP BY category ORDER BY total DESC",
    $expense_params, $expense_types);
$income_cats = Security::fetchAll($conn,
    "SELECT category, COALESCE(SUM(amount),0) AS total, COUNT(*) AS c
       FROM incomes WHERE $income_where GROUP BY category ORDER BY total DESC",
    $income_params, $income_types);

$cat_icons = ['Food' => '🍜', 'Travel' => '🚕', 'Shopping' => '🛍️', 'Bills' => '🧾', 'Others' => '✨',
              'Salary' => '💼', 'Freelance' => '🧑‍💻', 'Business' => '🏢', 'Investments' => '📈', 'Gifts' => '🎁', 'Other' => '➕'];

$labels = $values = [];
foreach ($expense_cats as $c) { $labels[] = $c['category']; $values[] = round((float) $c['total'], 2); }

$fmt = function ($v) { return number_format((float) $v, 2); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Categories - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body>

<?php $active = 'categories'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Breakdown · <?php echo htmlspecialchars($p['label']); ?></div>
    <h3>Categories</h3>
    <div class="sub">See which categories carry your spending and your income.</div>
  </div>
  <div class="chip-row">
    <?php foreach ($periods as $key => $meta) { ?>
    <a class="chip<?php echo $period === $key ? ' on' : ''; ?>" href="categories.php?period=<?php echo urlencode($key); ?>">
      <?php echo htmlspecialchars($meta['label']); ?>
    </a>
    <?php } ?>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-4">
    <div class="stat-card expense"><h6>Total spent</h6>
      <div class="stat-value neg">₹<?php echo $fmt($expense_total['t']); ?></div>
      <div class="stat-sub"><?php echo count($expense_cats); ?> categories used</div>
    </div>
  </div>
  <div class="col-6 col-lg-4">
    <div class="stat-card income"><h6>Total income</h6>
      <div class="stat-value pos">₹<?php echo $fmt($income_total['t']); ?></div>
      <div class="stat-sub"><?php echo count($income_cats); ?> sources</div>
    </div>
  </div>
  <div class="col-12 col-lg-4">
    <div class="stat-card"><h6>Net</h6>
      <div class="stat-value <?php echo ((float) $income_total['t'] - (float) $expense_total['t']) >= 0 ? 'pos' : 'neg'; ?>">
        ₹<?php echo $fmt((float) $income_total['t'] - (float) $expense_total['t']); ?>
      </div>
      <div class="stat-sub">income minus expenses</div>
    </div>
  </div>
</div>

<div class="row g-3">
  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Spending split</h5></div>
      <div class="card-body">
        <?php if (empty($expense_cats)) { ?>
          <div class="empty-state py-5"><div class="icon">🏷️</div><p class="mb-0">No expenses in this period.</p></div>
        <?php } else { ?>
          <div class="chart-box" style="height: 260px;"><canvas id="splitChart"></canvas></div>
        <?php } ?>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Expense categories</h5></div>
      <div class="card-body">
        <?php if (empty($expense_cats)) { ?>
          <div class="empty-state py-4"><p class="mb-0">Nothing to break down yet.</p></div>
        <?php } else { foreach ($expense_cats as $c) {
            $total = (float) $expense_total['t'];
            $share = $total > 0 ? ((float) $c['total'] / $total) * 100 : 0;
            $avg = (int) $c['c'] > 0 ? (float) $c['total'] / (int) $c['c'] : 0; ?>
        <div class="budget-row">
          <div class="br-head">
            <span class="br-name"><?php echo $cat_icons[$c['category']] ?? '•'; ?> <?php echo htmlspecialchars($c['category']); ?></span>
            <span class="br-val"><b>₹<?php echo $fmt($c['total']); ?></b> · <?php echo round($share); ?>% ·
              <?php echo (int) $c['c']; ?> txn · avg ₹<?php echo $fmt($avg); ?></span>
          </div>
          <div class="progress" style="height: 6px;">
            <div class="progress-bar" style="width: <?php echo round($share, 1); ?>%; background: var(--accent);"></div>
          </div>
        </div>
        <?php } } ?>
      </div>
    </div>
  </div>
</div>

<div class="card mt-3">
  <div class="card-header"><h5 class="mb-0">Income sources</h5></div>
  <div class="card-body p-0 px-3">
    <?php if (empty($income_cats)) { ?>
      <div class="empty-state py-4"><p class="mb-1">No income recorded in this period.</p><a href="add_income.php" class="chip">Add income</a></div>
    <?php } else { ?>
      <div class="txn-list">
        <?php foreach ($income_cats as $c) { ?>
        <div class="txn">
          <div class="txn-ico income"><?php echo $cat_icons[$c['category']] ?? '➕'; ?></div>
          <div class="txn-main">
            <div class="txn-title"><?php echo htmlspecialchars($c['category']); ?></div>
            <div class="txn-sub"><?php echo (int) $c['c']; ?> entries</div>
          </div>
          <div class="txn-amt income">+₹<?php echo $fmt($c['total']); ?></div>
        </div>
        <?php } ?>
      </div>
    <?php } ?>
  </div>
</div>

<div class="tabbar-spacer"></div>
</div>

<?php if (!empty($expense_cats)) { ?>
<script>
new Chart(document.getElementById('splitChart'), {
  type: 'doughnut',
  data: {
    labels: <?php echo json_encode($labels); ?>,
    datasets: [{
      data: <?php echo json_encode($values); ?>,
      backgroundColor: ['#C6F24E', '#6EE7A8', '#FFC978', '#FF8A70', '#9DB4FF', '#D4A0FF'],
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
</script>
<?php } ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
