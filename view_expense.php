<?php
/**
 * Transaction history — expenses and incomes in one searchable ledger with
 * date, type and category filters.
 */
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();

$q    = trim((string) ($_GET['q'] ?? ''));
$type = $_GET['type'] ?? 'all';
if (!in_array($type, ['all', 'expense', 'income'], true)) $type = 'all';

$from_valid = Security::validateDate($_GET['from'] ?? '');
$from = $from_valid === false ? '' : $from_valid;
$to_valid = Security::validateDate($_GET['to'] ?? '');
$to = $to_valid === false ? '' : $to_valid;

// Category may be an expense category (Food…) or an income one (Salary…).
$category = trim((string) ($_GET['category'] ?? ''));
$valid_categories = array_merge(['Food', 'Travel', 'Shopping', 'Bills', 'Others'], Security::incomeCategories());
if ($category !== '' && !in_array($category, $valid_categories, true)) $category = '';

$rows = [];
$expense_total = 0.0;
$income_total = 0.0;

if ($type !== 'income') {
    $where = "user_id = ?";
    $params = [$user_id];
    $types = "i";
    if ($q !== '') {
        $where .= " AND (title LIKE ? OR description LIKE ? OR category LIKE ?)";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
        $types .= "sss";
    }
    if ($from !== '') { $where .= " AND expense_date >= ?"; $params[] = $from; $types .= "s"; }
    if ($to !== '')   { $where .= " AND expense_date <= ?"; $params[] = $to;   $types .= "s"; }
    if ($category !== '') { $where .= " AND category = ?"; $params[] = $category; $types .= "s"; }

    $expenses = Security::fetchAll($conn,
        "SELECT id, title, category, amount, expense_date AS txn_date, description FROM expenses WHERE $where",
        $params, $types);
    foreach ($expenses as $row) {
        $row['kind'] = 'expense';
        $rows[] = $row;
        $expense_total += (float) $row['amount'];
    }
}

if ($type !== 'expense') {
    $where = "user_id = ?";
    $params = [$user_id];
    $types = "i";
    if ($q !== '') {
        $where .= " AND (title LIKE ? OR description LIKE ? OR category LIKE ?)";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
        $types .= "sss";
    }
    if ($from !== '') { $where .= " AND income_date >= ?"; $params[] = $from; $types .= "s"; }
    if ($to !== '')   { $where .= " AND income_date <= ?"; $params[] = $to;   $types .= "s"; }
    if ($category !== '') { $where .= " AND category = ?"; $params[] = $category; $types .= "s"; }

    $incomes = Security::fetchAll($conn,
        "SELECT id, title, category, amount, income_date AS txn_date, description FROM incomes WHERE $where",
        $params, $types);
    foreach ($incomes as $row) {
        $row['kind'] = 'income';
        $rows[] = $row;
        $income_total += (float) $row['amount'];
    }
}

usort($rows, function ($a, $b) {
    $cmp = strcmp((string) $b['txn_date'], (string) $a['txn_date']);
    return $cmp !== 0 ? $cmp : ((int) $b['id'] <=> (int) $a['id']);
});
$rows = array_slice($rows, 0, 300);

