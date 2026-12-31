<?php
include("config/database.php");
include("mail_config.php");
require_once __DIR__ . '/config/auth_flow.php';

$message = "";
$msgType = "danger";

if (isset($_POST['register'])) {
    Security::verifyCsrf();

    $rateKey = 'register_' . strtolower(trim((string) ($_POST['email'] ?? '')));
    $rate = Security::checkRateLimit($rateKey, 3, 3600);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $name = Security::validateName($_POST['name'] ?? '');
        $email = Security::validateEmail($_POST['email'] ?? '');
        $mobile = Security::validateMobile($_POST['mobile_number'] ?? '');
        $password = $_POST['password'] ?? '';

        if (!$name) {
            $message = "Name must be 2-100 characters and contain only letters, spaces, dots, or hyphens.";
        } elseif (!$email) {
            $message = "Please enter a valid email address.";
        } else {
            $pwCheck = Security::validatePassword($password);
            if (!$pwCheck['valid']) {
                $message = $pwCheck['error'];
            } else {
                $existing = Security::fetchOne($conn, "SELECT id, name, email, email_verified FROM users WHERE email = ? LIMIT 1", [$email], "s");
                $mobileTaken = $mobile !== '' ? Security::findUsersByMobile($conn, $mobile) : [];

                if ($existing && (int) $existing['email_verified'] !== 1) {
                    // Account exists but was never verified: send a fresh activation OTP.
                    $sent = startOtpChallenge($conn, $existing, 'register');
                    if ($sent['ok']) {
                        Security::resetRateLimit($rateKey);
                        header("Location: verify_otp.php");
                        exit();
                    }
                    $message = $sent['error'];
                } elseif ($existing) {
                    $message = "Email already exists. Please use a different email or login.";
                } elseif ($mobileTaken) {
                    $message = "This mobile number is already registered. Log in with it or use a different number.";
                } else {
                    $hashed = Security::hashPassword($password);
                    // New accounts start unverified; the emailed OTP activates them.
                    $newId = Security::insert($conn,
                        "INSERT INTO users(name, email, password, mobile_number, email_verified, onboarding_completed, onboarding_step) VALUES(?, ?, ?, ?, 0, 0, 'profile')",
                        [$name, $email, $hashed, $mobile ?: null], "ssss");

                    if ($newId) {
                        Security::resetRateLimit($rateKey);
                        $sent = startOtpChallenge($conn, ['id' => (int) $newId, 'name' => $name, 'email' => $email], 'register');
                        if ($sent['ok']) {
                            header("Location: verify_otp.php");
                            exit();
                        }
                        $message = $sent['error'];
                    } else {
                        $message = "Registration failed. Please try again.";
                    }
                }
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
<title>Expense Tracker - Register</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<div class="money-particles">
    <div class="money-particle">$</div>
    <div class="money-particle">₹</div>
    <div class="money-particle">€</div>
    <div class="money-particle">£</div>
    <div class="money-particle">¥</div>
    <div class="money-particle">💰</div>
    <div class="money-particle">💵</div>
    <div class="money-particle">💸</div>
    <div class="money-particle">$</div>
    <div class="money-particle">₹</div>
    <div class="money-particle">🪙</div>
    <div class="money-particle">💰</div>
    <div class="money-particle">€</div>
    <div class="money-particle">💵</div>
    <div class="money-particle">¥</div>
</div>

<div class="container">
<div class="row justify-content-center mt-5">
<div class="col-md-5">
<div class="card fade-in">
<div class="card-header text-center">
<img src="assets/images/logo.svg" alt="Expense Tracker Logo" style="max-width: 140px; margin-bottom: 10px;">
<h3>EXPENSE TRACKER</h3>
<h5 style="color: var(--text-secondary); font-family: 'Rajdhani', sans-serif; letter-spacing: 3px; font-size: 0.9rem;">CREATE ACCOUNT</h5>
</div>
<div class="card-body">

<?php if ($message != "") { ?>
<div class="alert alert-<?php echo $msgType; ?>">
<?php echo htmlspecialchars($message); ?>
</div>
<?php } ?>

<form method="POST">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label>Full Name</label>
<input type="text" name="name" class="form-control" placeholder="Enter your name" required maxlength="100" pattern="[a-zA-Z\s.\-\"]{2,100}">
</div>
<div class="mb-3">
<label>Email Address</label>
<input type="email" name="email" class="form-control" placeholder="Enter your email" required maxlength="254">
</div>
<div class="mb-3">
<label>Mobile Number <small style="color: var(--text-secondary);">(optional)</small></label>
<input type="tel" name="mobile_number" class="form-control" placeholder="+91XXXXXXXXXX or 10-digit number" maxlength="15" pattern="[+]?[0-9]{10,15}">
<small style="color: var(--text-secondary);">Required for SMS transaction tracking via Android app.</small>
</div>
<div class="mb-3">
<label>Password</label>
<input type="password" name="password" class="form-control" placeholder="Min 8 chars, 1 uppercase, 1 lowercase, 1 number" required minlength="8" maxlength="128">
</div>
<button type="submit" name="register" class="btn btn-success w-100">
💰 REGISTER &amp; SEND OTP
</button>
<div class="text-center mt-2" style="color: var(--text-secondary); font-size: 0.78rem;">
We will email a 6-digit code to verify your email address.
</div>
</form>
<br>
<div class="text-center" style="color: var(--text-secondary);">
Already have an account? <a href="login.php">Login</a>
</div>
</div>
</div>
</div>
</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>