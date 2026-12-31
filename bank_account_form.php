<?php
/**
 * Add / edit a bank account (manual entry).
 * GET  bank_account_form.php       -> add form
 * GET  bank_account_form.php?id=12 -> edit form
 *
 * Security: the full account number is never printed back into the edit form.
 * Leaving both account-number fields blank on edit keeps the saved number.
 */
include("config/database.php");
require_once __DIR__ . '/config/banking.php';

Security::requireAuth();

$user_id = Security::getUserId();

$edit = null;
$edit_id = Security::validateInt($_GET['id'] ?? 0) ?: 0;
if ($edit_id) {
    $edit = Banking::getAccount($conn, $user_id, $edit_id);
    if (!$edit) {
        Banking::flash('Bank account not found.', 'danger');
        header("Location: bank_accounts.php");
        exit();
    }
}

$message = '';
$existing_bank = $edit['bank_name'] ?? '';
$existing_in_list = $existing_bank !== '' && in_array($existing_bank, Banking::BANKS, true);

$form = [
    'bank_name'             => $existing_bank,
    'bank_name_choice'      => $edit ? ($existing_in_list ? $existing_bank : 'Other') : '',
    'bank_name_other'       => $edit && !$existing_in_list ? $existing_bank : '',
    'account_holder_name'   => $edit['account_holder_name'] ?? Security::getUserName(),
    'account_number'        => '',
    'account_number_confirm'=> '',
    'ifsc_code'             => $edit['ifsc_code'] ?? '',
    'account_type'          => $edit['account_type'] ?? 'Savings',
    'branch_name'           => $edit['branch_name'] ?? '',
    'opening_balance'       => $edit ? (string) $edit['opening_balance'] : '',
    'nickname'              => $edit['nickname'] ?? '',
];
$form['is_default'] = $edit ? (int) $edit['is_default'] : 0;
$form['is_active']  = $edit ? (int) $edit['is_active'] : 1;