$cat_icons = ['Food' => '🍜', 'Travel' => '🚕', 'Shopping' => '🛍️', 'Bills' => '🧾', 'Others' => '✨'];
$inc_icons = ['Salary' => '💼', 'Freelance' => '🧑‍💻', 'Business' => '🏢', 'Investments' => '📈', 'Gifts' => '🎁', 'Other' => '➕'];
$has_filter = ($q !== '' || $type !== 'all' || $from !== '' || $to !== '' || $category !== '');
$fmt = function ($v) { return number_format((float) $v, 2); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Transactions - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'view_expense'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Ledger</div>
    <h3>Transaction history</h3>
    <div class="sub">Every expense and every income, searchable and filterable.</div>
  </div>
  <div class="chip-row">
    <a href="add_expense.php" class="btn btn-success btn-sm">+ Expense</a>
    <a href="add_income.php" class="btn btn-secondary btn-sm">+ Income</a>
  </div>
</div>

<div class="card mb-3">
  <div class="card-body">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-12 col-md-4">
        <label>Search</label>
        <input type="text" name="q" class="form-control" placeholder="Title, note or category"
               value="<?php echo htmlspecialchars($q); ?>">
      </div>
      <div class="col-6 col-md-2">
        <label>Type</label>
        <select name="type" class="form-control">
          <option value="all"<?php echo $type === 'all' ? ' selected' : ''; ?>>All</option>
          <option value="expense"<?php echo $type === 'expense' ? ' selected' : ''; ?>>Expenses</option>
          <option value="income"<?php echo $type === 'income' ? ' selected' : ''; ?>>Income</option>
        </select>
      </div>
      <div class="col-6 col-md-2">
        <label>Category</label>
        <select name="category" class="form-control">
          <option value="">Any</option>
          <?php foreach ($valid_categories as $cat) { ?>
          <option value="<?php echo htmlspecialchars($cat); ?>"<?php echo $category === $cat ? ' selected' : ''; ?>>
            <?php echo htmlspecialchars($cat); ?>
          </option>
          <?php } ?>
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
      <div class="col-12 d-flex gap-2 mt-2">
        <button type="submit" class="btn btn-success">Apply filters</button>
        <?php if ($has_filter) { ?><a href="view_expense.php" class="btn btn-secondary">Reset</a><?php } ?>
      </div>
    </form>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-4">
    <div class="stat-card income">
      <h6>Income shown</h6>
      <div class="stat-value pos">₹<?php echo $fmt($income_total); ?></div>
    </div>
  </div>
  <div class="col-4">
    <div class="stat-card expense">
      <h6>Expenses shown</h6>
      <div class="stat-value neg">₹<?php echo $fmt($expense_total); ?></div>
    </div>
  </div>
  <div class="col-4">
    <div class="stat-card">
      <h6>Net</h6>
      <div class="stat-value <?php echo ($income_total - $expense_total) >= 0 ? 'pos' : 'neg'; ?>">
        ₹<?php echo $fmt($income_total - $expense_total); ?>
      </div>
      <div class="stat-sub"><?php echo count($rows); ?> entries</div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <h5 class="mb-0"><?php echo count($rows); ?> transaction<?php echo count($rows) === 1 ? '' : 's'; ?></h5>
    <span class="text-muted" style="font-size: .78rem;">Tap a row to edit</span>
  </div>
  <div class="card-body p-0 px-3">
    <?php if (empty($rows)) { ?>
      <div class="empty-state py-5">
        <div class="icon">🔎</div>
        <p class="mb-1"><?php echo $has_filter ? 'No transactions match these filters.' : 'No transactions yet.'; ?></p>
        <?php if (!$has_filter) { ?><a href="add_expense.php" class="chip">Add your first expense</a><?php } ?>
      </div>
    <?php } else { ?>
      <div class="txn-list">
        <?php foreach ($rows as $row) {
            $is_income = $row['kind'] === 'income';
            $icon = $is_income ? ($inc_icons[$row['category']] ?? '➕') : ($cat_icons[$row['category']] ?? '•');
            $href = $is_income ? 'add_income.php?id=' . (int) $row['id'] : 'edit_expense.php?id=' . (int) $row['id']; ?>
        <a class="txn" href="<?php echo $href; ?>">
          <div class="txn-ico <?php echo $is_income ? 'income' : 'expense'; ?>"><?php echo $icon; ?></div>
          <div class="txn-main">
            <div class="txn-title"><?php echo htmlspecialchars($row['title']); ?></div>
            <div class="txn-sub">
              <?php echo htmlspecialchars($row['category']); ?> · <?php echo htmlspecialchars((string) $row['txn_date']); ?>
              <?php if (!empty($row['description'])) { ?> · <?php echo htmlspecialchars(mb_substr($row['description'], 0, 40)); ?><?php } ?>
            </div>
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

<a href="dashboard.php" class="btn btn-secondary mt-3">← Back to dashboard</a>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
