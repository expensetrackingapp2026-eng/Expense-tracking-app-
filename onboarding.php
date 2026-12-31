<?php
/**
 * First-time onboarding.
 *
 * Step 1: Profile setup  — confirm name, add mobile and optional monthly budget.
 * Step 2: Bank account   — optional; the user can skip it.
 *
 * Progress is stored in users.onboarding_step / users.onboarding_completed.
 * Users who already finished onboarding are sent straight to the dashboard.
 */
include("config/database.php");
require_once __DIR__ . '/config/banking.php';

// true = do not bounce back to onboarding.php from here.
Security::requireAuth(true);

$user_id = Security::getUserId();
$user = Security::fetchOne($conn, "SELECT * FROM users WHERE id = ? LIMIT 1", [$user_id], "i");

if (!$user) {
    header("Location: logout.php");
    exit();
}
if ((int) $user['onboarding_completed'] === 1) {
    header("Location: dashboard.php");
    exit();
}

$message = '';
$msgType = 'danger';
$saved_step = in_array($user['onboarding_step'] ?? 'profile', ['profile', 'bank'], true)
    ? $user['onboarding_step'] : 'profile';
$step = (($_GET['step'] ?? $saved_step) === 'bank' && $saved_step === 'bank') ? 'bank' : 'profile';

$settings = Security::fetchOne($conn, "SELECT monthly_budget FROM user_settings WHERE user_id = ?", [$user_id], "i");
$monthly_budget = $settings ? (float) $settings['monthly_budget'] : 0.0;

