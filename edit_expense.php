<?php
include("config/database.php");
require_once __DIR__ . '/config/banking.php';

Security::requireAuth();

$user_id = Security::getUserId();
$message = "";
$msgType = "danger";

if (!isset($_GET['id']) || !Security::validateInt($_GET['id'])) {
    header("Location: view_expense.php");
    exit();
}

$expense_id = intval($_GET['id']);
$expense = Security::fetchOne($conn, "SELECT * FROM expenses WHERE id = ? AND user_id = ?", [$expense_id, $user_id], "ii");

if (!$expense) {
    header("Location: view_expense.php");
    exit();
}

$bank_accounts = Banking::accountsForSelect($conn, $user_id, (int) ($expense['bank_account_id'] ?? 0));

if (isset($_POST['update'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('edit_expense', 30, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {

    $title = Security::sanitizeString($_POST['title'] ?? '');
    $amount = Security::validateAmount($_POST['amount'] ?? '');
    $category = Security::validateCategory($_POST['category'] ?? '');
    $date = Security::validateDate($_POST['expense_date'] ?? '');
    $description = Security::sanitizeString($_POST['description'] ?? '');
    $bank_check = Banking::parsePostedAccount($conn, $user_id, $_POST['bank_account_id'] ?? '', (int) ($expense['bank_account_id'] ?? 0));
    $new_bank_id = $bank_check['ok'] ? $bank_check['id'] : null;

    if (!$title || strlen($title) < 1) {
        $message = "Please enter a valid title.";
    } elseif ($amount === false) {
        $message = "Please enter a valid amount.";
    } elseif (!$category) {
        $message = "Please select a valid category.";
    } elseif (!$date) {
        $message = "Please enter a valid date.";
    } elseif (!$bank_check['ok']) {
        $message = $bank_check['error'];
    } else {
        Security::execute($conn,
            "UPDATE expenses SET title = ?, amount = ?, category = ?, expense_date = ?, description = ?, bank_account_id = ? WHERE id = ? AND user_id = ?",
            [$title, $amount, $category, $date, $description, $new_bank_id, $expense_id, $user_id],
            "sdsssiii"
        );
        // Reverse the old bank effect and apply the new one (prevents double deduction).
        $sync = Banking::syncTransaction($conn, $user_id, 'expense', $expense_id, $new_bank_id, $amount, $date, $title);
        if ($sync['ok']) {
            echo "<script>alert('Expense Updated Successfully'); window.location='view_expense.php';</script>";
            exit();
        }
        // Bank update failed: restore the previous expense values.
        Security::execute($conn,
            "UPDATE expenses SET title = ?, amount = ?, category = ?, expense_date = ?, description = ?, bank_account_id = ? WHERE id = ? AND user_id = ?",
            [$expense['title'], $expense['amount'], $expense['category'], $expense['expense_date'], $expense['description'], $expense['bank_account_id'], $expense_id, $user_id],
            "sdsssiii"
        );
        $message = $sync['error'];
    }
    }
}

if (isset($_POST['delete'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('delete_expense', 20, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        // Restore the bank balance first, then delete the expense.
        $rev = Banking::deleteTransaction($conn, $user_id, 'expense', $expense_id);
        if ($rev['ok']) {
            Security::execute($conn, "DELETE FROM expenses WHERE id = ? AND user_id = ?", [$expense_id, $user_id], "ii");
            header("Location: view_expense.php");
            exit();
        }
        $message = $rev['error'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Expense - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<div class="money-particles">
    <div class="money-particle">$</div><div class="money-particle">₹</div><div class="money-particle">€</div>
    <div class="money-particle">£</div><div class="money-particle">¥</div><div class="money-particle">💰</div>
    <div class="money-particle">💵</div><div class="money-particle">💸</div><div class="money-particle">$</div>
    <div class="money-particle">₹</div><div class="money-particle">🪙</div><div class="money-particle">💰</div>
    <div class="money-particle">€</div><div class="money-particle">💵</div><div class="money-particle">¥</div>
</div>

<nav class="navbar navbar-expand-lg navbar-dark">
<div class="container">
<a class="navbar-brand" href="dashboard.php"><img src="assets/images/logo.svg" alt="Logo" style="height: 30px; margin-right: 8px; vertical-align: middle;"> EXPENSE TRACKER</a>
<div class="navbar-nav ms-auto">
<a class="nav-link" href="dashboard.php">DASHBOARD</a>
<a class="nav-link" href="add_expense.php">+ ADD EXPENSE</a>
<a class="nav-link" href="view_expense.php">VIEW ALL</a>
<a class="nav-link" href="edit_profile.php">👤 PROFILE</a>
<a class="nav-link" href="logout.php">LOGOUT</a>
</div>
</div>
</nav>

<div class="container mt-4">
<div class="row justify-content-center">
<div class="col-md-7">

<?php if ($message != "") { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<div class="card fade-in mb-4">
<div class="card-header">
<h3>✏️ EDIT EXPENSE</h3>
</div>
<div class="card-body">
<form method="POST">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label>Title</label>
<input type="text" name="title" class="form-control" value="<?php echo htmlspecialchars($expense['title']); ?>" required maxlength="255">
</div>
<div class="mb-3">
<label>Amount (₹)</label>
<input type="number" step="0.01" min="0.01" max="99999999.99" name="amount" class="form-control" value="<?php echo $expense['amount']; ?>" required>
</div>
<div class="mb-3">
<label>Category</label>
<select name="category" class="form-control" required>
<option <?php if($expense['category']=='Food') echo 'selected'; ?>>Food</option>
<option <?php if($expense['category']=='Travel') echo 'selected'; ?>>Travel</option>
<option <?php if($expense['category']=='Shopping') echo 'selected'; ?>>Shopping</option>
<option <?php if($expense['category']=='Bills') echo 'selected'; ?>>Bills</option>
<option <?php if($expense['category']=='Others') echo 'selected'; ?>>Others</option>
</select>
</div>
<div class="mb-3">
<label>Date</label>
<input type="date" name="expense_date" class="form-control" value="<?php echo htmlspecialchars($expense['expense_date']); ?>" required>
</div>
<div class="mb-3">
<label>Bank Account <span style="color: var(--text-secondary);">(optional)</span></label>
<select name="bank_account_id" class="form-control">
<option value="">No bank account (cash / other)</option>
<?php foreach ($bank_accounts as $ba) {
    $ba_id = (int) $ba['id'];
    $selected = (string) ($expense['bank_account_id'] ?? '') === (string) $ba_id;
?>
<option value="<?php echo $ba_id; ?>"<?php echo $selected ? ' selected' : ''; ?>>
<?php echo htmlspecialchars(Banking::displayName($ba) . ' · ' . $ba['bank_name'] . ' ' . Banking::maskAccount($ba['account_number']) . ' · ₹' . Banking::money($ba['current_balance']) . ((int) $ba['is_active'] ? '' : ' (inactive)')); ?>
</option>
<?php } ?>
</select>
<small style="color: var(--text-secondary);">Changing the account or amount adjusts both balances automatically.</small>
</div>
<div class="mb-3">
<label>Description</label>
<textarea name="description" class="form-control" rows="3" maxlength="1000"><?php echo htmlspecialchars($expense['description']); ?></textarea>
</div>
<div class="d-flex gap-2">
<button type="submit" name="update" class="btn btn-success">💾 UPDATE EXPENSE</button>
<a href="view_expense.php" class="btn btn-secondary">← BACK</a>
</div>
</form>
</div>
</div>

<div class="card fade-in mb-4" style="border-color: rgba(255,0,0,0.3);">
<div class="card-header" style="background: rgba(255,0,0,0.1); border-bottom-color: rgba(255,0,0,0.3);">
<h3 style="color: #ff4444;">⚠️ DANGER ZONE</h3>
</div>
<div class="card-body">
<p style="color: var(--text-secondary);">Permanently delete this expense. This action cannot be undone.</p>
<form method="POST" onsubmit="return confirm('Are you sure you want to delete this expense?');">
<?php echo Security::csrfField(); ?>
<button type="submit" name="delete" class="btn" style="background: transparent; border: 2px solid #ff4444; color: #ff4444; font-family: 'Orbitron', sans-serif; font-weight: 700; letter-spacing: 2px; text-transform: uppercase;">🗑️ DELETE EXPENSE</button>
</form>
</div>
</div>

</div>
</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>