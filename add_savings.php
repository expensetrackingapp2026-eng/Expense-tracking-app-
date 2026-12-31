<?php
/**
 * Add money to a savings goal.
 *
 * The deposit runs in Savings::deposit(), inside a MySQL transaction with a
 * per-user lock. The hidden request_id makes a resubmitted form a no-op.
 */
include("config/database.php");
require_once __DIR__ . '/config/savings.php';

Security::requireAuth();
$user_id = Security::getUserId();

$goal_id = Security::validateInt($_GET['id'] ?? $_POST['goal_id'] ?? 0);
$goal = $goal_id ? Savings::getGoal($conn, $user_id, $goal_id) : null;
if (!$goal) {
    header("Location: piggy_bank.php");
    exit();
}
if ($goal['status'] === 'completed') {
    header("Location: withdraw_savings.php?id=" . (int) $goal['id'] . "&already_complete=1");
    exit();
}

$message = '';
$msgType = 'danger';
$amount_input = '';

// One idempotency key per rendered form. A POST reuses the key it was sent
// with, so the session copy still matches and can be checked.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['deposit'])) {
    $request_id = (string) ($_POST['request_id'] ?? '');
} else {
    $request_id = Savings::requestId();
    $_SESSION['piggy_deposit_token'] = ['goal_id' => (int) $goal['id'], 'request_id' => $request_id, 'at' => time()];
}

if (isset($_POST['deposit'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('savings_deposit', 30, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $amount_input = trim((string) ($_POST['amount'] ?? ''));
        $amount = Security::validateAmount($amount_input);
        $posted_request = (string) ($_POST['request_id'] ?? '');
        $note = Security::sanitizeString($_POST['description'] ?? '');
        $token = $_SESSION['piggy_deposit_token'] ?? null;

        if ($amount === false) {
            $message = 'Enter a deposit amount greater than zero.';
        } elseif (!$token || !hash_equals((string) $token['request_id'], $posted_request) || (int) $token['goal_id'] !== (int) $goal['id']) {
            $message = 'This deposit form has already been used. Start a new deposit.';
        } elseif ($amount > (float) $goal['target_amount'] - (float) $goal['saved_amount'] + Savings::EPS) {
            $message = 'You can add at most ₹' . Savings::money((float) $goal['target_amount'] - (float) $goal['saved_amount']) . ' to complete this goal.';
        } else {
            $result = Savings::deposit($conn, $user_id, (int) $goal['id'], $amount, $posted_request, $note);

            if (!empty($result['ok'])) {
                unset($_SESSION['piggy_deposit_token']);
                $flag = !empty($result['completed']) ? 'completed=1' : 'deposited=1';
                header("Location: goal_details.php?id=" . (int) $goal['id'] . "&" . $flag);
                exit();
            }
            $message = $result['error'] ?? 'The deposit could not be completed.';
        }

        // The session token is left untouched, so the re-rendered form can be
        // resubmitted after a validation error.
    }
}

$available = Savings::availableBalance($conn, $user_id);
$remaining = max(0, (float) $goal['target_amount'] - (float) $goal['saved_amount']);
$pct = Savings::percent($goal['saved_amount'], $goal['target_amount']);
$quick = [100, 500, 1000, 2000];
$fmt = function ($v) { return Savings::money($v); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Add Money - Piggy Bank</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'piggy'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4" style="max-width: 880px;">

<div class="page-head">
  <div>
    <div class="eyebrow"><?php echo htmlspecialchars($goal['category']); ?></div>
    <h1>Add money</h1>
    <div class="sub"><?php echo Savings::iconEmoji($goal['icon']); ?> <?php echo htmlspecialchars($goal['goal_name']); ?></div>
  </div>
  <a href="goal_details.php?id=<?php echo (int) $goal['id']; ?>" class="btn btn-secondary">Back to goal</a>
</div>

<?php if ($message !== '') { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card">
      <div class="card-header"><h5 class="mb-0">Deposit details</h5></div>
      <div class="card-body">
        <form method="POST" novalidate>
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="goal_id" value="<?php echo (int) $goal['id']; ?>">
          <input type="hidden" name="request_id" value="<?php echo htmlspecialchars($request_id); ?>">

          <div class="mb-2">
            <label>Amount (₹)</label>
            <input type="number" name="amount" id="amountInput" class="form-control form-control-lg" step="0.01"
                   min="0.01" max="<?php echo $remaining; ?>" required placeholder="0.00"
                   value="<?php echo htmlspecialchars($amount_input); ?>">
          </div>

          <div class="chip-row mb-3">
            <?php foreach ($quick as $q) { ?>
            <button type="button" class="chip chip-btn" data-amount="<?php echo $q; ?>">+₹<?php echo number_format($q); ?></button>
            <?php } ?>
            <button type="button" class="chip chip-btn" data-amount="<?php echo $remaining; ?>">Remaining ₹<?php echo $fmt($remaining); ?></button>
          </div>

          <div class="mb-3">
            <label>Note <span class="text-muted">(optional)</span></label>
            <input type="text" name="description" class="form-control" maxlength="200"
                   placeholder="e.g. Diwali bonus">
          </div>

          <button type="submit" name="deposit" class="btn btn-success w-100">Confirm deposit</button>
          <p class="text-muted mt-3 mb-0" style="font-size: .78rem;">
            🔒 Deposits stay locked until this goal reaches 100%. Available balance:
            <b>₹<?php echo $fmt($available); ?></b> · remaining target: <b>₹<?php echo $fmt($remaining); ?></b>.
          </p>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card">
      <div class="card-body">
        <div class="goal-top mb-3">
          <div class="goal-ico"><?php echo Savings::iconEmoji($goal['icon']); ?></div>
          <div class="goal-title">
            <div class="gt-name"><?php echo htmlspecialchars($goal['goal_name']); ?></div>
            <div class="gt-cat">Target <?php echo $goal['target_date'] ? date('d M Y', strtotime($goal['target_date'])) : '—'; ?></div>
          </div>
        </div>
        <div class="goal-amounts">
          <div><span class="ga-k">Saved</span><span class="ga-v">₹<?php echo $fmt($goal['saved_amount']); ?></span></div>
          <div class="text-end"><span class="ga-k">Target</span><span class="ga-v">₹<?php echo $fmt($goal['target_amount']); ?></span></div>
        </div>
        <div class="progress goal-progress" style="height: 8px;">
          <div class="progress-bar" style="width: <?php echo round($pct, 1); ?>%;"></div>
        </div>
        <div class="goal-meta"><span><b><?php echo round($pct); ?>%</b> funded</span><span>₹<?php echo $fmt($remaining); ?> to go</span></div>

        <hr style="border-color: var(--border-color);">
        <div class="mini-ledger">
          <div><span>Available balance</span><b>₹<?php echo $fmt($available); ?></b></div>
          <div><span>Remaining target</span><b>₹<?php echo $fmt($remaining); ?></b></div>
          <div><span>Goal status</span><b>🔒 Locked</b></div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="tabbar-spacer"></div>
</div>

<script>
document.querySelectorAll('.chip-btn').forEach(function (btn) {
  btn.addEventListener('click', function () {
    var input = document.getElementById('amountInput');
    input.value = Number(btn.dataset.amount).toFixed(2);
    input.focus();
  });
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