$profile = [
    'name' => $user['name'],
    'mobile_number' => $user['mobile_number'] ?? '',
    'monthly_budget' => $monthly_budget > 0 ? number_format($monthly_budget, 2, '.', '') : '',
];
$bank_form = [
    'bank_name' => '',
    'account_holder_name' => $user['name'],
    'account_number' => '',
    'ifsc_code' => '',
    'account_type' => 'Savings',
    'branch_name' => '',
    'opening_balance' => '',
    'nickname' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::verifyCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'profile') {
        $step = 'profile';
        $profile['name'] = trim((string) ($_POST['name'] ?? ''));
        $profile['mobile_number'] = trim((string) ($_POST['mobile_number'] ?? ''));
        $profile['monthly_budget'] = trim((string) ($_POST['monthly_budget'] ?? ''));

        $name = Security::validateName($profile['name']);
        $mobile = Security::validateMobile($profile['mobile_number']);

        $budget = null;
        $budget_invalid = false;
        if ($profile['monthly_budget'] !== '') {
            $budget = filter_var($profile['monthly_budget'], FILTER_VALIDATE_FLOAT);
            if ($budget === false || $budget < 0 || $budget > 99999999.99) {
                $budget_invalid = true;
            } else {
                $budget = round((float) $budget, 2);
            }
        }

        if (!$name) {
            $message = 'Name must be 2-100 characters and contain only letters, spaces, dots, or hyphens.';
        } elseif ($profile['mobile_number'] !== '' && $mobile === '') {
            $message = 'Enter a valid mobile number (10 to 15 digits) or leave it blank.';
        } elseif ($budget_invalid) {
            $message = 'Monthly budget must be between ₹0 and ₹99,999,999.99.';
        } else {
            Security::execute($conn,
                "UPDATE users SET name = ?, mobile_number = ?, onboarding_step = 'bank' WHERE id = ?",
                [$name, $mobile !== '' ? $mobile : null, $user_id], "ssi");
            $_SESSION['user_name'] = $name;

            if ($budget !== null) {
                $existing = Security::fetchOne($conn, "SELECT user_id FROM user_settings WHERE user_id = ?", [$user_id], "i");
                if ($existing) {
                    Security::execute($conn, "UPDATE user_settings SET monthly_budget = ? WHERE user_id = ?", [$budget, $user_id], "di");
                } else {
                    Security::insert($conn, "INSERT INTO user_settings(user_id, monthly_budget) VALUES(?, ?)", [$user_id, $budget], "id");
                }
            }
            header("Location: onboarding.php?step=bank");
            exit();
        }
    } elseif ($action === 'skip_bank' || isset($_POST['skip_bank'])) {
        // Bank setup is optional; skipping finishes onboarding.
        Security::execute($conn,
            "UPDATE users SET onboarding_completed = 1, onboarding_step = 'done', onboarding_completed_at = NOW() WHERE id = ?",
            [$user_id], "i");
        header("Location: dashboard.php?onboarding=1");
        exit();
    } elseif ($action === 'add_bank') {
        $step = 'bank';
        foreach ($bank_form as $k => $v) {
            if (isset($_POST[$k])) $bank_form[$k] = trim((string) $_POST[$k]);
        }
        $bank_form['ifsc_code'] = strtoupper($bank_form['ifsc_code']);

        $check = Banking::validateInput($bank_form);
        if (!$check['ok']) {
            $message = $check['error'];
        } else {
            $res = Banking::createAccount($conn, $user_id, $check['data'], true);
            if ($res['ok']) {
                Security::execute($conn,
                    "UPDATE users SET onboarding_completed = 1, onboarding_step = 'done', onboarding_completed_at = NOW() WHERE id = ?",
                    [$user_id], "i");
                header("Location: dashboard.php?onboarding=1&bank_added=1");
                exit();
            }
            $message = $res['error'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Welcome - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<style>
.onb-wrap { max-width: 760px; margin: 0 auto; }
.onb-brand { display: flex; align-items: center; gap: .6rem; margin-bottom: 1rem; }
.onb-brand img { height: 30px; }
.onb-brand span { font-family: var(--font-display); font-weight: 700; letter-spacing: .04em; }
.onb-steps { display: flex; gap: .6rem; margin-bottom: 1rem; flex-wrap: wrap; }
.onb-step {
    display: flex; align-items: center; gap: .5rem;
    padding: .55rem .8rem; border-radius: var(--r-md);
    border: 1px solid var(--border-color); background: var(--bg-card);
    font-size: .82rem; color: var(--text-secondary);
}
.onb-step.active { border-color: var(--accent); color: var(--text-primary); background: var(--green-dark); }
.onb-step.done { border-color: rgba(110, 231, 168, .35); color: var(--income); }
.onb-step b {
    width: 22px; height: 22px; border-radius: 50%; display: grid; place-items: center;
    background: var(--bg-elevated); font-size: .72rem; color: var(--text-primary);
}
.onb-step.active b { background: var(--accent); color: var(--accent-ink); }
.onb-step.done b { background: var(--income); color: var(--accent-ink); }
</style>
</head>
<body>

<div class="container py-4">
<div class="onb-wrap">

  <div class="onb-brand">
    <img src="assets/images/logo.svg" alt="Expense Tracker">
    <span>EXPENSE TRACKER</span>
    <a href="logout.php" class="chip ms-auto">Log out</a>
  </div>

  <div class="onb-steps" aria-label="Onboarding progress">
    <div class="onb-step <?php echo $step === 'profile' ? 'active' : 'done'; ?>">
      <b><?php echo $step === 'profile' ? '1' : '✓'; ?></b> Profile setup
    </div>
    <div class="onb-step <?php echo $step === 'bank' ? 'active' : ''; ?>">
      <b>2</b> Bank account <span style="color: var(--text-tertiary);">(optional)</span>
    </div>
  </div>

  <?php if ($message !== '') { ?>
  <div class="alert alert-danger"><?php echo htmlspecialchars($message); ?></div>
  <?php } ?>

  <?php if ($step === 'profile') { ?>
  <div class="card fade-in">
    <div class="card-header">
      <div class="eyebrow">Step 1 of 2</div>
      <h3 class="mb-0">Set up your profile</h3>
    </div>
    <div class="card-body">
      <p class="text-muted" style="font-size: .88rem;">
        Confirm your details so your dashboard and reports are personal to you.
      </p>
      <form method="POST" novalidate>
        <?php echo Security::csrfField(); ?>
        <input type="hidden" name="action" value="profile">

        <div class="mb-3">
          <label>Full name</label>
          <input type="text" name="name" class="form-control" maxlength="100" required
                 value="<?php echo htmlspecialchars((string) $profile['name']); ?>">
        </div>

        <div class="mb-3">
          <label>Mobile number <span class="text-muted">(optional)</span></label>
          <input type="tel" name="mobile_number" class="form-control" maxlength="15"
                 placeholder="+91XXXXXXXXXX or 10-digit number"
                 value="<?php echo htmlspecialchars((string) $profile['mobile_number']); ?>">
          <small class="text-muted">Used for SMS transaction tracking with the Android app.</small>
        </div>

        <div class="mb-3">
          <label>Monthly budget (₹) <span class="text-muted">(optional)</span></label>
          <input type="number" name="monthly_budget" class="form-control" step="0.01" min="0" max="99999999.99"
                 placeholder="e.g. 25000"
                 value="<?php echo htmlspecialchars((string) $profile['monthly_budget']); ?>">
          <small class="text-muted">You can change this later in Budget.</small>
        </div>

        <div class="d-flex gap-2 flex-wrap">
          <button type="submit" class="btn btn-success">Continue to bank setup →</button>
        </div>
      </form>
    </div>
  </div>

  <?php } else { ?>
  <div class="card fade-in">
    <div class="card-header">
      <div class="eyebrow">Step 2 of 2 · Optional</div>
      <h3 class="mb-0">Add a bank account</h3>
    </div>
    <div class="card-body">
      <p class="text-muted" style="font-size: .88rem;">
        Add an account manually to track its balance and link your expenses and income.
        You can skip this now and add accounts later from <strong>Bank Accounts</strong>.
      </p>

      <form method="POST" novalidate autocomplete="off">
        <?php echo Security::csrfField(); ?>
        <input type="hidden" name="action" value="add_bank">

        <div class="row g-3">
          <div class="col-md-6 mb-3">
            <label>Bank name</label>
            <input type="text" name="bank_name" class="form-control" maxlength="100" required
                   placeholder="e.g. State Bank of India"
                   value="<?php echo htmlspecialchars($bank_form['bank_name']); ?>">
          </div>
          <div class="col-md-6 mb-3">
            <label>Account nickname <span class="text-muted">(optional)</span></label>
            <input type="text" name="nickname" class="form-control" maxlength="100"
                   placeholder="e.g. Salary account"
                   value="<?php echo htmlspecialchars($bank_form['nickname']); ?>">
          </div>
        </div>

        <div class="mb-3">
          <label>Account holder name</label>
          <input type="text" name="account_holder_name" class="form-control" maxlength="100" required
                 value="<?php echo htmlspecialchars($bank_form['account_holder_name']); ?>">
        </div>

        <div class="row g-3">
          <div class="col-md-6 mb-3">
            <label>Account number</label>
            <input type="text" name="account_number" class="form-control mono" maxlength="23" required
                   inputmode="numeric" placeholder="8 to 18 digits"
                   value="<?php echo htmlspecialchars($bank_form['account_number']); ?>">
          </div>
          <div class="col-md-6 mb-3">
            <label>IFSC code</label>
            <input type="text" name="ifsc_code" class="form-control mono" maxlength="11" required
                   placeholder="e.g. SBIN0001234" style="text-transform: uppercase;"
                   value="<?php echo htmlspecialchars($bank_form['ifsc_code']); ?>">
          </div>
        </div>

        <div class="row g-3">
          <div class="col-md-6 mb-3">
            <label>Account type</label>
            <select name="account_type" class="form-control" required>
              <?php foreach (Banking::TYPES as $type) { ?>
              <option value="<?php echo htmlspecialchars($type); ?>"<?php echo $bank_form['account_type'] === $type ? ' selected' : ''; ?>>
                <?php echo htmlspecialchars($type); ?>
              </option>
              <?php } ?>
            </select>
          </div>
          <div class="col-md-6 mb-3">
            <label>Branch name</label>
            <input type="text" name="branch_name" class="form-control" maxlength="150" required
                   placeholder="e.g. MG Road Branch"
                   value="<?php echo htmlspecialchars($bank_form['branch_name']); ?>">
          </div>
        </div>

        <div class="mb-3">
          <label>Opening balance (₹)</label>
          <input type="number" name="opening_balance" class="form-control" step="0.01" min="0"
                 max="999999999999.99" placeholder="0.00"
                 value="<?php echo htmlspecialchars($bank_form['opening_balance']); ?>">
        </div>

        <div class="d-flex gap-2 flex-wrap">
          <button type="submit" class="btn btn-success">Add bank account &amp; finish</button>
          <button type="submit" name="skip_bank" value="1" class="btn btn-secondary" formnovalidate>Skip for now</button>
        </div>
      </form>

      <p class="text-muted mt-3 mb-0" style="font-size: .78rem;">
        🔒 We never ask for internet banking passwords, ATM PINs, CVVs or OTPs.
        This is a manual tracker and does not connect to your bank.
      </p>
    </div>
  </div>
  <?php } ?>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
