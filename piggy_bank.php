<?php
/**
 * Piggy Bank — savings dashboard.
 * Goal cards, search/filter/sort, aggregate stats and auto-save preferences.
 */
include("config/database.php");
require_once __DIR__ . '/config/savings.php';

Security::requireAuth();
$user_id = Security::getUserId();
$user_name = Security::getUserName();

$message = '';
$msgType = 'success';

// ── Auto-save preferences (configuration only: no money moves automatically) ──
if (isset($_POST['save_autosave'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('savings_autosave', 15, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
        $msgType = 'danger';
    } else {
        $enabled = !empty($_POST['auto_save_enabled']);
        $amount = Security::validateAmount($_POST['auto_save_amount'] ?? 0);
        $frequency = $_POST['auto_save_frequency'] ?? 'monthly';

        if ($enabled && $amount === false) {
            $message = 'Enter a valid auto-save amount greater than zero.';
            $msgType = 'danger';
        } elseif (!in_array($frequency, ['daily', 'weekly', 'monthly', 'custom'], true)) {
            $message = 'Choose a valid auto-save frequency.';
            $msgType = 'danger';
        } elseif (Savings::saveSettings($conn, $user_id, $enabled, $enabled ? $amount : 0, $frequency)) {
            header("Location: piggy_bank.php?saved_settings=1");
            exit();
        } else {
            $message = 'Could not save your auto-save preference. Please try again.';
            $msgType = 'danger';
        }
    }
}

if (isset($_GET['saved_settings'])) {
    $message = 'Auto-save preference saved.';
}

$q = trim((string) ($_GET['q'] ?? ''));
if (strlen($q) > 60) $q = substr($q, 0, 60);
$status = $_GET['status'] ?? 'all';
if (!in_array($status, ['all', 'active', 'completed'], true)) $status = 'all';
$sort = $_GET['sort'] ?? 'newest';
if (!in_array($sort, ['newest', 'oldest', 'progress', 'remaining', 'target', 'date', 'name'], true)) $sort = 'newest';

$summary = Savings::summary($conn, $user_id);
$available = Savings::availableBalance($conn, $user_id);
$goals = Savings::goals($conn, $user_id, $q, $status, $sort);
$settings = Savings::settings($conn, $user_id);

$fmt = function ($v) { return Savings::money($v); };
$icons = Savings::icons();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Piggy Bank - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'piggy'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Locked savings</div>
    <h1>Piggy Bank</h1>
    <div class="sub">Save towards a goal. Money stays locked until you reach 100%.</div>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <a href="savings_history.php" class="btn btn-secondary">History</a>
    <a href="create_goal.php" class="btn btn-success">+ New goal</a>
  </div>
</div>

<?php if ($message !== '') { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<div class="balance-hero piggy-hero mb-3">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
    <div>
      <div class="bh-label">Total saved in piggy banks</div>
      <div class="bh-amount">₹<?php echo $fmt($summary['total_saved']); ?></div>
      <div class="bh-split">
        <div><div class="k">Available balance</div><div class="v">₹<?php echo $fmt($available); ?></div></div>
        <div><div class="k">Locked now</div><div class="v out">₹<?php echo $fmt($summary['locked']); ?></div></div>
        <div><div class="k">Free to move</div><div class="v in">₹<?php echo $fmt($summary['completed'] > 0 ? $summary['total_saved'] - $summary['locked'] : 0); ?></div></div>
      </div>
    </div>
    <div class="piggy-meter" style="--pct: <?php echo round($summary['progress'], 1); ?>;">
      <div class="piggy-meter-ring"><span><?php echo round($summary['progress']); ?>%</span></div>
      <div class="piggy-meter-label">Overall progress<br><b>₹<?php echo $fmt($summary['total_saved']); ?></b> of ₹<?php echo $fmt($summary['target_total']); ?></div>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-6 col-lg-2">
    <div class="stat-card"><h6>Total savings</h6>
      <div class="stat-value pos">₹<?php echo $fmt($summary['total_saved']); ?></div>
      <div class="stat-sub"><?php echo (int) $summary['goals']; ?> goals</div>
    </div>
  </div>
  <div class="col-6 col-lg-2">
    <div class="stat-card"><h6>Active goals</h6>
      <div class="stat-value"><?php echo (int) $summary['active']; ?></div>
      <div class="stat-sub">in progress</div>
    </div>
  </div>
  <div class="col-6 col-lg-2">
    <div class="stat-card"><h6>Completed</h6>
      <div class="stat-value pos"><?php echo (int) $summary['completed']; ?></div>
      <div class="stat-sub">unlocked</div>
    </div>
  </div>
  <div class="col-6 col-lg-2">
    <div class="stat-card"><h6>Deposited</h6>
      <div class="stat-value" style="font-size: 1.25rem;">₹<?php echo $fmt($summary['deposited']); ?></div>
      <div class="stat-sub">all time</div>
    </div>
  </div>
  <div class="col-6 col-lg-2">
    <div class="stat-card"><h6>Withdrawn</h6>
      <div class="stat-value" style="font-size: 1.25rem;">₹<?php echo $fmt($summary['withdrawn']); ?></div>
      <div class="stat-sub">all time</div>
    </div>
  </div>
  <div class="col-6 col-lg-2">
    <div class="stat-card"><h6>Locked savings</h6>
      <div class="stat-value neg" style="font-size: 1.25rem;">₹<?php echo $fmt($summary['locked']); ?></div>
      <div class="stat-sub">cannot withdraw</div>
    </div>
  </div>
</div>

<div class="card mb-4">
  <div class="card-body">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-12 col-md-4">
        <label>Search goals</label>
        <input type="text" name="q" class="form-control" maxlength="60" placeholder="Name, note or category"
               value="<?php echo htmlspecialchars($q); ?>">
      </div>
      <div class="col-6 col-md-3">
        <label>Status</label>
        <select name="status" class="form-control">
          <option value="all"<?php echo $status === 'all' ? ' selected' : ''; ?>>All goals</option>
          <option value="active"<?php echo $status === 'active' ? ' selected' : ''; ?>>Locked / active</option>
          <option value="completed"<?php echo $status === 'completed' ? ' selected' : ''; ?>>Completed</option>
        </select>
      </div>
      <div class="col-6 col-md-3">
        <label>Sort by</label>
        <select name="sort" class="form-control">
          <option value="newest"<?php echo $sort === 'newest' ? ' selected' : ''; ?>>Newest first</option>
          <option value="oldest"<?php echo $sort === 'oldest' ? ' selected' : ''; ?>>Oldest first</option>
          <option value="progress"<?php echo $sort === 'progress' ? ' selected' : ''; ?>>Closest to goal</option>
          <option value="remaining"<?php echo $sort === 'remaining' ? ' selected' : ''; ?>>Smallest gap</option>
          <option value="target"<?php echo $sort === 'target' ? ' selected' : ''; ?>>Largest target</option>
          <option value="date"<?php echo $sort === 'date' ? ' selected' : ''; ?>>Target date</option>
          <option value="name"<?php echo $sort === 'name' ? ' selected' : ''; ?>>Name A–Z</option>
        </select>
      </div>
      <div class="col-12 col-md-2 d-flex gap-2">
        <button type="submit" class="btn btn-success w-100">Apply</button>
        <a href="piggy_bank.php" class="btn btn-secondary">Reset</a>
      </div>
    </form>
  </div>
</div>

<?php if (empty($goals)) { ?>
  <div class="card">
    <div class="card-body empty-state py-5">
      <div class="icon">🐷</div>
      <?php if ($q !== '' || $status !== 'all') { ?>
        <h5>No goals match those filters</h5>
        <p class="text-muted">Try a different search or <a href="piggy_bank.php">reset the filters</a>.</p>
      <?php } else { ?>
        <h5>Your piggy bank is empty</h5>
        <p class="text-muted">Create your first savings goal and start setting money aside.</p>
        <a href="create_goal.php" class="btn btn-success mt-2">Create a goal</a>
      <?php } ?>
    </div>
  </div>
<?php } else { ?>
<div class="row g-3">
  <?php foreach ($goals as $g) {
      $pct = Savings::percent($g['saved_amount'], $g['target_amount']);
      $remaining = max(0, (float) $g['target_amount'] - (float) $g['saved_amount']);
      $done = $g['status'] === 'completed';
      $days_left = $g['target_date'] ? (int) floor((strtotime($g['target_date']) - strtotime(date('Y-m-d'))) / 86400) : null;
  ?>
  <div class="col-md-6 col-xl-4">
    <div class="goal-card<?php echo $done ? ' done' : ''; ?>">
      <div class="goal-top">
        <div class="goal-ico"><?php echo Savings::iconEmoji($g['icon']); ?></div>
        <div class="goal-title">
          <div class="gt-name"><?php echo htmlspecialchars($g['goal_name']); ?></div>
          <div class="gt-cat"><?php echo htmlspecialchars($g['category']); ?></div>
        </div>
        <?php if ($done) { ?>
          <span class="badge-status done">✅ Completed</span>
        <?php } else { ?>
          <span class="badge-status locked">🔒 Locked</span>
        <?php } ?>
      </div>

      <div class="goal-amounts">
        <div><span class="ga-k">Saved</span><span class="ga-v">₹<?php echo $fmt($g['saved_amount']); ?></span></div>
        <div class="text-end"><span class="ga-k">Target</span><span class="ga-v">₹<?php echo $fmt($g['target_amount']); ?></span></div>
      </div>

      <div class="progress goal-progress" style="height: 8px;">
        <div class="progress-bar<?php echo $done ? ' done' : ''; ?>" style="width: <?php echo round($pct, 1); ?>%;"></div>
      </div>
      <div class="goal-meta">
        <span><b><?php echo round($pct); ?>%</b> funded</span>
        <span><?php echo $done ? 'Ready to withdraw' : '₹' . $fmt($remaining) . ' to go'; ?></span>
      </div>

      <div class="goal-foot">
        <span class="goal-date">
          <?php if ($g['target_date']) { ?>
            🎯 <?php echo date('d M Y', strtotime($g['target_date'])); ?>
            <?php if (!$done && $days_left !== null) { ?>
              · <?php echo $days_left >= 0 ? $days_left . ' days left' : abs($days_left) . ' days past'; ?>
            <?php } ?>
          <?php } else { ?>No target date<?php } ?>
        </span>
        <div class="d-flex gap-2">
          <?php if ($done) { ?>
            <a href="withdraw_savings.php?id=<?php echo (int) $g['id']; ?>" class="btn btn-success btn-sm">Withdraw</a>
          <?php } else { ?>
            <a href="add_savings.php?id=<?php echo (int) $g['id']; ?>" class="btn btn-success btn-sm">Add money</a>
          <?php } ?>
          <a href="goal_details.php?id=<?php echo (int) $g['id']; ?>" class="btn btn-secondary btn-sm">Details</a>
        </div>
      </div>
    </div>
  </div>
  <?php } ?>
</div>
<?php } ?>

<div class="card mt-4">
  <div class="card-header d-flex justify-content-between align-items-center">
    <h5 class="mb-0">Auto savings</h5>
    <?php if (!empty($settings['auto_save_enabled'])) { ?>
      <span class="badge-status done">Enabled</span>
    <?php } else { ?>
      <span class="badge-status locked">Disabled</span>
    <?php } ?>
  </div>
  <div class="card-body">
    <form method="POST" class="row g-3 align-items-end">
      <?php echo Security::csrfField(); ?>
      <div class="col-12 col-md-3">
        <label>Status</label>
        <select name="auto_save_enabled" class="form-control">
          <option value="1"<?php echo !empty($settings['auto_save_enabled']) ? ' selected' : ''; ?>>Enabled</option>
          <option value="0"<?php echo empty($settings['auto_save_enabled']) ? ' selected' : ''; ?>>Disabled</option>
        </select>
      </div>
      <div class="col-6 col-md-3">
        <label>Amount per run (₹)</label>
        <input type="number" name="auto_save_amount" class="form-control" step="0.01" min="0" max="99999999.99"
               value="<?php echo htmlspecialchars((string) $settings['auto_save_amount']); ?>">
      </div>
      <div class="col-6 col-md-3">
        <label>Frequency</label>
        <select name="auto_save_frequency" class="form-control">
          <?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'custom' => 'Custom'] as $key => $label) { ?>
          <option value="<?php echo $key; ?>"<?php echo $settings['auto_save_frequency'] === $key ? ' selected' : ''; ?>><?php echo $label; ?></option>
          <?php } ?>
        </select>
      </div>
      <div class="col-12 col-md-3">
        <button type="submit" name="save_autosave" class="btn btn-success w-100">Save preference</button>
      </div>
    </form>
    <p class="text-muted mb-0 mt-3" style="font-size: .8rem;">
      Auto savings is a reminder schedule only — no bank transfer or automatic deduction happens without a payment
      integration. <?php if (!empty($settings['auto_save_enabled'])) { ?>
        Your next planned reminder is <b><?php echo Savings::nextRunLabel($settings['auto_save_frequency']); ?></b>
        for ₹<?php echo $fmt($settings['auto_save_amount']); ?>.
      <?php } ?>
    </p>
  </div>
</div>

<div class="tabbar-spacer"></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
