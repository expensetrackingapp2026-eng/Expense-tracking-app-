<?php
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();

$allowed_statuses = ['pending', 'auto_verified', 'verified', 'rejected'];
$status_filter = $_GET['status'] ?? '';
if ($status_filter && !in_array($status_filter, $allowed_statuses)) {
    $status_filter = '';
}

$params = [$user_id];
$types = "i";
$where = "user_id = ?";
if ($status_filter) {
    $where .= " AND status = ?";
    $params[] = $status_filter;
    $types .= "s";
}

$result = Security::fetchAll($conn, "SELECT * FROM sms_transactions WHERE $where ORDER BY created_at DESC LIMIT 100", $params, $types);
$total = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM sms_transactions WHERE user_id = ?", [$user_id], "i");
$filtered_total = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM sms_transactions WHERE $where", $params, $types);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SMS Transactions - Expense Tracker</title>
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
<a class="nav-link" href="sms_pending.php">⏳ PENDING</a>
<a class="nav-link" href="sms_transactions.php" style="color: var(--green);">📱 SMS HISTORY</a>
<a class="nav-link" href="sms_api_setup.php">🔑 API KEY</a>
<a class="nav-link" href="edit_profile.php">👤 PROFILE</a>
<a class="nav-link" href="logout.php">LOGOUT</a>
</div>
</div>
</nav>

<div class="container mt-4 fade-in">

<h3 class="mb-3">📱 SMS Transaction History</h3>

<div class="d-flex gap-2 mb-4 flex-wrap">
<a href="sms_transactions.php" class="btn btn-sm <?php echo $status_filter == '' ? 'btn-success' : 'btn-secondary'; ?>">All (<?php echo $total['c']; ?>)</a>
<a href="sms_transactions.php?status=pending" class="btn btn-sm" style="<?php echo $status_filter == 'pending' ? 'background: rgba(255,200,0,0.2); border: 1px solid #ffc800; color: #ffc800;' : ''; ?>">⏳ Pending</a>
<a href="sms_transactions.php?status=auto_verified" class="btn btn-sm <?php echo $status_filter == 'auto_verified' ? 'btn-success' : 'btn-secondary'; ?>">✅ Auto-Verified</a>
<a href="sms_transactions.php?status=verified" class="btn btn-sm <?php echo $status_filter == 'verified' ? 'btn-success' : 'btn-secondary'; ?>">✔️ Verified</a>
<a href="sms_transactions.php?status=rejected" class="btn btn-sm" style="<?php echo $status_filter == 'rejected' ? 'background: rgba(255,68,68,0.2); border: 1px solid #ff4444; color: #ff4444;' : ''; ?>">❌ Rejected</a>
</div>

<div class="card">
<div class="card-body p-0">
<table class="table table-striped mb-0">
<thead>
<tr>
<th>#</th>
<th>Amount</th>
<th>Type</th>
<th>Bank</th>
<th>Merchant</th>
<th>Date</th>
<th>Confidence</th>
<th>Status</th>
</tr>
</thead>
<tbody>
<?php $i = 1; foreach ($result as $row) { ?>
<tr>
<td style="color: var(--text-secondary);"><?php echo $i++; ?></td>
<td class="rupee">₹<?php echo number_format($row['amount'], 2); ?></td>
<td>
<span style="color: <?php echo $row['transaction_type'] === 'income' ? 'var(--green)' : '#ff4444'; ?>; font-weight: 600;">
<?php echo strtoupper(htmlspecialchars($row['transaction_type'])); ?>
</span>
</td>
<td style="color: var(--text-secondary);"><?php echo htmlspecialchars($row['bank_name'] ?: '-'); ?></td>
<td><?php echo htmlspecialchars($row['merchant'] ?: '-'); ?></td>
<td style="font-size: 0.85rem;"><?php echo htmlspecialchars($row['transaction_date'] ?: date('Y-m-d H:i', strtotime($row['created_at']))); ?></td>
<td>
<span class="badge" style="background: <?php echo $row['confidence_score'] >= 80 ? 'rgba(0,255,65,0.2)' : ($row['confidence_score'] >= 60 ? 'rgba(255,200,0,0.2)' : 'rgba(255,68,68,0.2)'); ?>; color: <?php echo $row['confidence_score'] >= 80 ? 'var(--green)' : ($row['confidence_score'] >= 60 ? '#ffc800' : '#ff4444'); ?>; border: 1px solid <?php echo $row['confidence_score'] >= 80 ? 'var(--green-dim)' : ($row['confidence_score'] >= 60 ? '#ffc800' : '#ff4444'); ?>; font-family: 'Orbitron', sans-serif; font-size: 0.65rem;">
<?php echo intval($row['confidence_score']); ?>%
</span>
</td>
<td>
<?php
$status_styles = [
    'pending' => ['bg' => 'rgba(255,200,0,0.2)', 'color' => '#ffc800', 'border' => '#ffc800', 'label' => '⏳ PENDING'],
    'auto_verified' => ['bg' => 'rgba(0,255,65,0.2)', 'color' => 'var(--green)', 'border' => 'var(--green-dim)', 'label' => '🤖 AUTO'],
    'verified' => ['bg' => 'rgba(0,255,65,0.2)', 'color' => 'var(--green)', 'border' => 'var(--green-dim)', 'label' => '✅ VERIFIED'],
    'rejected' => ['bg' => 'rgba(255,68,68,0.2)', 'color' => '#ff4444', 'border' => '#ff4444', 'label' => '❌ REJECTED'],
];
$s = $status_styles[$row['status']] ?? $status_styles['pending'];
?>
<span class="badge" style="background: <?php echo $s['bg']; ?>; color: <?php echo $s['color']; ?>; border: 1px solid <?php echo $s['border']; ?>;">
<?php echo $s['label']; ?>
</span>
</td>
</tr>
<?php } ?>
<?php if ($filtered_total['c'] == 0) { ?>
<tr>
<td colspan="8" class="text-center py-4">
<div class="empty-state">
<div class="icon">📱</div>
<p>No SMS transactions found.</p>
<a href="sms_api_setup.php" class="btn btn-success mt-2">🔑 Setup API Key</a>
</div>
</td>
</tr>
<?php } ?>
</tbody>
</table>
</div>
</div>

<div class="mt-3 mb-4">
<a href="dashboard.php" class="btn btn-secondary">← Back to Dashboard</a>
<a href="sms_pending.php" class="btn btn-success">⏳ View Pending</a>
</div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>