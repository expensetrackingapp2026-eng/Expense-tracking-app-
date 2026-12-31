<?php
/**
 * Withdraw from a savings goal — allowed ONLY once the goal is completed.
 *
 * The lock is enforced by Savings::withdraw() on the server; this page merely
 * reflects it, so a crafted POST cannot bypass it either.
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

$is_completed = $goal['status'] === 'completed';
$message = '';
$msgType = 'danger';
$amount_input = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['withdraw'])) {
    $request_id = (string) ($_POST['request_id'] ?? '');
} else {
    $request_id = Savings::requestId();
    $_SESSION['piggy_withdraw_token'] = ['goal_id' => (int) $goal['id'], 'request_id' => $request_id, 'at' => time()];
}

if (isset($_POST['withdraw'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('savings_withdraw', 20, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $amount_input = trim((string) ($_POST['amount'] ?? ''));
        $amount = Security::validateAmount($amount_input);
        $posted_request = (string) ($_POST['request_id'] ?? '');
        $note = Security::sanitizeString($_POST['description'] ?? '');
        $token = $_SESSION['piggy_withdraw_token'] ?? null;

        if (!$is_completed) {
            // Defence in depth: the domain function refuses this too.
            $message = '🔒 This goal is still locked. Complete it before withdrawing.';
        } elseif ($amount === false) {
            $message = 'Enter a withdrawal amount greater than zero.';
        } elseif (!$token || !hash_equals((string) $token['request_id'], $posted_request) || (int) $token['goal_id'] !== (int) $goal['id']) {
            $message = 'This withdrawal form has already been used. Start a new withdrawal.';
        } else {
            $result = Savings::withdraw($conn, $user_id, (int) $goal['id'], $amount, $posted_request, $note);
            if (!empty($result['ok'])) {
                unset($_SESSION['piggy_withdraw_token']);
                header("Location: goal_details.php?id=" . (int) $goal['id'] . "&withdrawn=1");
                exit();
            }
            $message = $result['error'] ?? 'The withdrawal could not be completed.';
        }

        // Session token kept as-is: the form can be retried after an error.
    }
}

$remaining = max(0, (float) $goal['target_amount'] - (float) $goal['saved_amount']);
$pct = Savings::percent($goal['saved_amount'], $goal['target_amount']);
$available = Savings::availableBalance($conn, $user_id);
$fmt = function ($v) { return Savings::money($v); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Withdraw - <?php echo htmlspecialchars($goal['goal_name']); ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'piggy'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4" style="max-width: 880px;">

<div class="page-head">
  <div>
    <div class="eyebrow"><?php echo $is_completed ? 'Completed goal' : 'Locked goal'; ?></div>
    <h1>Withdraw savings</h1>
    <div class="sub"><?php echo Savings::iconEmoji($goal['icon']); ?> <?php echo htmlspecialchars($goal['goal_name']); ?></div>
  </div>
  <a href="goal_details.php?id=<?php echo (int) $goal['id']; ?>" class="btn btn-secondary">Back to goal</a>
</div>

<?php if (isset($_GET['already_complete'])) { ?>
<div class="alert alert-success">This goal is already complete — you can withdraw from it below.</div>
<?php } ?>
<?php if ($message !== '') { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<?php if (!$is_completed) { ?>
  <div class="locked-panel">
    <div class="lock-emoji">🔒</div>
    <h3>Withdrawals are locked</h3>
    <p class="text-muted mb-3">
      You have saved <b>₹<?php echo $fmt($goal['saved_amount']); ?></b> of
      <b>₹<?php echo $fmt($goal['target_amount']); ?></b>. Add
      <b>₹<?php echo $fmt($remaining); ?></b> more to reach 100% and unlock withdrawals.
    </p>
    <div class="progress goal-progress mb-3" style="height: 10px; max-width: 420px; margin: 0 auto;">
      <div class="progress-bar locked" style="width: <?php echo round($pct, 1); ?>%;"></div>
    </div>
    <div class="d-flex gap-2 justify-content-center flex-wrap">
      <a href="add_savings.php?id=<?php echo (int) $goal['id']; ?>" class="btn btn-success">Add ₹<?php echo $fmt($remaining); ?></a>
      <button class="btn btn-secondary" disabled>🔒 Withdraw money</button>
    </div>
    <p class="text-muted mt-3 mb-0" style="font-size: .76rem;">
      The lock is enforced on the server: direct requests to this page or its form are rejected.
    </p>
  </div>
<?php } else { ?>
  <div class="row g-3">
    <div class="col-lg-7">
      <div class="card">
        <div class="card-header"><h5 class="mb-0">Withdraw from this goal</h5></div>
        <div class="card-body">
          <div class="alert alert-success py-2">
            🎉 Goal completed — <b>₹<?php echo $fmt($goal['saved_amount']); ?></b> available to withdraw.
          </div>
          <form method="POST" novalidate>
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="goal_id" value="<?php echo (int) $goal['id']; ?>">
            <input type="hidden" name="request_id" value="<?php echo htmlspecialchars($request_id); ?>">

            <div class="mb-2">
              <label>Amount (₹)</label>
              <input type="number" name="amount" id="amountInput" class="form-control form-control-lg"
                     step="0.01" min="0.01" max="<?php echo number_format((float) $goal['saved_amount'], 2, '.', ''); ?>" required
                     placeholder="0.00" value="<?php echo htmlspecialchars($amount_input); ?>">
            </div>

            <div class="chip-row mb-3">
              <button type="button" class="chip chip-btn" data-amount="1000">₹1,000</button>
              <button type="button" class="chip chip-btn" data-amount="5000">₹5,000</button>
              <button type="button" class="chip chip-btn" data-amount="<?php echo number_format((float) $goal['saved_amount'], 2, '.', ''); ?>">Withdraw all</button>
            </div>

            <div class="mb-3">
              <label>Note <span class="text-muted">(optional)</span></label>
              <input type="text" name="description" class="form-control" maxlength="200" placeholder="e.g. Bought the phone">
            </div>

            <button type="submit" name="withdraw" class="btn btn-success w-100">Confirm withdrawal</button>
            <p class="text-muted mt-3 mb-0" style="font-size: .78rem;">
              The amount returns to your available balance (currently ₹<?php echo $fmt($available); ?>).
              A partial withdrawal keeps the goal completed.
            </p>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-5">
      <div class="card h-100">
        <div class="card-body">
          <span class="badge-status done">✅ Completed</span>
          <div class="goal-amounts mt-3">
            <div><span class="ga-k">Saved</span><span class="ga-v">₹<?php echo $fmt($goal['saved_amount']); ?></span></div>
            <div class="text-end"><span class="ga-k">Target</span><span class="ga-v">₹<?php echo $fmt($goal['target_amount']); ?></span></div>
          </div>
          <div class="progress goal-progress" style="height: 8px;">
            <div class="progress-bar done" style="width: <?php echo round($pct, 1); ?>%;"></div>
          </div>
          <div class="goal-meta"><span><b><?php echo round($pct); ?>%</b> funded</span><span>unlocked</span></div>
          <div class="mini-ledger mt-3">
            <div><span>Available balance</span><b>₹<?php echo $fmt($available); ?></b></div>
            <div><span>Completed on</span><b><?php echo $goal['completed_at'] ? date('d M Y', strtotime($goal['completed_at'])) : '—'; ?></b></div>
          </div>
        </div>
      </div>
    </div>
  </div>
<?php } ?>

<div class="tabbar-spacer"></div>
</div>

<script>
document.querySelectorAll('.chip-btn').forEach(function (btn) {
  btn.addEventListener('click', function () {
    var input = document.getElementById('amountInput');
    if (!input) return;
    input.value = Number(btn.dataset.amount).toFixed(2);
    input.focus();
  });
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