if (isset($_POST['save'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('bank_account_save', 30, 60);
    $form['bank_name_choice']       = trim((string) ($_POST['bank_name_choice'] ?? ''));
    $form['bank_name_other']        = trim((string) ($_POST['bank_name_other'] ?? ''));
    $form['account_holder_name']    = trim((string) ($_POST['account_holder_name'] ?? ''));
    $form['account_number']         = trim((string) ($_POST['account_number'] ?? ''));
    $form['account_number_confirm'] = trim((string) ($_POST['account_number_confirm'] ?? ''));
    $form['ifsc_code']              = strtoupper(trim((string) ($_POST['ifsc_code'] ?? '')));
    $form['account_type']           = trim((string) ($_POST['account_type'] ?? ''));
    $form['branch_name']            = trim((string) ($_POST['branch_name'] ?? ''));
    $form['opening_balance']        = trim((string) ($_POST['opening_balance'] ?? ''));
    $form['nickname']               = trim((string) ($_POST['nickname'] ?? ''));
    $form['is_default']             = !empty($_POST['is_default']) ? 1 : 0;
    $form['is_active']              = !empty($_POST['is_active']) ? 1 : 0;

    // Resolve the bank-name dropdown (or the optional Other text field).
    $choice = $form['bank_name_choice'];
    if ($choice === 'Other') {
        $form['bank_name'] = $form['bank_name_other'];
    } elseif (in_array($choice, Banking::BANKS, true)) {
        $form['bank_name'] = $choice;
    } else {
        $form['bank_name'] = '';
    }

    // Account number + confirmation (spaces and dashes are ignored; letters are rejected).
    $acc = preg_replace('/[\s\-]/', '', $form['account_number']);
    $confirm = preg_replace('/[\s\-]/', '', $form['account_number_confirm']);
    $keep_existing = $edit && $acc === '' && $confirm === '';
    if ($keep_existing) {
        $acc = (string) $edit['account_number'];
        $confirm = $acc;
    }

    if (!$rate['allowed']) {
        $message = $rate['message'];
    } elseif ($form['bank_name'] === '') {
        $message = 'Select your bank from the list, or choose Other and enter the bank name.';
    } elseif ($acc === '') {
        $message = 'Enter the account number (8 to 18 digits).';
    } elseif ($confirm === '') {
        $message = 'Re-enter the account number in Confirm account number.';
    } elseif ($acc !== $confirm) {
        $message = 'Account number and confirm account number do not match.';
    } else {
        $form['account_number'] = $acc;
        $check = Banking::validateInput($form);
        if (!$check['ok']) {
            $message = $check['error'];
        } else {
            if ($edit) {
                $res = Banking::updateAccount($conn, $user_id, $edit_id, $check['data'],
                    $form['is_default'] === 1, $form['is_active'] === 1);
                if ($res['ok']) {
                    Banking::flash('Bank account updated successfully.');
                    header("Location: bank_accounts.php?updated=1");
                    exit();
                }
                $message = $res['error'];
            } else {
                $res = Banking::createAccount($conn, $user_id, $check['data'], $form['is_default'] === 1);
                if ($res['ok']) {
                    Banking::flash('Bank account added successfully.');
                    header("Location: bank_accounts.php?added=1");
                    exit();
                }
                $message = $res['error'];
            }
        }
    }
    // Never echo the confirmation back to the page.
    $form['account_number_confirm'] = '';
}

$page_title = $edit ? 'Edit bank account' : 'Add bank account';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?php echo htmlspecialchars(Security::csrfToken()); ?>">
<title><?php echo $page_title; ?> - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'bank_accounts'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4">

<div class="page-head">
  <div>
    <div class="eyebrow">Banking</div>
    <h3><?php echo $edit ? 'Edit bank account' : 'Add bank account'; ?></h3>
    <div class="sub">
      <?php echo $edit ? 'Update the details of this account.' : 'Enter the account details shown in your bank passbook or statement.'; ?>
    </div>
  </div>
  <div class="chip-row">
    <a href="bank_accounts.php" class="btn btn-secondary btn-sm">← All accounts</a>
    <?php if ($edit) { ?>
    <a href="bank_account_details.php?id=<?php echo (int) $edit['id']; ?>" class="btn btn-secondary btn-sm">View details</a>
    <?php } ?>
  </div>
</div>

<?php if ($message !== '') { ?>
<div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<div class="row g-3">
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header"><h5 class="mb-0">Account details</h5></div>
      <div class="card-body">
        <form method="POST" id="bankForm" novalidate autocomplete="off"
              data-edit="<?php echo $edit ? '1' : '0'; ?>">
          <?php echo Security::csrfField(); ?>

          <div class="alert alert-danger d-none" id="formError" role="alert"></div>

          <!-- Bank name (dropdown + Other) -->
          <div class="mb-3">
            <label for="bankChoice">Bank name <span class="req">*</span></label>
            <select name="bank_name_choice" id="bankChoice" class="form-control" required>
              <option value="">Select your bank</option>
              <?php foreach (Banking::BANKS as $bank) { ?>
              <option value="<?php echo htmlspecialchars($bank); ?>"<?php echo $form['bank_name_choice'] === $bank ? ' selected' : ''; ?>>
                <?php echo htmlspecialchars($bank); ?>
              </option>
              <?php } ?>
              <option value="Other"<?php echo $form['bank_name_choice'] === 'Other' ? ' selected' : ''; ?>>Other (type bank name)</option>
            </select>
          </div>

          <div class="mb-3" id="otherBankWrap">
            <label for="bankNameOther">Bank name (Other) <span class="req">*</span></label>
            <input type="text" name="bank_name_other" id="bankNameOther" class="form-control" maxlength="100"
                   placeholder="Type your bank name" value="<?php echo htmlspecialchars((string) $form['bank_name_other']); ?>">
          </div>

          <div class="row g-3">
            <div class="col-md-6 mb-3">
              <label for="holderName">Account holder name <span class="req">*</span></label>
              <input type="text" name="account_holder_name" id="holderName" class="form-control" maxlength="100" required
                     placeholder="Name as printed on the passbook"
                     value="<?php echo htmlspecialchars($form['account_holder_name']); ?>">
            </div>
            <div class="col-md-6 mb-3">
              <label for="nickname">Account nickname <span class="text-muted">(optional)</span></label>
              <input type="text" name="nickname" id="nickname" class="form-control" maxlength="100"
                     placeholder="e.g. My Savings Account"
                     value="<?php echo htmlspecialchars((string) $form['nickname']); ?>">
            </div>
          </div>

          <div class="row g-3">
            <div class="col-md-6 mb-3">
              <label for="accountNumber">Account number <span class="req">*</span></label>
              <input type="text" name="account_number" id="accountNumber" class="form-control mono"
                     maxlength="18" required inputmode="numeric" pattern="[0-9]{8,18}" autocomplete="off"
                     placeholder="<?php echo $edit ? 'Leave blank to keep current number' : '8 to 18 digits'; ?>"
                     value="<?php echo htmlspecialchars((string) $form['account_number']); ?>">
              <small class="text-muted">Digits only. The saved number is always shown masked.</small>
            </div>
            <div class="col-md-6 mb-3">
              <label for="accountNumberConfirm">Confirm account number <span class="req">*</span></label>
              <input type="text" name="account_number_confirm" id="accountNumberConfirm" class="form-control mono"
                     maxlength="18" <?php echo $edit ? '' : 'required'; ?> inputmode="numeric" pattern="[0-9]{8,18}" autocomplete="off"
                     placeholder="<?php echo $edit ? 'Leave blank to keep current number' : 'Re-enter the account number'; ?>"
                     value="<?php echo htmlspecialchars((string) $form['account_number_confirm']); ?>">
              <small class="field-hint" id="confirmHint"></small>
            </div>
          </div>

          <div class="row g-3">
            <div class="col-md-6 mb-3">
              <label for="ifscCode">IFSC code <span class="req">*</span></label>
              <input type="text" name="ifsc_code" id="ifscCode" class="form-control mono" maxlength="11" required
                     pattern="[A-Z]{4}0[A-Z0-9]{6}" placeholder="e.g. SBIN0001234" style="text-transform: uppercase;"
                     autocomplete="off" value="<?php echo htmlspecialchars($form['ifsc_code']); ?>">
              <small class="text-muted">11 characters: 4 letters, 0, then 6 letters or digits.</small>
            </div>
            <div class="col-md-6 mb-3">
              <label for="accountType">Account type <span class="req">*</span></label>
              <select name="account_type" id="accountType" class="form-control" required>
                <?php foreach (Banking::TYPES as $type) { ?>
                <option value="<?php echo htmlspecialchars($type); ?>"<?php echo $form['account_type'] === $type ? ' selected' : ''; ?>>
                  <?php echo htmlspecialchars($type); ?>
                </option>
                <?php } ?>
              </select>
            </div>
          </div>

          <div class="row g-3">
            <div class="col-md-6 mb-3">
              <label for="branchName">Branch name <span class="req">*</span></label>
              <input type="text" name="branch_name" id="branchName" class="form-control" maxlength="150" required
                     placeholder="e.g. MG Road Branch"
                     value="<?php echo htmlspecialchars($form['branch_name']); ?>">
            </div>
            <div class="col-md-6 mb-3">
              <label for="openingBalance">Opening balance (₹) <span class="req">*</span></label>
              <input type="number" name="opening_balance" id="openingBalance" class="form-control" step="0.01" min="0"
                     max="999999999999.99" placeholder="0.00" required
                     value="<?php echo htmlspecialchars((string) $form['opening_balance']); ?>">
              <small class="text-muted">The balance in this account when you start tracking it. Enter 0 if none.</small>
            </div>
          </div>

          <?php if ($edit) { ?>
          <div class="mb-3">
            <label>Current balance (₹)</label>
            <input type="text" class="form-control" readonly
                   value="<?php echo htmlspecialchars(number_format((float) $edit['current_balance'], 2)); ?>">
            <small class="text-muted">Updates automatically from your opening balance and linked transactions.</small>
          </div>
          <?php } ?>

          <div class="d-flex gap-3 flex-wrap mb-3">
            <label class="d-flex align-items-center gap-2" style="margin:0; cursor:pointer;">
              <input type="checkbox" name="is_default" value="1"<?php echo $form['is_default'] ? ' checked' : ''; ?>>
              <span>Set as default account</span>
            </label>
            <?php if ($edit) { ?>
            <label class="d-flex align-items-center gap-2" style="margin:0; cursor:pointer;">
              <input type="checkbox" name="is_active" value="1"<?php echo $form['is_active'] ? ' checked' : ''; ?>>
              <span>Account is active</span>
            </label>
            <?php } ?>
          </div>

          <div class="d-flex gap-2 flex-wrap">
            <button type="submit" name="save" class="btn btn-success"><?php echo $edit ? 'Save Account' : 'Save Account'; ?></button>
            <a href="<?php echo $edit ? 'bank_account_details.php?id=' . (int) $edit['id'] : 'bank_accounts.php'; ?>" class="btn btn-secondary">Cancel</a>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card mb-3">
      <div class="card-body">
        <div class="eyebrow mb-2">Validation rules</div>
        <ul class="bank-help-list">
          <li>Bank name: pick from the list, or choose Other.</li>
          <li>Account number: 8 to 18 digits, typed twice to confirm.</li>
          <li>IFSC: 4 letters, then 0, then 6 letters or digits (e.g. HDFC0001234).</li>
          <li>Account type: Savings, Current, Salary or Other.</li>
          <li>Opening balance: 0 or more.</li>
          <li>One account number can be added only once.</li>
        </ul>
      </div>
    </div>
    <div class="card">
      <div class="card-body">
        <div class="eyebrow mb-2">🔒 We never ask for</div>
        <p class="mb-0" style="font-size: .84rem; color: var(--text-secondary);">
          Internet banking passwords, ATM PINs, CVV or OTPs. This module is a manual tracker
          and does not connect to your bank.
        </p>
      </div>
    </div>
  </div>
</div>

</div>

<script>
(function () {
    var form = document.getElementById('bankForm');
    var isEdit = form && form.dataset.edit === '1';
    var choice = document.getElementById('bankChoice');
    var otherWrap = document.getElementById('otherBankWrap');
    var other = document.getElementById('bankNameOther');
    var acc = document.getElementById('accountNumber');
    var confirmInput = document.getElementById('accountNumberConfirm');
    var ifsc = document.getElementById('ifscCode');
    var errorBox = document.getElementById('formError');
    var hint = document.getElementById('confirmHint');

    function showError(msg) {
        if (!errorBox) return;
        errorBox.textContent = msg;
        errorBox.classList.remove('d-none');
        errorBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    function hideError() {
        if (!errorBox) return;
        errorBox.textContent = '';
        errorBox.classList.add('d-none');
    }

    function syncBank() {
        var isOther = choice.value === 'Other';
        otherWrap.style.display = isOther ? '' : 'none';
        other.required = isOther;
        if (isOther) { other.focus({ preventScroll: true }); }
    }
    if (choice) {
        choice.addEventListener('change', function () { hideError(); syncBank(); });
        syncBank();
    }

    function digitsOnly(el) {
        el.addEventListener('input', function () {
            this.value = this.value.replace(/[^0-9]/g, '');
            checkMatch();
        });
    }
    if (acc) digitsOnly(acc);
    if (confirmInput) digitsOnly(confirmInput);

    function checkMatch() {
        if (!hint) return;
        var a = acc ? acc.value : '';
        var b = confirmInput ? confirmInput.value : '';
        if (b === '') {
            hint.textContent = '';
            hint.className = 'field-hint';
        } else if (a === b) {
            hint.textContent = 'Account numbers match.';
            hint.className = 'field-hint ok';
        } else {
            hint.textContent = 'Account numbers do not match.';
            hint.className = 'field-hint bad';
        }
    }
    if (confirmInput) confirmInput.addEventListener('input', checkMatch);

    if (ifsc) {
        ifsc.addEventListener('input', function () {
            var pos = this.selectionStart;
            this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 11);
            try { this.setSelectionRange(pos, pos); } catch (e) {}
        });
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            hideError();
            var bank = choice ? choice.value : '';
            if (bank === '') {
                e.preventDefault();
                showError('Select your bank from the list, or choose Other and enter the bank name.');
                return;
            }
            if (bank === 'Other' && other.value.trim() === '') {
                e.preventDefault();
                showError('Enter the bank name in the Other field.');
                return;
            }
            var a = acc ? acc.value : '';
            var b = confirmInput ? confirmInput.value : '';
            if (isEdit && a === '' && b === '') {
                // Keep the saved number; the server validates the rest.
            } else {
                if (a === '') {
                    e.preventDefault();
                    showError('Enter the account number (8 to 18 digits).');
                    return;
                }
                if (b === '') {
                    e.preventDefault();
                    showError('Re-enter the account number in Confirm account number.');
                    return;
                }
                if (a !== b) {
                    e.preventDefault();
                    showError('Account number and confirm account number do not match.');
                    return;
                }
            }
        });
    }
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
