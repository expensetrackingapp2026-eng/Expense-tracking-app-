<?php
include("config/database.php");

Security::requireAuth();

$user_id = Security::getUserId();
$message = "";
$msgType = "danger";

$user = Security::fetchOne($conn, "SELECT * FROM users WHERE id = ?", [$user_id], "i");

if (isset($_POST['update_profile'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('update_profile', 10, 300);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {

    $name = Security::validateName($_POST['name'] ?? '');
    $email = Security::validateEmail($_POST['email'] ?? '');
    $mobile = preg_replace('/[^0-9+]/', '', trim($_POST['mobile_number'] ?? ''));

    if ($mobile && !preg_match('/^[+]?[0-9]{10,15}$/', $mobile)) {
        $mobile = '';
    }

    if (!$name) {
        $message = "Name must be 2-100 characters and contain only letters, spaces, dots, or hyphens.";
    } elseif (!$email) {
        $message = "Please enter a valid email address.";
    } else {
        $existing = Security::fetchOne($conn, "SELECT id FROM users WHERE email = ? AND id != ?", [$email, $user_id], "si");

        $mobileTaken = false;
        if ($mobile) {
            foreach (Security::findUsersByMobile($conn, $mobile) as $match) {
                if ((int) $match['id'] !== $user_id) { $mobileTaken = true; break; }
            }
        }

        if ($existing) {
            $message = "Email already taken by another account.";
        } elseif ($mobileTaken) {
            $message = "That mobile number is already used by another account.";
        } else {
            Security::execute($conn, "UPDATE users SET name = ?, email = ?, mobile_number = ? WHERE id = ?", [$name, $email, $mobile ?: null, $user_id], "sssi");
            $_SESSION['user_name'] = $name;
            $user = Security::fetchOne($conn, "SELECT * FROM users WHERE id = ?", [$user_id], "i");
            $message = "Profile updated successfully!";
            $msgType = "success";
        }
    }
    }
}

if (isset($_POST['change_password'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('password_change_' . $user_id, 5, 3600);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $current = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if (!Security::verifyPassword($current, $user['password'])) {
            $message = "Current password is incorrect.";
        } elseif ($new !== $confirm) {
            $message = "New passwords do not match.";
        } else {
            $pwCheck = Security::validatePassword($new);
            if (!$pwCheck['valid']) {
                $message = $pwCheck['error'];
            } else {
                $hashed = Security::hashPassword($new);
                Security::execute($conn, "UPDATE users SET password = ? WHERE id = ?", [$hashed, $user_id], "si");
                $message = "Password changed successfully!";
                $msgType = "success";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Profile - Expense Tracker</title>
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
<a class="nav-link" href="edit_profile.php" style="color: var(--green);">👤 PROFILE</a>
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
<h3>👤 EDIT PROFILE</h3>
</div>
<div class="card-body">
<form method="POST">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label>Full Name</label>
<input type="text" name="name" class="form-control" value="<?php echo htmlspecialchars($user['name']); ?>" required maxlength="100">
</div>
<div class="mb-3">
<label>Email Address</label>
<input type="email" name="email" class="form-control" value="<?php echo htmlspecialchars($user['email']); ?>" required maxlength="254">
</div>
<div class="mb-3">
<label>Mobile Number <small style="color: var(--text-secondary);">(for SMS tracking)</small></label>
<input type="tel" name="mobile_number" class="form-control" value="<?php echo htmlspecialchars($user['mobile_number'] ?? ''); ?>" placeholder="+91XXXXXXXXXX or 10-digit number" maxlength="15" pattern="[+]?[0-9]{10,15}">
<small style="color: var(--text-secondary);">Enter your phone number to enable SMS transaction tracking via the Android app.</small>
</div>
<div class="mb-3">
<label>Registered On</label>
<input type="text" class="form-control" value="<?php echo htmlspecialchars($user['created_at']); ?>" disabled>
</div>
<button type="submit" name="update_profile" class="btn btn-success">💾 SAVE CHANGES</button>
</form>
</div>
</div>

<div class="card fade-in mb-4">
<div class="card-header">
<h3>🔒 CHANGE PASSWORD</h3>
</div>
<div class="card-body">
<form method="POST">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label>Current Password</label>
<input type="password" name="current_password" class="form-control" placeholder="Enter current password" required>
</div>
<div class="mb-3">
<label>New Password</label>
<input type="password" name="new_password" class="form-control" placeholder="Min 8 chars, 1 uppercase, 1 lowercase, 1 number" required minlength="8" maxlength="128">
</div>
<div class="mb-3">
<label>Confirm New Password</label>
<input type="password" name="confirm_password" class="form-control" placeholder="Confirm new password" required minlength="8" maxlength="128">
</div>
<button type="submit" name="change_password" class="btn btn-primary">🔒 CHANGE PASSWORD</button>
</form>
</div>
</div>

<div class="mb-4">
<a href="dashboard.php" class="btn btn-secondary">← Back to Dashboard</a>
</div>

</div>
</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>