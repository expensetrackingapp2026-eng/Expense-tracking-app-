<?php
include("config/database.php");
require_once "sms_engine/sms_engine.php";

Security::requireAuth();

$user_id = Security::getUserId();
$engine = new SMSEngine($conn, $user_id);

if (isset($_POST['verify'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('sms_verify', 30, 60);
    if (!$rate['allowed']) {
        header("Location: sms_pending.php");
        exit();
    }

    $id = Security::validateInt($_POST['id'] ?? 0);
    if (!$id) {
        header("Location: sms_pending.php");
        exit();
    }

    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['approve', 'reject'])) {
        header("Location: sms_pending.php");
        exit();
    }

    $engine->verifyTransaction($id, $action === 'approve');
    header("Location: sms_pending.php");
    exit();
}

$pending = $engine->getPendingTransactions();
$stats = $engine->getStats();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Pending Verification - Expense Tracker</title>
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
<a class="nav-link" href="sms_transactions.php">📱 SMS HISTORY</a>
<a class="nav-link" href="sms_api_setup.php">🔑 API KEY</a>
<a class="nav-link" href="edit_profile.php">👤 PROFILE</a>
<a class="nav-link" href="logout.php">LOGOUT</a>
</div>
</div>
</nav>

<div class="container mt-4 fade-in">

<h3 class="mb-3">⏳ Pending Verification</h3>

<div class="row mb-4">
<div class="col-md-2">
<div class="stat-card mb-3 text-center">
<div style="font-size: 1.5rem;">📱</div>
<h6 style="color: var(--text-secondary); font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px;">Total SMS</h6>
<h4 style="color: var(--green); font-family: 'Orbitron', sans-serif;"><?php echo $stats['total']; ?></h4>
</div>
</div>
<div class="col-md-2">
<div class="stat-card mb-3 text-center" style="border-color: #ffc800;">
<div style="font-size: 1.5rem;">⏳</div>
<h6 style="color: var(--text-secondary); font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px;">Pending</h6>
<h4 style="color: #ffc800; font-family: 'Orbitron', sans-serif;"><?php echo $stats['pending']; ?></h4>
</div>
</div>
<div class="col-md-2">
<div class="stat-card mb-3 text-center">
<div style="font-size: 1.5rem;">✅</div>
<h6 style="color: var(--text-secondary); font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px;">Auto-Verified</h6>
<h4 style="color: var(--green); font-family: 'Orbitron', sans-serif;"><?php echo $stats['auto_verified']; ?></h4>
</div>
</div>
<div class="col-md-2">
<div class="stat-card mb-3 text-center">
<div style="font-size: 1.5rem;">✔️</div>
<h6 style="color: var(--text-secondary); font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px;">Verified</h6>
<h4 style="color: var(--green); font-family: 'Orbitron', sans-serif;"><?php echo $stats['verified']; ?></h4>
</div>
</div>
<div class="col-md-2">
<div class="stat-card mb-3 text-center">
<div style="font-size: 1.5rem;">❌</div>
<h6 style="color: var(--text-secondary); font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1px;">Rejected</h6>
<h4 style="color: #ff4444; font-family: 'Orbitron', sans-serif;"><?php echo $stats['rejected']; ?></h4>
</div>
</div>
</div>

<?php if (empty($pending)) { ?>
<div class="card fade-in">
<div class="card-body text-center py-5">
<div class="empty-state">
<div class="icon">✅</div>
<h4 style="color: var(--green);">All Clear!</h4>
<p>No pending transactions to verify.</p>
<a href="sms_transactions.php" class="btn btn-success mt-3">📱 View SMS History</a>
</div>
</div>
</div>
<?php } else { ?>

<?php foreach ($pending as $txn) { ?>
<div class="card fade-in mb-3">
<div class="card-header d-flex justify-content-between align-items-center">
<div>
<span style="color: var(--green); font-family: 'Orbitron', sans-serif; font-size: 0.9rem;">
₹<?php echo number_format($txn['amount'], 2); ?>
</span>
<span class="badge ms-2" style="background: <?php echo $txn['transaction_type'] === 'income' ? 'rgba(0,255,65,0.2)' : 'rgba(255,68,68,0.2)'; ?>; color: <?php echo $txn['transaction_type'] === 'income' ? 'var(--green)' : '#ff4444'; ?>; border: 1px solid <?php echo $txn['transaction_type'] === 'income' ? 'var(--green-dim)' : '#ff4444'; ?>;">
<?php echo strtoupper(htmlspecialchars($txn['transaction_type'])); ?>
</span>
</div>
<div>
<span class="badge" style="background: var(--green-dark); color: var(--green); border: 1px solid var(--green-dim); font-family: 'Orbitron', sans-serif; font-size: 0.65rem;">
Confidence: <?php echo intval($txn['confidence_score']); ?>%
</span>
</div>
</div>
<div class="card-body">
<div class="row">
<div class="col-md-6">
<p style="color: var(--text-secondary); margin-bottom: 4px;"><strong>Bank:</strong> <?php echo htmlspecialchars($txn['bank_name'] ?: 'Unknown'); ?></p>
<p style="color: var(--text-secondary); margin-bottom: 4px;"><strong>Merchant:</strong> <?php echo htmlspecialchars($txn['merchant'] ?: 'N/A'); ?></p>
<p style="color: var(--text-secondary); margin-bottom: 4px;"><strong>TXN ID:</strong> <?php echo htmlspecialchars($txn['transaction_id'] ?: 'N/A'); ?></p>
<p style="color: var(--text-secondary); margin-bottom: 4px;"><strong>Date:</strong> <?php echo htmlspecialchars($txn['transaction_date'] ?: date('Y-m-d H:i:s')); ?></p>
<p style="color: var(--text-secondary); margin-bottom: 4px;"><strong>Sender:</strong> <?php echo htmlspecialchars($txn['sender_id']); ?></p>
<?php if ($txn['balance']) { ?>
<p style="color: var(--text-secondary); margin-bottom: 4px;"><strong>Balance:</strong> ₹<?php echo number_format($txn['balance'], 2); ?></p>
<?php } ?>
</div>
<div class="col-md-6">
<div style="background: var(--bg-secondary); border-radius: 4px; padding: 10px; font-size: 0.8rem; color: var(--text-secondary); max-height: 120px; overflow-y: auto;">
<strong style="color: var(--green);">SMS Content:</strong><br>
<?php echo nl2br(htmlspecialchars($txn['sms_body'])); ?>
</div>
</div>
</div>
</div>
<div class="card-footer d-flex gap-2" style="background: var(--bg-secondary); border-top: 1px solid var(--border-color);">
<form method="POST" style="display: inline;">
<?php echo Security::csrfField(); ?>
<input type="hidden" name="id" value="<?php echo intval($txn['id']); ?>">
<button type="submit" name="action" value="approve" class="btn btn-success" style="flex: 1;" onclick="return confirm('Approve this transaction? It will be added to your expenses.');">✅ APPROVE</button>
</form>
<form method="POST" style="display: inline;">
<?php echo Security::csrfField(); ?>
<input type="hidden" name="id" value="<?php echo intval($txn['id']); ?>">
<button type="submit" name="action" value="reject" class="btn" style="flex: 1; border: 2px solid #ff4444; color: #ff4444; background: transparent;" onclick="return confirm('Reject this transaction?');">❌ REJECT</button>
</form>
</div>
</div>
<?php } ?>

<?php } ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>