<?php
include("config/database.php");
include("mail_config.php");
require_once __DIR__ . '/config/auth_flow.php';

$message = "";
$msgType = "danger";

// Already signed in: go straight to onboarding or the dashboard.
if (!empty($_SESSION['user_id'])) {
    header("Location: " . Security::postLoginUrl());
    exit();
}

$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);

/** Send a small JSON reply to the login page script. */
function loginRespondJson($ok, $message = '', $status = 200, $redirect = '') {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $payload = ['success' => (bool) $ok];
    if ($message !== '') $payload['message'] = $message;
    if ($redirect !== '') $payload['redirect'] = $redirect;
    echo json_encode($payload);
    exit();
}

if (isset($_GET['logged_out']) && $message === "") {
    $message = "You have been logged out.";
    $msgType = "success";
} elseif (isset($_GET['expired']) && $message === "") {
    $message = "Your session expired. Please log in again to continue.";
    $msgType = "warning";
} elseif (isset($_GET['verified']) && $message === "") {
    $message = "Email verified successfully. You can log in now.";
    $msgType = "success";
} elseif (isset($_GET['unverified']) && $message === "") {
    $message = "Your email is not verified yet. Log in to receive a new verification code.";
    $msgType = "warning";
}

// Password login: works without email/SMTP. The password set at registration is checked here.
if (isset($_POST['login_password'])) {
    Security::verifyCsrf();

    $identifier = trim((string) ($_POST['pw_identifier'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $message = "Please enter your email or mobile number and your password.";
        if ($isAjax) loginRespondJson(false, $message, 400);
    } else {
        $rate = Security::checkRateLimit('login_pw_' . strtolower($identifier), 5, 900);
        if (!$rate['allowed']) {
            $message = $rate['message'];
            if ($isAjax) loginRespondJson(false, $message, 429);
        } else {
            $auth = Security::authenticatePassword($conn, $identifier, $password);

            if ($auth['ok']) {
                $fullUser = Security::fetchOne($conn,
                    "SELECT id, name, email, email_verified FROM users WHERE id = ? LIMIT 1",
                    [(int) $auth['user']['id']], "i");

                if (!$fullUser) {
                    $message = "Invalid email/mobile number or password.";
                    if ($isAjax) loginRespondJson(false, $message, 401);
                } elseif ((int) $fullUser['email_verified'] !== 1) {
                    // Unverified account: send an activation OTP instead of logging in.
                    Security::resetRateLimits([
                        'login_pw_' . strtolower($identifier),
                        'login_' . strtolower($identifier),
                    ]);
                    $sent = startOtpChallenge($conn, $fullUser, 'register');
                    if ($sent['ok']) {
                        if ($isAjax) loginRespondJson(true, '', 200, 'verify_otp.php');
                        header("Location: verify_otp.php");
                        exit();
                    }
                    $message = $sent['error'];
                    if ($isAjax) loginRespondJson(false, $message, 429);
                } else {
                    Security::resetRateLimits([
                        'login_pw_' . strtolower($identifier),
                        'login_' . strtolower($identifier),
                    ]);
                    Security::loginUser($auth['user']);

                    $redirect = Security::postLoginUrl();
                    if ($isAjax) loginRespondJson(true, '', 200, $redirect);
                    header("Location: " . $redirect);
                    exit();
                }
            } else {
                $message = "Invalid email/mobile number or password.";
                if ($isAjax) loginRespondJson(false, $message, 401);
            }
        }
    }
}

if (isset($_POST['send_otp']) || isset($_POST['send_link'])) {
    Security::verifyCsrf();

    // One field accepts either an email address or a mobile number.
    $identifier = trim((string) ($_POST['identifier'] ?? $_POST['email'] ?? ''));
    $wantLink = isset($_POST['send_link']);

    $rate = Security::checkRateLimit(($wantLink ? 'login_link_' : 'login_') . strtolower($identifier), $wantLink ? 3 : 5, 900);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $user = null;

        if ($identifier === '') {
            $message = "Please enter your email address or mobile number.";
        } elseif (strpos($identifier, '@') !== false) {
            $email = Security::validateEmail($identifier);

            if (!$email) {
                $message = "Please enter a valid email address.";
            } else {
                $user = Security::fetchOne($conn, "SELECT id, name, email, email_verified FROM users WHERE email = ? LIMIT 1", [$email], "s");
                if (!$user) $message = "Email not found. Please register first.";
            }
        } else {
            $mobile = Security::validateMobile($identifier);

            if (!$mobile) {
                $message = "Please enter a valid email address or 10-digit mobile number.";
            } else {
                $matches = Security::findUsersByMobile($conn, $mobile);

                if (count($matches) === 1) {
                    $user = $matches[0];
                } elseif (count($matches) > 1) {
                    $message = "This mobile number is linked to more than one account. Please log in with your email address instead.";
                } else {
                    $message = "Mobile number not found. Please register first.";
                }
            }
        }

        if ($user && $wantLink) {
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + 900);

            // Keep one live link per account; purge used/expired rows first.
            Security::execute($conn,
                "DELETE FROM login_tokens WHERE user_id = ? AND (used_at IS NOT NULL OR expires_at < NOW())",
                [$user['id']], 'i');

            $stored = Security::insert($conn,
                "INSERT INTO login_tokens(user_id, token_hash, expires_at) VALUES(?, ?, ?)",
                [$user['id'], hash('sha256', $token), $expires], 'iss');

            if ($stored) {
                $scheme = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
                $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
                $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                $linkUrl = $scheme . '://' . $host . $dir . '/login_link.php?token=' . $token;

                if (sendLoginLink($user['email'], $user['name'], $linkUrl)) {
                    $message = "A one-time login link was emailed to " . $user['email'] . ". It logs you in once and expires in 15 minutes.";
                    $msgType = "success";
                } else {
                    $message = "Failed to send the login link. Please try again.";
                }
            } else {
                $message = "System error. Please try again later.";
            }
        } elseif ($user) {
            // Unverified accounts get an activation OTP; verified accounts get a login OTP.
            // OTPs always go to the address saved on the account (no SMS gateway).
            $purpose = ((int) ($user['email_verified'] ?? 0) === 1) ? 'login' : 'register';
            $sent = startOtpChallenge($conn, $user, $purpose);
            if ($sent['ok']) {
                header("Location: verify_otp.php");
                exit();
            }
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
<title>Expense Tracker - Login</title>
<link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<style>
/* Login-only additions: field errors, button spinner and the loading overlay.
   Colours come from the shared theme variables so the design stays the same. */
#pwForm .field-error { margin-top: 0.35rem; }
#pwForm .form-control.is-invalid { border-color: var(--danger) !important; }
.login-submit .spinner-border { width: .95rem; height: .95rem; border-width: .15em; }
.login-submit:disabled { cursor: wait; transform: none; }
.login-overlay {
    position: fixed;
    inset: 0;
    z-index: 2000;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(8, 12, 6, 0.62);
    -webkit-backdrop-filter: blur(3px);
    backdrop-filter: blur(3px);
    opacity: 0;
    visibility: hidden;
    transition: opacity .18s ease, visibility .18s ease;
}
.login-overlay.show { opacity: 1; visibility: visible; }
.login-overlay-box {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 12px;
    padding: 22px 30px;
    border-radius: 14px;
    background: var(--bg-secondary);
    border: 1px solid var(--border-color);
    box-shadow: var(--shadow-md, 0 10px 30px rgba(0, 0, 0, .45));
    color: var(--text-primary);
    font-family: var(--font-display, inherit);
    letter-spacing: 0.08em;
    text-transform: uppercase;
    font-size: 0.82rem;
}
.login-overlay-box .spinner-border { color: var(--accent); width: 2.1rem; height: 2.1rem; }
@media (max-width: 575.98px) {
    #pwForm .form-control { font-size: 16px; } /* stops iOS zoom on focus */
}
@media (prefers-reduced-motion: reduce) {
    .login-overlay { transition: none; }
}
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
<div class="row justify-content-center mt-4 mt-md-5">
<div class="col-12 col-sm-10 col-md-7 col-lg-5">
<div class="card fade-in">
<div class="card-header text-center">
<img src="assets/images/logo.svg" alt="Expense Tracker Logo" style="max-width: 140px; margin-bottom: 10px;">
<h3>EXPENSE TRACKER</h3>
<h5 style="color: var(--text-secondary); font-family: 'Rajdhani', sans-serif; letter-spacing: 3px; font-size: 0.9rem;">SECURE LOGIN</h5>
</div>
<div class="card-body">

<?php if ($message != "") { ?>
<div class="alert alert-<?php echo $msgType; ?>">
<?php echo htmlspecialchars($message); ?>
</div>
<?php } ?>

<div id="pwAlert" class="alert d-none" role="alert" aria-live="polite"></div>

<form method="POST" id="pwForm" novalidate>
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label for="pwIdentifier">Email or Mobile Number</label>
<input type="text" id="pwIdentifier" name="pw_identifier" class="form-control" placeholder="Enter your email or 10-digit mobile"
       required maxlength="254" autocomplete="username" autocapitalize="none" spellcheck="false" inputmode="email" autofocus
       aria-describedby="pwIdentifierError">
<div class="field-error d-none" id="pwIdentifierError"></div>
</div>
<div class="mb-3">
<label for="pwPassword">Password</label>
<input type="password" id="pwPassword" name="password" class="form-control" placeholder="Enter your password"
       required maxlength="128" autocomplete="current-password" aria-describedby="pwPasswordError">
<div class="field-error d-none" id="pwPasswordError"></div>
</div>
<button type="submit" name="login_password" id="pwSubmit" class="btn btn-success w-100 login-submit">
<span class="spinner-border spinner-border-sm d-none" id="pwSpinner" role="status" aria-hidden="true"></span>
<span id="pwBtnText">🔐 LOGIN WITH PASSWORD</span>
</button>
</form>

<div class="text-center my-3" style="color: var(--text-secondary); font-size: 0.8rem; letter-spacing: 1px;">
— OR LOGIN WITH EMAIL OTP —
</div>

<form method="POST" id="otpForm">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label>Email or Mobile Number</label>
<input type="text" name="identifier" class="form-control" placeholder="Enter your email or 10-digit mobile"
       required maxlength="254" autocomplete="username" inputmode="email">
<div style="color: var(--text-secondary); font-size: 0.75rem; margin-top: 6px;">
We email the login OTP to the address registered on the account.
</div>
</div>
<button type="submit" name="send_otp" class="btn btn-success w-100">
💰 SEND OTP
</button>
</form>
<br>
<div class="text-center" style="color: var(--text-secondary);">
Don't have an account? <a href="register.php">Register</a>
</div>
</div>
</div>
</div>
</div>
</div>

<div class="login-overlay" id="loginOverlay" role="status" aria-live="assertive" aria-hidden="true">
    <div class="login-overlay-box">
        <span class="spinner-border" aria-hidden="true"></span>
        <span id="loginOverlayText">Signing you in…</span>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    var form = document.getElementById('pwForm');
    if (!form) return;

    var identifier = document.getElementById('pwIdentifier');
    var password = document.getElementById('pwPassword');
    var alertBox = document.getElementById('pwAlert');
    var idError = document.getElementById('pwIdentifierError');
    var pwError = document.getElementById('pwPasswordError');
    var button = document.getElementById('pwSubmit');
    var btnText = document.getElementById('pwBtnText');
    var spinner = document.getElementById('pwSpinner');
    var overlay = document.getElementById('loginOverlay');
    var busy = false;
    var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    var MOBILE_RE = /^\+?[0-9]{10,15}$/;

    function setFieldError(input, box, text) {
        if (text) {
            input.classList.add('is-invalid');
            box.textContent = text;
            box.classList.remove('d-none');
        } else {
            input.classList.remove('is-invalid');
            box.textContent = '';
            box.classList.add('d-none');
        }
    }

    function showAlert(text, type) {
        alertBox.textContent = text;
        alertBox.className = 'alert alert-' + (type || 'danger');
    }

    function clearAlert() {
        alertBox.textContent = '';
        alertBox.className = 'alert d-none';
    }

    function checkIdentifier() {
        var value = identifier.value.trim();
        if (!value) return 'Please enter your email or mobile number.';
        if (value.indexOf('@') !== -1) {
            return EMAIL_RE.test(value) ? '' : 'Please enter a valid email address.';
        }
        return MOBILE_RE.test(value.replace(/[\s\-()]/g, '')) ? '' : 'Please enter a valid 10-digit mobile number.';
    }

    function checkPassword() {
        return password.value.length > 0 ? '' : 'Please enter your password.';
    }

    function startLoading() {
        busy = true;
        button.disabled = true;
        btnText.textContent = 'LOGGING IN...';
        spinner.classList.remove('d-none');
        overlay.classList.add('show');
        overlay.setAttribute('aria-hidden', 'false');
    }

    function stopLoading() {
        busy = false;
        button.disabled = false;
        btnText.textContent = '🔐 LOGIN WITH PASSWORD';
        spinner.classList.add('d-none');
        overlay.classList.remove('show');
        overlay.setAttribute('aria-hidden', 'true');
    }

    // Instant checks: show a field error when a filled field is left, clear it while typing.
    // An empty field is only flagged on submit, so focus/blur alone shows no error.
    identifier.addEventListener('blur', function () {
        if (identifier.value.trim() !== '') setFieldError(identifier, idError, checkIdentifier());
    });
    identifier.addEventListener('input', function () {
        if (identifier.classList.contains('is-invalid') && checkIdentifier() === '') {
            setFieldError(identifier, idError, '');
        }
    });
    password.addEventListener('blur', function () {
        if (password.value.length > 0) setFieldError(password, pwError, '');
    });
    password.addEventListener('input', function () {
        if (password.classList.contains('is-invalid') && checkPassword() === '') {
            setFieldError(password, pwError, '');
        }
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (busy) return;

        clearAlert();
        var idMsg = checkIdentifier();
        var pwMsg = checkPassword();
        setFieldError(identifier, idError, idMsg);
        setFieldError(password, pwError, pwMsg);

        if (idMsg || pwMsg) {
            (idMsg ? identifier : password).focus();
            return;
        }

        startLoading();

        var body = new URLSearchParams();
        body.append('_csrf', form.querySelector('input[name="_csrf"]').value);
        body.append('pw_identifier', identifier.value.trim());
        body.append('password', password.value);
        body.append('login_password', '1');

        fetch('login.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            body: body.toString()
        }).then(function (res) {
            return res.json().catch(function () {
                return { success: false, message: 'Unexpected server response. Please try again.' };
            }).then(function (data) {
                return { res: res, data: data || {} };
            });
        }).then(function (r) {
            var data = r.data;

            if (data.success) {
                btnText.textContent = '✅ LOGGED IN';
                window.location.replace(data.redirect || 'dashboard.php');
                return;
            }

            stopLoading();

            if (data.code === 'session_expired') {
                showAlert(data.error || 'Your session expired. Reloading the page…', 'warning');
                window.setTimeout(function () { window.location.replace('login.php'); }, 1200);
                return;
            }

            showAlert(data.message || data.error || 'Login failed. Please try again.', 'danger');
            password.value = '';
            password.focus();
        }).catch(function () {
            stopLoading();
            showAlert('Network error. Check your connection and try again.', 'danger');
        });
    });
})();

// One POST per click for the OTP form: a duplicated submit carried a stale token.
(function () {
    var forms = document.querySelectorAll('form:not(#pwForm)');
    for (var i = 0; i < forms.length; i++) {
        (function (form) {
            var submitting = false;
            form.addEventListener('submit', function (e) {
                if (submitting) { e.preventDefault(); return; }
                submitting = true;
            });
        })(forms[i]);
    }
})();
</script>
</body>
</html>
