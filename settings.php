<?php
/**
 * Settings — account summary and entry points to every configuration area.
 */
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();
$user = Security::fetchOne($conn, "SELECT name, email, mobile_number, created_at FROM users WHERE id = ?", [$user_id], "i");
$settings = Security::fetchOne($conn, "SELECT monthly_budget FROM user_settings WHERE user_id = ?", [$user_id], "i");
$budget = $settings ? (float) $settings['monthly_budget'] : 0.0;

$month = date('Y-m');
$spent = Security::fetchOne($conn,
    "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ? AND expense_date LIKE ?",
    [$user_id, $month . '%'], "is");

$token_count = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM sms_api_tokens WHERE user_id = ? AND is_active = 1", [$user_id], "i");
$sms_total = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM sms_transactions WHERE user_id = ?", [$user_id], "i");

$masked_email = preg_replace('/^(.).*(@.*)$/', '$1•••$2', (string) $user['email']);
$fmt = function ($v) { return number_format((float) $v, 2); };

$links = [
    ['👤', 'Profile & password', 'Name, email, mobile and password', 'edit_profile.php'],
    ['🏦', 'Bank accounts', 'Manual bank accounts, balances and ledger', 'bank_accounts.php'],
    ['🐷', 'Piggy Bank', 'Locked savings goals and auto-save', 'piggy_bank.php'],
    ['🎯', 'Budget', 'Monthly limit and spending pace', 'budget.php'],
    ['🏷️', 'Categories', 'Where your money goes', 'categories.php'],
    ['📊', 'Reports', 'Monthly and yearly summaries', 'reports.php'],
    ['👥', 'Shared budgets', 'Split expenses with other people', 'shared_budgets.php'],
    ['🔑', 'SMS API key', 'Connect the Android SMS forwarder', 'sms_api_setup.php'],
    ['⏳', 'SMS pending', 'Review auto-detected bank messages', 'sms_pending.php'],
    ['📱', 'SMS history', 'Everything captured from bank SMS', 'sms_transactions.php'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Settings - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'settings'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Preferences</div>
    <h3>Settings</h3>
    <div class="sub">Your account, your budget and the integrations that feed the app.</div>
  </div>
  <a href="logout.php" class="btn btn-secondary btn-sm">Log out</a>
</div>

<div class="balance-hero mb-3">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
    <div>
      <div class="bh-label">Signed in as</div>
      <div class="bh-amount" style="font-size: clamp(1.4rem, 4vw, 1.9rem);"><?php echo htmlspecialchars($user['name']); ?></div>
      <div class="bh-split">
        <div><div class="k">Email</div><div class="v" style="font-size: .95rem;"><?php echo htmlspecialchars($masked_email); ?></div></div>
        <div><div class="k">Mobile</div><div class="v" style="font-size: .95rem;"><?php echo $user['mobile_number'] ? htmlspecialchars($user['mobile_number']) : 'Not set'; ?></div></div>
        <div><div class="k">Member since</div><div class="v" style="font-size: .95rem;"><?php echo date('M Y', strtotime($user['created_at'])); ?></div></div>
      </div>
    </div>
    <a href="edit_profile.php" class="chip">Edit profile →</a>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Monthly budget</h6>
      <div class="stat-value">₹<?php echo $fmt($budget); ?></div>
      <div class="stat-sub"><?php echo $budget > 0 ? round(($spent['t'] / $budget) * 100) . '% used' : 'not set'; ?></div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Spent this month</h6>
      <div class="stat-value neg">₹<?php echo $fmt($spent['t']); ?></div>
      <div class="stat-sub"><?php echo date('F Y'); ?></div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Active SMS tokens</h6>
      <div class="stat-value"><?php echo (int) $token_count['c']; ?></div>
      <div class="stat-sub"><?php echo (int) $sms_total['c']; ?> messages captured</div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card"><h6>Session</h6>
      <div class="stat-value" style="font-size: 1.05rem;">Secure</div>
      <div class="stat-sub">cookie-only, CSRF protected</div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header"><h5 class="mb-0">Manage</h5></div>
  <div class="card-body p-0 px-3">
    <div class="txn-list">
      <?php foreach ($links as $l) { ?>
      <a class="txn" href="<?php echo $l[3]; ?>">
        <div class="txn-ico"><?php echo $l[0]; ?></div>
        <div class="txn-main">
          <div class="txn-title"><?php echo htmlspecialchars($l[1]); ?></div>
          <div class="txn-sub"><?php echo htmlspecialchars($l[2]); ?></div>
        </div>
        <div class="txn-amt" style="color: var(--text-tertiary);">→</div>
      </a>
      <?php } ?>
    </div>
  </div>
</div>

<p class="text-muted mt-3 mb-0" style="font-size: .78rem;">
  Expense Tracker · PHP <?php echo PHP_VERSION; ?> · data stored in MySQL
</p>

<div class="tabbar-spacer"></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
