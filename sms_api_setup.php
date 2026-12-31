<?php
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();
$new_token = null;

if (isset($_POST['generate_token'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('api_gen_' . $user_id, 5, 3600);
    if (!$rate['allowed']) {
        $message = $rate['message'];
        $msgType = "danger";
    } else {
        $token = bin2hex(random_bytes(32));
        $device = Security::sanitizeString($_POST['device_name'] ?? 'Android Device');

        $stmt = $conn->prepare("INSERT INTO sms_api_tokens(user_id, api_token, device_name) VALUES(?, ?, ?)");
        $stmt->bind_param("iss", $user_id, $token, $device);
        $stmt->execute();
        $stmt->close();

        $new_token = $token;
    }
}

if (isset($_POST['revoke_token'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('revoke_token', 10, 60);
    if (!$rate['allowed']) {
        header("Location: sms_api_setup.php");
        exit();
    }

    $token_id = Security::validateInt($_POST['token_id'] ?? 0);
    if ($token_id) {
        $stmt = $conn->prepare("UPDATE sms_api_tokens SET is_active = 0 WHERE id = ? AND user_id = ?");
        $stmt->bind_param("ii", $token_id, $user_id);
        $stmt->execute();
        $stmt->close();
    }
    header("Location: sms_api_setup.php");
    exit();
}

$tokens = Security::fetchAll($conn, "SELECT * FROM sms_api_tokens WHERE user_id = ? ORDER BY created_at DESC", [$user_id], "i");
$server_url = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/ExpenseTracker';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SMS API Setup - Expense Tracker</title>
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
<a class="nav-link" href="sms_transactions.php">📱 SMS HISTORY</a>
<a class="nav-link" href="sms_api_setup.php" style="color: var(--green);">🔑 API KEY</a>
<a class="nav-link" href="edit_profile.php">👤 PROFILE</a>
<a class="nav-link" href="logout.php">LOGOUT</a>
</div>
</div>
</nav>

<div class="container mt-4 fade-in">

<h3 class="mb-4">🔑 SMS API Setup</h3>

<?php if (isset($message)) { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<div class="row">
<div class="col-md-7">

<div class="card mb-4" style="border-color: var(--green-dim);">
<div class="card-header">
<h5 class="mb-0">📱 Your Registered Mobile</h5>
</div>
<div class="card-body">
<?php $profile = Security::fetchOne($conn, "SELECT mobile_number FROM users WHERE id = ?", [$user_id], "i"); ?>
<?php if ($profile && $profile['mobile_number']) { ?>
<div style="background: var(--bg-primary); padding: 10px; border-radius: 4px; font-family: monospace; font-size: 1rem; color: var(--green); border: 1px solid var(--green-dim);">
📱 <?php echo htmlspecialchars($profile['mobile_number']); ?>
</div>
<small style="color: var(--text-secondary);">This number is used to match incoming SMS transactions to your account.</small>
<?php } else { ?>
<div class="alert alert-warning mb-0">
⚠️ No mobile number set. <a href="edit_profile.php" style="color: var(--green);">Add your mobile number</a> in your profile so the Android app can link SMS to your account.
</div>
<?php } ?>
</div>
</div>

<div class="card mb-4">
<div class="card-header">
<h5 class="mb-0">📱 Generate API Token</h5>
</div>
<div class="card-body">
<form method="POST">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label>Device Name</label>
<input type="text" name="device_name" class="form-control" placeholder="e.g. My Samsung Phone" value="Android Device" maxlength="100">
</div>
<button type="submit" name="generate_token" class="btn btn-success w-100">🔑 GENERATE NEW TOKEN</button>
</form>

<?php if ($new_token) { ?>
<div class="alert alert-success mt-3">
<strong>Token Generated!</strong><br>
<small>Copy this token and paste it in the Android app:</small>
<div class="mt-2" style="background: var(--bg-primary); padding: 10px; border-radius: 4px; font-family: monospace; font-size: 0.8rem; color: var(--green); word-break: break-all; border: 1px solid var(--green-dim);">
<?php echo htmlspecialchars($new_token); ?>
</div>
</div>
<?php } ?>

<?php if (!empty($tokens)) { ?>
<h6 class="mt-4 mb-3" style="color: var(--text-secondary);">Active Tokens</h6>
<?php foreach ($tokens as $t) { ?>
<div class="d-flex justify-content-between align-items-center mb-2" style="background: var(--bg-secondary); padding: 10px; border-radius: 4px; border: 1px solid <?php echo $t['is_active'] ? 'var(--border-color)' : '#ff4444'; ?>;">
<div>
<div style="font-family: monospace; font-size: 0.75rem; color: <?php echo $t['is_active'] ? 'var(--green)' : '#ff4444'; ?>;">
<?php echo htmlspecialchars(substr($t['api_token'], 0, 16)); ?>...
</div>
<div style="font-size: 0.75rem; color: var(--text-secondary);">
<?php echo htmlspecialchars($t['device_name']); ?> | Last: <?php echo $t['last_used'] ? date('M d, H:i', strtotime($t['last_used'])) : 'Never'; ?>
</div>
</div>
<?php if ($t['is_active']) { ?>
<form method="POST" onsubmit="return confirm('Revoke this token?');">
<?php echo Security::csrfField(); ?>
<input type="hidden" name="token_id" value="<?php echo intval($t['id']); ?>">
<button type="submit" name="revoke_token" class="btn btn-sm" style="border: 1px solid #ff4444; color: #ff4444; background: transparent;">REVOKE</button>
</form>
<?php } else { ?>
<span class="badge" style="background: rgba(255,68,68,0.2); color: #ff4444;">REVOKED</span>
<?php } ?>
</div>
<?php } ?>
<?php } ?>
</div>
</div>
</div>

<div class="col-md-5">
<div class="card mb-4">
<div class="card-header">
<h5 class="mb-0">📖 Setup Instructions</h5>
</div>
<div class="card-body">
<h6 style="color: var(--green);">1. Server URL</h6>
<div class="mb-3" style="background: var(--bg-primary); padding: 10px; border-radius: 4px; font-family: monospace; font-size: 0.85rem; color: var(--green); border: 1px solid var(--green-dim);">
<?php echo htmlspecialchars($server_url); ?>
</div>

<h6 style="color: var(--green);">2. Generate Token</h6>
<p style="color: var(--text-secondary); font-size: 0.85rem;">Click "Generate New Token" above. Copy the token.</p>

<h6 style="color: var(--green);">3. Install Android App</h6>
<p style="color: var(--text-secondary); font-size: 0.85rem;">Install the ExpenseTracker SMS app on your phone. Files are in the <code>android/</code> folder.</p>

<h6 style="color: var(--green);">4. Configure App</h6>
<p style="color: var(--text-secondary); font-size: 0.85rem;">Paste the Server URL and API Token in the app. Tap "Save Config" then "Test Connection".</p>

<h6 style="color: var(--green);">5. Done!</h6>
<p style="color: var(--text-secondary); font-size: 0.85rem;">The app will now auto-detect bank SMS and send them to the server for processing. High-confidence transactions are auto-added. Low-confidence ones go to Pending for manual review.</p>
</div>
</div>

<div class="card mb-4">
<div class="card-header">
<h5 class="mb-0">🏦 Supported Banks</h5>
</div>
<div class="card-body">
<p style="color: var(--text-secondary); font-size: 0.85rem;">
✅ State Bank of India<br>
✅ HDFC Bank<br>
✅ ICICI Bank<br>
✅ Axis Bank<br>
✅ Kotak Mahindra Bank<br>
✅ Bank of Baroda<br>
✅ Punjab National Bank<br>
✅ IDBI Bank<br>
✅ Canara Bank<br>
<span style="color: var(--green);">+ More can be added easily</span>
</p>
</div>
</div>
</div>
</div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>