<?php
/**
 * Shared navigation partial: desktop sidebar + mobile chip rail + bottom tab bar.
 *
 * Usage:
 *   $active = 'dashboard';                 // key of the current page
 *   $compact = true;                       // optional: hide the secondary links
 *   include 'includes/nav.php';
 *
 * Active keys: dashboard, add_expense, add_income, view_expense, categories,
 *              budget, reports, shared, sms_pending, sms_transactions,
 *              sms_api, settings, profile
 */
if (!defined('SECURITY_INCLUDED')) { die('Direct access not allowed.'); }
$active = isset($active) ? $active : '';
$compact = !empty($compact);

/** @return string class string for a nav link */
$nc = function ($key) use ($active) {
    return $key === $active ? ' style="color: var(--green);"' : '';
};
?>
<nav class="navbar navbar-expand-lg navbar-dark has-tabs">
<div class="container">
<a class="navbar-brand" href="dashboard.php">
    <img src="assets/images/logo.svg" alt="Logo">
    <span>Expense<br>Tracker</span>
</a>

<div class="navbar-nav ms-auto">
    <a class="nav-link" href="dashboard.php"<?php echo $nc('dashboard'); ?>>🏠 Dashboard</a>
    <a class="nav-link" href="add_expense.php"<?php echo $nc('add_expense'); ?>>💸 Add Expense</a>
    <a class="nav-link" href="add_income.php"<?php echo $nc('add_income'); ?>>💰 Add Income</a>
    <a class="nav-link" href="view_expense.php"<?php echo $nc('view_expense'); ?>>📒 History</a>
    <a class="nav-link" href="categories.php"<?php echo $nc('categories'); ?>>🏷️ Categories</a>
    <a class="nav-link" href="budget.php"<?php echo $nc('budget'); ?>>🎯 Budget</a>
    <a class="nav-link" href="piggy_bank.php"<?php echo $nc('piggy'); ?>>🐷 Piggy Bank</a>
    <a class="nav-link" href="bank_accounts.php"<?php echo $nc('bank_accounts'); ?>>🏦 Bank Accounts</a>
    <a class="nav-link" href="reports.php"<?php echo $nc('reports'); ?>>📊 Reports</a>

    <?php if (!$compact) { ?>
    <a class="nav-link" href="shared_budgets.php"<?php echo $nc('shared'); ?>>👥 Shared</a>
    <a class="nav-link" href="sms_pending.php"<?php echo $nc('sms_pending'); ?>>⏳ SMS Pending</a>
    <a class="nav-link" href="sms_transactions.php"<?php echo $nc('sms_transactions'); ?>>📱 SMS History</a>
    <a class="nav-link" href="sms_api_setup.php"<?php echo $nc('sms_api'); ?>>🔑 API Key</a>
    <?php } ?>

    <a class="nav-link" href="edit_profile.php"<?php echo $nc('profile'); ?>>👤 Profile</a>
    <a class="nav-link" href="settings.php"<?php echo $nc('settings'); ?>>⚙️ Settings</a>
    <a class="nav-link" href="logout.php">🚪 Logout</a>
</div>
</div>
</nav>

<nav class="tabbar" aria-label="Primary">
  <div class="tabbar-inner">
    <a class="tab-item<?php echo $active === 'dashboard' ? ' active' : ''; ?>" href="dashboard.php">
      <span class="ti">🏠</span><span>Home</span>
    </a>
    <a class="tab-item<?php echo $active === 'view_expense' ? ' active' : ''; ?>" href="view_expense.php">
      <span class="ti">📒</span><span>History</span>
    </a>
    <a class="tab-item fab<?php echo ($active === 'add_expense' || $active === 'add_income') ? ' active' : ''; ?>" href="add_expense.php" aria-label="Add transaction">
      <span class="ti">＋</span>
    </a>
    <a class="tab-item<?php echo $active === 'piggy' ? ' active' : ''; ?>" href="piggy_bank.php">
      <span class="ti">🐷</span><span>Savings</span>
    </a>
    <a class="tab-item<?php echo $active === 'budget' ? ' active' : ''; ?>" href="budget.php">
      <span class="ti">🎯</span><span>Budget</span>
    </a>
    <a class="tab-item<?php echo $active === 'profile' ? ' active' : ''; ?>" href="edit_profile.php">
      <span class="ti">👤</span><span>Profile</span>
    </a>
  </div>
</nav>
