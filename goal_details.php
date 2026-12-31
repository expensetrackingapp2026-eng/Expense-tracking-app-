<?php
/**
 * One savings goal: progress, lock state, ledger and edit/delete actions.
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

$message = '';
$msgType = 'success';

// ── Edit goal (target can never drop below what is already saved) ──
if (isset($_POST['update_goal'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('edit_goal', 20, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
        $msgType = 'danger';
    } else {
        $name = Security::sanitizeString($_POST['goal_name'] ?? '');
        $target = Security::validateAmount($_POST['target_amount'] ?? '');
        $category = Savings::validateCategory($_POST['category'] ?? '');
        $icon = Savings::validateIcon($_POST['icon'] ?? '');
        $date = Security::validateDate($_POST['target_date'] ?? '');
        $description = Security::sanitizeString($_POST['description'] ?? '');
        $saved = (float) $goal['saved_amount'];

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $message = 'Goal name must be between 2 and 100 characters.';
            $msgType = 'danger';
        } elseif ($target === false || $target < 1) {
            $message = 'Enter a target amount of at least ₹1.';
            $msgType = 'danger';
        } elseif ($target + Savings::EPS < $saved) {
            $message = 'The target cannot be lower than the ₹' . Savings::money($saved) . ' already saved.';
            $msgType = 'danger';
        } elseif (!$category || !$icon) {
            $message = 'Choose a valid category and icon.';
            $msgType = 'danger';
        } elseif (!$date) {
            $message = 'Enter a valid target date.';
            $msgType = 'danger';
        } elseif ($completed === false && $goal['status'] !== 'completed' && $date < date('Y-m-d')) {
            $message = 'The target date cannot be moved into the past.';
            $msgType = 'danger';
        } else {
            $completed = ($saved + Savings::EPS) >= $target;
            $ok = Security::execute($conn,
                "UPDATE savings_goals
                    SET goal_name = ?, description = ?, category = ?, icon = ?, target_amount = ?, target_date = ?,
                        status = ?, completed_at = ?
                  WHERE id = ? AND user_id = ?",
                [$name, $description, $category, $icon, $target, $date,
                 $completed ? 'completed' : 'active',
                 $completed ? ($goal['completed_at'] ?: date('Y-m-d H:i:s')) : null,
                 $goal['id'], $user_id],
                "ssssdsssii");

            if ($ok !== false) {
                header("Location: goal_details.php?id=" . (int) $goal['id'] . "&updated=1");
                exit();
            }
            $message = 'Could not update this goal. Please try again.';
            $msgType = 'danger';
        }
    }
    $goal = Savings::getGoal($conn, $user_id, $goal_id);
}

// ── Delete: only when no money is held (otherwise users could destroy savings) ──
if (isset($_POST['delete_goal'])) {
    Security::verifyCsrf();

    if ((float) $goal['saved_amount'] > Savings::EPS) {
        $message = 'Withdraw the remaining ₹' . Savings::money($goal['saved_amount']) . ' before deleting this goal.';
        $msgType = 'danger';
    } else {
        Security::execute($conn, "DELETE FROM savings_goals WHERE id = ? AND user_id = ?", [$goal['id'], $user_id], "ii");
        header("Location: piggy_bank.php?deleted=1");
        exit();
    }
}

if (isset($_GET['created']))  { $message = 'Goal created. Add your first deposit whenever you are ready.'; }
if (isset($_GET['updated']))  { $message = 'Goal updated.'; }
if (isset($_GET['deposited'])) { $message = 'Deposit added. Your balance has been updated.'; }
if (isset($_GET['completed'])) { $message = '🎉 Goal complete! Withdrawals are now unlocked.'; }
if (isset($_GET['withdrawn'])) { $message = 'Withdrawal completed. The money is back in your available balance.'; }

if ($message === '' && isset($_GET['deleted'])) $message = '';

$pct = Savings::percent($goal['saved_amount'], $goal['target_amount']);
$remaining = max(0, (float) $goal['target_amount'] - (float) $goal['saved_amount']);
$completed = $goal['status'] === 'completed';
$available = Savings::availableBalance($conn, $user_id);
$txns = Savings::transactions($conn, $user_id, ['goal_id' => (int) $goal['id']], 50);
$icons = Savings::icons();
$days_left = $goal['target_date'] ? (int) floor((strtotime($goal['target_date']) - strtotime(date('Y-m-d'))) / 86400) : null;
$fmt = function ($v) { return Savings::money($v); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($goal['goal_name']); ?> - Piggy Bank</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'piggy'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow"><?php echo htmlspecialchars($goal['category']); ?> · <?php echo $completed ? 'Completed' : 'Locked savings'; ?></div>
    <h1><?php echo Savings::iconEmoji($goal['icon']); ?> <?php echo htmlspecialchars($goal['goal_name']); ?></h1>
    <div class="sub"><?php echo $goal['description'] !== null && $goal['description'] !== '' ? htmlspecialchars($goal['description']) : 'No note added.'; ?></div>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <a href="piggy_bank.php" class="btn btn-secondary">← All goals</a>
    <?php if ($completed) { ?>
      <a href="withdraw_savings.php?id=<?php echo (int) $goal['id']; ?>" class="btn btn-success">Withdraw</a>
    <?php } else { ?>
      <a href="add_savings.php?id=<?php echo (int) $goal['id']; ?>" class="btn btn-success">Add money</a>
    <?php } ?>
  </div>
</div>

<?php if ($message !== '') { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<div class="row g-3 mb-3">
  <div class="col-lg-8">
    <div class="goal-detail-hero<?php echo $completed ? ' done' : ''; ?>">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
        <div>
          <span class="badge-status <?php echo $completed ? 'done' : 'locked'; ?>">
            <?php echo $completed ? '✅ Completed' : '🔒 Locked'; ?>
          </span>
          <div class="gdh-amount">₹<?php echo $fmt($goal['saved_amount']); ?></div>
          <div class="gdh-of">of ₹<?php echo $fmt($goal['target_amount']); ?> target</div>
        </div>
        <div class="text-end">
          <div class="gdh-pct"><?php echo round($pct); ?>%</div>
          <div class="gdh-of"><?php echo $completed ? 'unlocked' : '₹' . $fmt($remaining) . ' to unlock'; ?></div>
        </div>
      </div>

      <div class="progress goal-progress mt-3" style="height: 10px;">
        <div class="progress-bar<?php echo $completed ? ' done' : ''; ?>" style="width: <?php echo round($pct, 1); ?>%;"></div>
      </div>

      <div class="goal-detail-grid">
        <div><span>Target date</span><b><?php echo $goal['target_date'] ? date('d M Y', strtotime($goal['target_date'])) : '—'; ?></b>
          <?php if (!$completed && $days_left !== null) { ?>
            <em><?php echo $days_left >= 0 ? $days_left . ' days left' : abs($days_left) . ' days past'; ?></em>
          <?php } ?>
        </div>
        <div><span>Remaining</span><b>₹<?php echo $fmt($remaining); ?></b><em><?php echo $completed ? 'fully funded' : 'still locked'; ?></em></div>
        <div><span>Deposits</span><b>₹<?php echo $fmt($txns ? array_sum(array_map(function ($t) { return $t['transaction_type'] === 'deposit' ? (float) $t['amount'] : 0; }, $txns)) : 0); ?></b><em>all time</em></div>
        <div><span>Withdrawn</span><b>₹<?php echo $fmt($txns ? array_sum(array_map(function ($t) { return $t['transaction_type'] === 'withdrawal' ? (float) $t['amount'] : 0; }, $txns)) : 0); ?></b><em>all time</em></div>
      </div>

      <?php if ($completed) { ?>
      <p class="gdh-note">🎉 Congratulations — this goal is complete. You can withdraw any amount up to
        ₹<?php echo $fmt($goal['saved_amount']); ?>.</p>
      <?php } else { ?>
      <p class="gdh-note">🔒 Withdrawals stay blocked until you save ₹<?php echo $fmt($remaining); ?> more.</p>
      <?php } ?>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card h-100">
      <div class="card-header"><h5 class="mb-0">Quick actions</h5></div>
      <div class="card-body d-grid gap-2">
        <?php if ($completed) { ?>
          <a href="withdraw_savings.php?id=<?php echo (int) $goal['id']; ?>" class="btn btn-success">Withdraw money</a>
        <?php } else { ?>
          <a href="add_savings.php?id=<?php echo (int) $goal['id']; ?>" class="btn btn-success">Add money</a>
          <button class="btn btn-secondary" disabled title="Locked until the goal is complete">🔒 Withdraw (locked)</button>
        <?php } ?>
        <a href="savings_history.php?goal_id=<?php echo (int) $goal['id']; ?>" class="btn btn-secondary">Full history</a>
        <div class="mini-ledger mt-2">
          <div><span>Available balance</span><b>₹<?php echo $fmt($available); ?></b></div>
          <div><span>Locked in this goal</span><b>₹<?php echo $fmt($goal['saved_amount']); ?></b></div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Goal activity</h5>
        <a class="chip" href="savings_history.php?goal_id=<?php echo (int) $goal['id']; ?>">View all</a>
      </div>
      <div class="card-body p-0 px-3">
        <?php if (empty($txns)) { ?>
          <div class="empty-state py-4"><div class="icon">🧾</div><p class="mb-0">No deposits yet.</p></div>
        <?php } else { ?>
          <div class="txn-list">
            <?php foreach ($txns as $t) { ?>
            <div class="txn">
              <div class="txn-ico <?php echo $t['transaction_type'] === 'deposit' ? 'expense' : 'income'; ?>">
                <?php echo $t['transaction_type'] === 'deposit' ? '↓' : '↑'; ?>
              </div>
              <div class="txn-main">
                <div class="txn-title"><?php echo $t['transaction_type'] === 'deposit' ? 'Deposit' : 'Withdrawal'; ?></div>
                <div class="txn-sub">#<?php echo str_pad((string) $t['id'], 6, '0', STR_PAD_LEFT); ?> · <?php echo date('d M Y, h:i A', strtotime($t['transaction_date'])); ?></div>
              </div>
              <div class="txn-amt <?php echo $t['transaction_type'] === 'deposit' ? 'expense' : 'income'; ?>">
                <?php echo $t['transaction_type'] === 'deposit' ? '−' : '+'; ?>₹<?php echo $fmt($t['amount']); ?>
              </div>
            </div>
            <?php } ?>
          </div>
        <?php } ?>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card">
      <div class="card-header"><h5 class="mb-0">Edit goal</h5></div>
      <div class="card-body">
        <form method="POST" novalidate>
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="goal_id" value="<?php echo (int) $goal['id']; ?>">

          <div class="mb-3">
            <label>Goal name</label>
            <input type="text" name="goal_name" class="form-control" maxlength="100" required
                   value="<?php echo htmlspecialchars($goal['goal_name']); ?>">
          </div>
          <div class="row g-3">
            <div class="col-6 mb-3">
              <label>Target (₹)</label>
              <input type="number" name="target_amount" class="form-control" step="0.01"
                     min="<?php echo max(1, (float) $goal['saved_amount']); ?>" max="99999999.99" required
                     value="<?php echo htmlspecialchars((string) $goal['target_amount']); ?>">
            </div>
            <div class="col-6 mb-3">
              <label>Target date</label>
              <input type="date" name="target_date" class="form-control" required
                     value="<?php echo htmlspecialchars((string) $goal['target_date']); ?>">
            </div>
          </div>
          <div class="mb-3">
            <label>Category</label>
            <select name="category" class="form-control">
              <?php foreach (Savings::categories() as $cat) { ?>
              <option value="<?php echo htmlspecialchars($cat); ?>"<?php echo $goal['category'] === $cat ? ' selected' : ''; ?>><?php echo htmlspecialchars($cat); ?></option>
              <?php } ?>
            </select>
          </div>
          <div class="mb-3">
            <label>Note</label>
            <textarea name="description" class="form-control" rows="2" maxlength="500"><?php echo htmlspecialchars((string) $goal['description']); ?></textarea>
          </div>
          <div class="mb-3">
            <label>Icon</label>
            <div class="icon-picker small">
              <?php foreach ($icons as $key => $emoji) { ?>
              <label class="icon-choice">
                <input type="radio" name="icon" value="<?php echo htmlspecialchars($key); ?>"<?php echo $goal['icon'] === $key ? ' checked' : ''; ?>>
                <span class="ico"><?php echo $emoji; ?></span>
              </label>
              <?php } ?>
            </div>
          </div>

          <button type="submit" name="update_goal" class="btn btn-success">Save changes</button>
        </form>

        <hr style="border-color: var(--border-color);">
        <form method="POST" onsubmit="return confirm('Delete this goal? Its history will be removed.');">
          <?php echo Security::csrfField(); ?>
          <input type="hidden" name="goal_id" value="<?php echo (int) $goal['id']; ?>">
          <button type="submit" name="delete_goal" class="btn btn-danger btn-sm"
                  <?php echo (float) $goal['saved_amount'] > 0 ? 'disabled' : ''; ?>>Delete goal</button>
          <?php if ((float) $goal['saved_amount'] > 0) { ?>
          <p class="text-muted mt-2 mb-0" style="font-size: .76rem;">Withdraw all savings before deleting.</p>
          <?php } ?>
        </form>
      </div>
    </div>
  </div>
</div>

<div class="tabbar-spacer"></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
