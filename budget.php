<?php
/**
 * Budget management — monthly limit, progress, pace and category pressure.
 * The limit lives in user_settings.monthly_budget (same field the dashboard uses).
 */
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();
$month = date('Y-m');
$days_in_month = (int) date('t');
$day_of_month = (int) date('j');

if (isset($_POST['set_budget'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('set_budget', 10, 60);
    if (!$rate['allowed']) {
        $error = $rate['message'];
    } else {
        $value = filter_var($_POST['budget'] ?? 0, FILTER_VALIDATE_FLOAT);
        if ($value === false || $value < 0 || $value > 99999999.99) {
            $error = 'Enter a budget between ₹0 and ₹99,999,999.99.';
        } else {
            $value = round($value, 2);
            $existing = Security::fetchOne($conn, "SELECT user_id FROM user_settings WHERE user_id = ?", [$user_id], "i");
            if ($existing) {
                Security::execute($conn, "UPDATE user_settings SET monthly_budget = ? WHERE user_id = ?", [$value, $user_id], "di");
            } else {
                Security::insert($conn, "INSERT INTO user_settings(user_id, monthly_budget) VALUES(?, ?)", [$user_id, $value], "id");
            }
            header("Location: budget.php?saved=1");
            exit();
        }
    }
}

$settings = Security::fetchOne($conn, "SELECT monthly_budget FROM user_settings WHERE user_id = ?", [$user_id], "i");
$budget = $settings ? (float) $settings['monthly_budget'] : 0.0;
$saved = isset($_GET['saved']);

$spent_row = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date LIKE ?",
    [$user_id, $month . '%'], "is");
$spent = (float) $spent_row['t'];

$remaining = $budget - $spent;
$pct = $budget > 0 ? ($spent / $budget) * 100 : 0.0;
$daily_avg = $day_of_month > 0 ? $spent / $day_of_month : 0.0;
$projected = $daily_avg * $days_in_month;
$per_day_left = ($days_in_month - $day_of_month) > 0 && $remaining > 0
    ? $remaining / ($days_in_month - $day_of_month)
    : 0.0;

// Cumulative spend for this month, day by day (for the chart).
$daily = array_fill(1, $days_in_month, 0.0);
$daily_rows = Security::fetchAll($conn,
    "SELECT DAY(expense_date) AS d, COALESCE(SUM(amount),0) AS t
       FROM expenses WHERE user_id = ? AND expense_date LIKE ?
      GROUP BY DAY(expense_date)",
    [$user_id, $month . '%'], "is");
foreach ($daily_rows as $r) $daily[(int) $r['d']] = (float) $r['t'];

$labels = [];
$cumulative = [];
$running = 0.0;
for ($d = 1; $d <= $days_in_month; $d++) {
    $running += $daily[$d];
    $labels[] = (string) $d;
    $cumulative[] = round($running, 2);
}

$cats = Security::fetchAll($conn,
    "SELECT category, COALESCE(SUM(amount),0) AS total, COUNT(*) AS c
       FROM expenses WHERE user_id = ? AND expense_date LIKE ?
      GROUP BY category ORDER BY total DESC",
    [$user_id, $month . '%'], "is");

$cat_icons = ['Food' => '🍜', 'Travel' => '🚕', 'Shopping' => '🛍️', 'Bills' => '🧾', 'Others' => '✨'];
$fmt = function ($v) { return number_format((float) $v, 2); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Budget - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body>

<?php $active = 'budget'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Planning · <?php echo date('F Y'); ?></div>
    <h3>Budget management</h3>
    <div class="sub">Set a monthly limit and watch your pace.</div>
  </div>
  <a href="reports.php" class="chip">Open reports →</a>
</div>

<?php if (!empty($error)) { ?>
<div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
<?php } elseif ($saved) { ?>
<div class="alert alert-success">Budget updated.</div>
<?php } ?>

<div class="balance-hero mb-3">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
    <div>
      <div class="bh-label">Monthly budget</div>
      <div class="bh-amount">₹<?php echo $fmt($budget); ?></div>
      <div class="bh-split">
        <div><div class="k">Spent</div><div class="v out">₹<?php echo $fmt($spent); ?></div></div>
        <div><div class="k">Remaining</div>
          <div class="v <?php echo $remaining >= 0 ? 'in' : 'out'; ?>">₹<?php echo $fmt($remaining); ?></div>
        </div>
        <div><div class="k">Used</div><div class="v"><?php echo round($pct); ?>%</div></div>
      </div>
    </div>
    <div style="min-width: 220px;">
      <div class="bh-label mb-2">Set a new limit</div>
      <form method="POST" class="d-flex gap-2">
        <?php echo Security::csrfField(); ?>
        <input type="number" name="budget" class="form-control" step="0.01" min="0" max="99999999.99"
               value="<?php echo $budget > 0 ? $fmt($budget) : ''; ?>" placeholder="0.00" required>
        <button type="submit" name="set_budget" class="btn btn-success">Save</button>
      </form>
    </div>
  </div>
  <div class="mt-4">
    <div class="progress" style="height: 9px;">
      <div class="progress-bar" role="progressbar"
           style="width: <?php echo min(100, round($pct, 1)); ?>%; background: <?php echo $pct >= 90 ? 'var(--expense)' : 'var(--accent)'; ?>;"
           aria-valuenow="<?php echo round(min(100, $pct)); ?>" aria-valuemin="0" aria-valuemax="100"></div>
    </div>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Daily average</h6>
      <div class="stat-value">₹<?php echo $fmt($daily_avg); ?></div>
      <div class="stat-sub">day <?php echo $day_of_month; ?> of <?php echo $days_in_month; ?></div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card <?php echo ($budget > 0 && $projected > $budget) ? 'warn' : ''; ?>">
      <h6>Projected month</h6>
      <div class="stat-value <?php echo ($budget > 0 && $projected > $budget) ? 'neg' : ''; ?>">₹<?php echo $fmt($projected); ?></div>
      <div class="stat-sub">at the current pace</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card income"><h6>Safe to spend / day</h6>
      <div class="stat-value pos">₹<?php echo $fmt($per_day_left); ?></div>
      <div class="stat-sub">for the rest of the month</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Transactions</h6>
      <div class="stat-value"><?php echo (int) $spent_row['c']; ?></div>
      <div class="stat-sub">this month</div>
    </div>
  </div>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Spending pace</h5></div>
      <div class="card-body">
        <div class="chart-box" style="height: 280px;"><canvas id="paceChart"></canvas></div>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Category pressure</h5></div>
      <div class="card-body">
        <?php if (empty($cats)) { ?>
          <div class="empty-state py-5"><div class="icon">🎯</div><p class="mb-0">No spending recorded this month.</p></div>
        <?php } else { ?>
          <?php foreach ($cats as $c) {
              $share = $spent > 0 ? ((float) $c['total'] / $spent) * 100 : 0; ?>
          <div class="budget-row">
            <div class="br-head">
              <span class="br-name"><?php echo $cat_icons[$c['category']] ?? '•'; ?> <?php echo htmlspecialchars($c['category']); ?></span>
              <span class="br-val"><b>₹<?php echo $fmt($c['total']); ?></b> · <?php echo round($share); ?>%</span>
            </div>
            <div class="progress" style="height: 6px;">
              <div class="progress-bar" style="width: <?php echo round($share, 1); ?>%; background: var(--accent);"></div>
            </div>
          </div>
          <?php } ?>
        <?php } ?>
      </div>
    </div>
  </div>
</div>

<div class="tabbar-spacer"></div>
</div>

<script>
const fmt = v => '₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 0 });
new Chart(document.getElementById('paceChart'), {
  type: 'line',
  data: {
    labels: <?php echo json_encode($labels); ?>,
    datasets: [
      {
        label: 'Cumulative spend',
        data: <?php echo json_encode($cumulative); ?>,
        borderColor: '#C6F24E',
        backgroundColor: 'rgba(198,242,78,0.12)',
        fill: true, tension: 0.35, pointRadius: 0, borderWidth: 2
      },
      {
        label: 'Budget',
        data: Array(<?php echo $days_in_month; ?>).fill(<?php echo json_encode($budget); ?>),
        borderColor: 'rgba(255,138,112,0.85)', borderDash: [6, 6], pointRadius: 0, borderWidth: 1.5, fill: false
      }
    ]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: {
      legend: { labels: { color: '#96A586', boxWidth: 10, usePointStyle: true, font: { size: 11 } } },
      tooltip: {
        backgroundColor: '#0F150A', borderColor: '#2C3620', borderWidth: 1,
        callbacks: { label: ctx => ctx.dataset.label + ': ' + fmt(ctx.parsed.y) }
      }
    },
    scales: {
      x: { grid: { display: false }, ticks: { color: '#96A586', maxTicksLimit: 10 }, border: { display: false } },
      y: { grid: { color: 'rgba(233,241,221,0.07)' }, ticks: { color: '#96A586', callback: v => fmt(v) }, border: { display: false }, beginAtZero: true }
    }
  }
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
