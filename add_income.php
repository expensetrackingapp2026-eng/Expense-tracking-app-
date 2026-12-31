<?php
/**
 * Add / edit income. Incomes are a separate ledger from expenses; the
 * dashboard, history and reports combine both.
 *
 * GET  add_income.php            -> blank form
 * GET  add_income.php?id=12      -> edit form
 * POST save / delete             -> CSRF protected
 */
include("config/database.php");
require_once __DIR__ . '/config/banking.php';

Security::requireAuth();
$user_id = Security::getUserId();
$user_name = Security::getUserName();

$message = '';
$msgType = 'danger';
$edit = null;

$posted_id = Security::validateInt($_POST['id'] ?? $_GET['id'] ?? 0) ?: 0;
if ($posted_id) {
    $edit = Security::fetchOne($conn, "SELECT * FROM incomes WHERE id = ? AND user_id = ?", [$posted_id, $user_id], "ii");
    if (!$edit) {
        header("Location: add_income.php");
        exit();
    }
}

$bank_accounts = Banking::accountsForSelect($conn, $user_id, (int) ($edit['bank_account_id'] ?? 0));

if (isset($_POST['save'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('add_income', 40, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $title       = Security::sanitizeString($_POST['title'] ?? '');
        $amount      = Security::validateAmount($_POST['amount'] ?? '');
        $category    = Security::validateIncomeCategory($_POST['category'] ?? '');
        $income_date = Security::validateDate($_POST['income_date'] ?? '');
        $description = Security::sanitizeString($_POST['description'] ?? '');
        $bank_check = Banking::parsePostedAccount($conn, $user_id, $_POST['bank_account_id'] ?? '', (int) ($edit['bank_account_id'] ?? 0));
        $bank_account_id = $bank_check['ok'] ? $bank_check['id'] : null;

        if (!$title || strlen($title) < 1) {
            $message = 'Please enter a valid source name.';
        } elseif ($amount === false) {
            $message = 'Please enter a valid amount between ₹0.01 and ₹99,999,999.99.';
        } elseif (!$category) {
            $message = 'Please select a valid income category.';
        } elseif (!$income_date) {
            $message = 'Please enter a valid date.';
        } elseif (!$bank_check['ok']) {
            $message = $bank_check['error'];
        } elseif ($edit) {
            $ok = Security::execute($conn,
                "UPDATE incomes SET title = ?, amount = ?, category = ?, income_date = ?, description = ?, bank_account_id = ? WHERE id = ? AND user_id = ?",
                [$title, $amount, $category, $income_date, $description, $bank_account_id, $edit['id'], $user_id], "sdsssiii");
            if ($ok !== false) {
                // Reverse the old bank effect and apply the new one.
                $sync = Banking::syncTransaction($conn, $user_id, 'income', (int) $edit['id'], $bank_account_id, $amount, $income_date, $title);
                if ($sync['ok']) {
                    header("Location: add_income.php?saved=1");
                    exit();
                }
                // Bank update failed: restore the previous income values.
                Security::execute($conn,
                    "UPDATE incomes SET title = ?, amount = ?, category = ?, income_date = ?, description = ?, bank_account_id = ? WHERE id = ? AND user_id = ?",
                    [$edit['title'], $edit['amount'], $edit['category'], $edit['income_date'], $edit['description'], $edit['bank_account_id'], $edit['id'], $user_id], "sdsssiii");
                $message = $sync['error'];
            } else {
                $message = 'Could not update this income. Please try again.';
            }
        } else {
            $ok = Security::insert($conn,
                "INSERT INTO incomes(user_id, title, amount, category, income_date, description, bank_account_id) VALUES(?, ?, ?, ?, ?, ?, ?)",
                [$user_id, $title, $amount, $category, $income_date, $description, $bank_account_id], "isdsssi");
            if ($ok) {
                $sync = Banking::syncTransaction($conn, $user_id, 'income', (int) $ok, $bank_account_id, $amount, $income_date, $title);
                if ($sync['ok']) {
                    header("Location: add_income.php?saved=1");
                    exit();
                }
                // Roll back the income so the ledger and the bank balance stay in step.
                Security::execute($conn, "DELETE FROM incomes WHERE id = ? AND user_id = ?", [(int) $ok, $user_id], "ii");
                $message = $sync['error'];
            } else {
                $message = 'Could not save this income. Please try again.';
            }
        }
    }
}

if (isset($_POST['delete'])) {
    Security::verifyCsrf();
    $id = Security::validateInt($_POST['id'] ?? 0);
    if ($id) {
        // Restore the bank balance first, then delete the income.
        $rev = Banking::deleteTransaction($conn, $user_id, 'income', $id);
        if ($rev['ok']) {
            Security::execute($conn, "DELETE FROM incomes WHERE id = ? AND user_id = ?", [$id, $user_id], "ii");
            header("Location: add_income.php?deleted=1");
            exit();
        }
        $message = $rev['error'];
    } else {
        header("Location: add_income.php?deleted=1");
        exit();
    }
}

if (isset($_GET['saved']) && $message === '') {
    $message = $edit ? 'Income updated.' : 'Income added to your balance.';
    $msgType = 'success';
} elseif (isset($_GET['deleted']) && $message === '') {
    $message = 'Income entry deleted.';
    $msgType = 'success';
}

$month = date('Y-m');
$this_month = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS total, COUNT(*) AS c FROM incomes WHERE user_id = ? AND income_date LIKE ?",
    [$user_id, $month . '%'], "is");
$all_time = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS total FROM incomes WHERE user_id = ?", [$user_id], "i");
$recent = Security::fetchAll($conn,
    "SELECT * FROM incomes WHERE user_id = ? ORDER BY income_date DESC, id DESC LIMIT 12", [$user_id], "i");

$active = 'add_income';
$compact = false;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo $edit ? 'Edit Income' : 'Add Income'; ?> - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Money in</div>
    <h1><?php echo $edit ? 'Edit income' : 'Add income'; ?></h1>
    <p class="text-muted mb-0">Salary, freelance payouts and anything else that grows your balance.</p>
  </div>
  <a href="view_expense.php" class="btn btn-secondary">View history</a>
</div>

<?php if ($message !== '') { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card">
      <div class="card-header"><h5 class="mb-0">Income details</h5></div>
      <div class="card-body">
        <form method="POST" novalidate>
          <?php echo Security::csrfField(); ?>
          <?php if ($edit) { ?><input type="hidden" name="id" value="<?php echo (int) $edit['id']; ?>"><?php } ?>

          <div class="mb-3">
            <label>Source</label>
            <input type="text" name="title" class="form-control" maxlength="100" required
                   placeholder="e.g. November salary"
                   value="<?php echo htmlspecialchars($edit['title'] ?? ''); ?>">
          </div>

          <div class="row g-3">
            <div class="col-sm-6 mb-3">
              <label>Amount (₹)</label>
              <input type="number" name="amount" class="form-control" step="0.01" min="0.01" max="99999999.99" required
                     placeholder="0.00" value="<?php echo htmlspecialchars((string) ($edit['amount'] ?? '')); ?>">
            </div>
            <div class="col-sm-6 mb-3">
              <label>Date</label>
              <input type="date" name="income_date" class="form-control" required
                     max="<?php echo date('Y-m-d', strtotime('+1 year')); ?>"
                     value="<?php echo htmlspecialchars($edit['income_date'] ?? date('Y-m-d')); ?>">
            </div>
          </div>

          <div class="mb-3">
            <label>Category</label>
            <select name="category" class="form-control" required>
              <?php foreach (Security::incomeCategories() as $cat) { ?>
              <option value="<?php echo htmlspecialchars($cat); ?>"<?php echo (($edit['category'] ?? 'Salary') === $cat) ? ' selected' : ''; ?>>
                <?php echo htmlspecialchars($cat); ?>
              </option>
              <?php } ?>
            </select>
          </div>

          <div class="mb-3">
            <label>Bank account <span class="text-muted">(optional)</span></label>
            <select name="bank_account_id" class="form-control">
              <option value="">No bank account (cash / other)</option>
              <?php foreach ($bank_accounts as $ba) {
                  $ba_id = (int) $ba['id'];
                  $selected = (string) ($edit['bank_account_id'] ?? '') === (string) $ba_id;
              ?>
              <option value="<?php echo $ba_id; ?>"<?php echo $selected ? ' selected' : ''; ?>>
                <?php echo htmlspecialchars(Banking::displayName($ba) . ' · ' . $ba['bank_name'] . ' ' . Banking::maskAccount($ba['account_number']) . ' · ₹' . Banking::money($ba['current_balance']) . ((int) $ba['is_active'] ? '' : ' (inactive)')); ?>
              </option>
              <?php } ?>
            </select>
            <small class="text-muted">The selected account balance will increase by this income.</small>
          </div>

          <div class="mb-3">
            <label>Note <span class="text-muted">(optional)</span></label>
            <textarea name="description" class="form-control" rows="3" maxlength="500"
                      placeholder="Anything worth remembering"><?php echo htmlspecialchars($edit['description'] ?? ''); ?></textarea>
          </div>

          <div class="d-flex gap-2">
            <button type="submit" name="save" class="btn btn-success"><?php echo $edit ? 'Save changes' : 'Add income'; ?></button>
            <?php if ($edit) { ?><a href="add_income.php" class="btn btn-secondary">Cancel</a><?php } ?>
          </div>
        </form>

        <?php if ($edit) { ?>
        <form method="POST" class="mt-3" onsubmit="return confirm('Delete this income entry?');">
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="id" value="<?php echo (int) $edit['id']; ?>">
          <button type="submit" name="delete" class="btn btn-danger btn-sm">Delete income</button>
        </form>
        <?php } ?>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="row g-3 mb-3">
      <div class="col-6">
        <div class="stat-card">
          <div class="eyebrow">This month</div>
          <div class="num">₹<?php echo number_format($this_month['total'], 2); ?></div>
          <div class="text-muted" style="font-size: .78rem;"><?php echo (int) $this_month['c']; ?> entries</div>
        </div>
      </div>
      <div class="col-6">
        <div class="stat-card">
          <div class="eyebrow">All time</div>
          <div class="num">₹<?php echo number_format($all_time['total'], 2); ?></div>
          <div class="text-muted" style="font-size: .78rem;">total earned</div>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><h5 class="mb-0">Recent income</h5></div>
      <div class="card-body p-0">
        <?php if (empty($recent)) { ?>
        <div class="empty-state p-4">
          <div class="icon">💵</div>
          <p class="mb-0">No income recorded yet.</p>
        </div>
        <?php } else { ?>
        <div class="txn-list">
          <?php foreach ($recent as $row) { ?>
          <div class="txn">
            <div class="txn-ico income">＋</div>
            <div class="txn-main">
              <div class="txn-title"><?php echo htmlspecialchars($row['title']); ?></div>
              <div class="txn-sub"><?php echo htmlspecialchars($row['category']); ?> · <?php echo htmlspecialchars($row['income_date']); ?></div>
            </div>
            <div class="txn-amt income">+₹<?php echo number_format($row['amount'], 2); ?></div>
            <a class="chip" href="add_income.php?id=<?php echo (int) $row['id']; ?>">Edit</a>
          </div>
          <?php } ?>
        </div>
        <?php } ?>
      </div>
    </div>
  </div>
</div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
