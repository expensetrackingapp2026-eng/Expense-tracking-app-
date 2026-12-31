<?php
include("config/database.php");
include("mail_config.php");
require_once __DIR__ . '/config/auth_flow.php';

$message = "";
$msgType = "danger";

if (!isset($_SESSION['pending_user_id']) || !isset($_SESSION['otp_email'])) {
    header("Location: login.php");
    exit();
}

$email = $_SESSION['otp_email'];
$purpose = (($_SESSION['otp_purpose'] ?? 'login') === 'register') ? 'register' : 'login';

if (isset($_POST['verify'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('otp_verify_' . $email, 5, 900);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $otp = Security::validateOtp($_POST['otp'] ?? '');

        if (!$otp) {
            $message = "Please enter a valid 6-digit OTP. Only numbers are allowed.";
        } else {
            $result = Security::verifyOtp($conn, $email, $otp);

            if ($result['valid']) {
                Security::resetRateLimits([
                    'otp_verify_' . $email, 'login_' . strtolower($email),
                    'otp_send_cd_' . strtolower($email), 'otp_resend_cd_' . strtolower($email),
                ]);

                if ($purpose === 'register') {
                    // Activate the account, then send the user to the login page.
                    $pending_id = (int) $_SESSION['pending_user_id'];
                    Security::execute($conn, "UPDATE users SET email_verified = 1 WHERE id = ?", [$pending_id], "i");
                    clearPendingOtp();
                    header("Location: login.php?verified=1");
                    exit();
                }

                Security::loginUser([
                    'id' => $_SESSION['pending_user_id'],
                    'name' => $_SESSION['pending_user_name'] ?? '',
                ]);
                header("Location: " . Security::postLoginUrl());
                exit();
            } else {
                $message = $result['error'];
            }
        }
    }
}

if (isset($_POST['resend'])) {
    Security::verifyCsrf();

    // Max 3 resends in 5 minutes; each resend also has a 30-second cooldown.
    $rate = Security::checkRateLimit('otp_resend_' . $email, 3, 300);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $sent = startOtpChallenge($conn, [
            'id' => (int) ($_SESSION['pending_user_id'] ?? 0),
            'name' => (string) ($_SESSION['pending_user_name'] ?? ''),
            'email' => $email,
        ], $purpose);
        if ($sent['ok']) {
            $message = "New OTP sent successfully to your email!";
            $msgType = "success";
        } else {
            $message = $sent['error'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Verify OTP - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<style>
.otp-input {
    font-family: 'Orbitron', sans-serif;
    font-size: 2rem;
    letter-spacing: 12px;
    text-align: center;
    background: var(--bg-secondary);
    border: 2px solid var(--border-color);
    color: var(--green);
    padding: 15px;
    width: 100%;
    border-radius: 8px;
    transition: border-color 0.3s, box-shadow 0.3s;
}
.otp-input:focus {
    border-color: var(--green);
    box-shadow: 0 0 15px rgba(0,255,65,0.3);
    outline: none;
}
.otp-input.error {
    border-color: #ff4444;
    box-shadow: 0 0 15px rgba(255,68,68,0.3);
    animation: shake 0.5s;
}
.otp-input.success {
    border-color: var(--green);
    box-shadow: 0 0 20px rgba(0,255,65,0.5);
}
@keyframes shake {
    0%, 100% { transform: translateX(0); }
    20%, 60% { transform: translateX(-5px); }
    40%, 80% { transform: translateX(5px); }
}
.error-alert {
    background: rgba(255,68,68,0.1);
    border: 1px solid rgba(255,68,68,0.4);
    color: #ff6666;
    border-radius: 8px;
    padding: 12px 16px;
    margin-bottom: 15px;
    font-size: 0.9rem;
    display: flex;
    align-items: center;
    gap: 10px;
}
.error-alert .icon { font-size: 1.3rem; }
.success-alert {
    background: rgba(0,255,65,0.1);
    border: 1px solid rgba(0,255,65,0.4);
    color: var(--green);
    border-radius: 8px;
    padding: 12px 16px;
    margin-bottom: 15px;
    font-size: 0.9rem;
    display: flex;
    align-items: center;
    gap: 10px;
}
.email-badge {
    background: var(--bg-secondary);
    border: 1px solid var(--green-dim);
    border-radius: 6px;
    padding: 10px 15px;
    text-align: center;
    margin-bottom: 20px;
}
.email-badge .label { color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; letter-spacing: 2px; }
.email-badge .email { color: var(--green); font-family: 'Rajdhani', sans-serif; font-size: 1rem; letter-spacing: 1px; margin-top: 4px; }
.hint-text { color: var(--text-secondary); font-size: 0.8rem; text-align: center; margin-top: 8px; }
</style>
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
<h3><?php echo $purpose === 'register' ? 'VERIFY EMAIL' : 'VERIFY OTP'; ?></h3>
<h5 style="color: var(--text-secondary); font-family: 'Rajdhani', sans-serif; letter-spacing: 3px; font-size: 0.9rem;"><?php echo $purpose === 'register' ? 'ACTIVATE YOUR ACCOUNT' : 'SECURITY CHECK'; ?></h5>
</div>
<div class="card-body">

<?php if ($message != "") { ?>
<?php if ($msgType === 'danger') { ?>
<div class="error-alert">
    <span class="icon">❌</span>
    <span><?php echo htmlspecialchars($message); ?></span>
</div>
<?php } else { ?>
<div class="success-alert">
    <span class="icon">✅</span>
    <span><?php echo htmlspecialchars($message); ?></span>
</div>
<?php } ?>
<?php } ?>

<div class="email-badge">
    <div class="label">OTP sent to</div>
    <div class="email">📧 <?php echo htmlspecialchars($email); ?></div>
</div>

<form method="POST" id="otpForm">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<input type="text" name="otp" id="otpInput" class="otp-input <?php echo ($message && $msgType === 'danger') ? 'error' : ''; ?>" maxlength="6" pattern="[0-9]{6}" placeholder="------" required inputmode="numeric" autocomplete="one-time-code" autofocus>
<div class="hint-text"><?php echo $purpose === 'register' ? 'Enter the 6-digit code to activate your account' : 'Enter the 6-digit code from your email'; ?></div>
</div>
<button type="submit" name="verify" class="btn btn-success w-100" style="padding: 12px; font-family: 'Orbitron', sans-serif; letter-spacing: 2px;">
<?php echo $purpose === 'register' ? '✅ VERIFY EMAIL' : '🔐 VERIFY & LOGIN'; ?>
</button>
</form>

<br>

<form method="POST">
<?php echo Security::csrfField(); ?>
<button type="submit" name="resend" class="btn w-100" style="border: 1px solid var(--green-dim); color: var(--green); background: transparent; padding: 10px;">
🔄 RESEND OTP
</button>
</form>

<div style="margin-top: 15px; text-align: center;">
<div style="color: var(--text-secondary); font-size: 0.75rem; margin-bottom: 5px;">
    ⏱️ OTP expires in <span id="countdown" style="color: var(--green); font-family: 'Orbitron', sans-serif;">5:00</span>
</div>
<a href="login.php" class="text-decoration-none" style="color: var(--text-secondary); font-size: 0.85rem;">← Back to Login</a>
</div>

</div>
</div>
</div>
</div>
</div>

<script>
const otpInput = document.getElementById('otpInput');
const form = document.getElementById('otpForm');

otpInput.addEventListener('input', function() {
    this.value = this.value.replace(/[^0-9]/g, '');
    if (this.value.length === 6) {
        this.classList.remove('error');
        this.classList.add('success');
    } else {
        this.classList.remove('success');
    }
});

otpInput.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' && this.value.length === 6) {
        e.preventDefault();   // otherwise Enter also submits natively -> double POST
        form.submit();
    }
});

// One POST per click: a duplicated submit would carry a stale token.
(function () {
    var submitting = false;
    form.addEventListener('submit', function (e) {
        if (submitting) { e.preventDefault(); return; }
        submitting = true;
    });
})();

let seconds = 300;
const countdown = document.getElementById('countdown');
const timer = setInterval(function() {
    if (seconds <= 0) {
        clearInterval(timer);
        countdown.textContent = '0:00';
        countdown.style.color = '#ff4444';
        return;
    }
    seconds--;
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    countdown.textContent = m + ':' + (s < 10 ? '0' : '') + s;
}, 1000);
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>