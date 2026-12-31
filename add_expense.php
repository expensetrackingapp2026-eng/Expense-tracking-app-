<?php
include("config/database.php");
require_once __DIR__ . '/config/banking.php';

Security::requireAuth();

$user_id = Security::getUserId();
$message = "";
$msgType = "danger";

if (isset($_POST['save'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('add_expense', 30, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {

    $title = Security::sanitizeString($_POST['title'] ?? '');
    $amount = Security::validateAmount($_POST['amount'] ?? '');
    $category = Security::validateCategory($_POST['category'] ?? '');
    $date = Security::validateDate($_POST['expense_date'] ?? '');
    $description = Security::sanitizeString($_POST['description'] ?? '');
    $bank_check = Banking::parsePostedAccount($conn, $user_id, $_POST['bank_account_id'] ?? '');
    $bank_account_id = $bank_check['ok'] ? $bank_check['id'] : null;

    if (!$title || strlen($title) < 1) {
        $message = "Please enter a valid title.";
    } elseif ($amount === false) {
        $message = "Please enter a valid amount between ₹0.01 and ₹99,999,999.99.";
    } elseif (!$category) {
        $message = "Please select a valid category.";
    } elseif (!$date) {
        $message = "Please enter a valid date.";
    } elseif (!$bank_check['ok']) {
        $message = $bank_check['error'];
    } else {
        $stmt = Security::insert($conn,
            "INSERT INTO expenses(user_id, title, amount, category, expense_date, description, bank_account_id) VALUES(?, ?, ?, ?, ?, ?, ?)",
            [$user_id, $title, $amount, $category, $date, $description, $bank_account_id],
            "isdsssi"
        );

        if ($stmt) {
            $sync = Banking::syncTransaction($conn, $user_id, 'expense', (int) $stmt, $bank_account_id, $amount, $date, $title);
            if (!$sync['ok']) {
                // Roll back the expense so the ledger and the bank balance stay in step.
                Security::execute($conn, "DELETE FROM expenses WHERE id = ? AND user_id = ?", [(int) $stmt, $user_id], "ii");
                $message = $sync['error'];
            } else {
                echo "<script>alert('Expense Added Successfully'); window.location='view_expense.php';</script>";
                exit();
            }
        } else {
            $message = "Failed to add expense. Please try again.";
        }
    }
    }
}

$bank_accounts = Banking::accountsForSelect($conn, $user_id);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Add Expense - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
<style>
#receiptPreview { max-height: 170px; border-radius: 8px; border: 1px solid var(--border-color); display: none; margin-bottom: 10px; }
#rawText { background: var(--bg-primary); border: 1px solid var(--border-color); color: var(--text-secondary); font-size: 0.75rem; padding: 10px; border-radius: 6px; max-height: 180px; overflow: auto; white-space: pre-wrap; margin: 8px 0 0; }
.scan-flash { animation: scanflash 2.2s ease; }
@keyframes scanflash {
    0%   { box-shadow: 0 0 0 3px rgba(0,255,65,0.8); border-color: var(--green); }
    100% { box-shadow: 0 0 0 3px rgba(0,255,65,0); }
}
#scanBtn:disabled { opacity: 0.5; cursor: not-allowed; }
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

<nav class="navbar navbar-expand-lg navbar-dark">
<div class="container">
<a class="navbar-brand" href="dashboard.php"><img src="assets/images/logo.svg" alt="Logo" style="height: 30px; margin-right: 8px; vertical-align: middle;"> EXPENSE TRACKER</a>
<div class="navbar-nav ms-auto">
<a class="nav-link" href="dashboard.php">DASHBOARD</a>
<a class="nav-link" href="view_expense.php">VIEW ALL</a>
<a class="nav-link" href="edit_profile.php">👤 PROFILE</a>
<a class="nav-link" href="logout.php">LOGOUT</a>
</div>
</div>
</nav>

<div class="container mt-4">
<div class="row justify-content-center">
<div class="col-md-7">
<div class="card fade-in">
<div class="card-header">
<h3>➕ ADD EXPENSE</h3>
</div>
<div class="card-body">

<?php if ($message != "") { ?>
<div class="alert alert-<?php echo $msgType; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<!-- ── Receipt Scan (OCR) ─────────────────────────────── -->
<div style="border: 1px dashed var(--green-dim); border-radius: 8px; padding: 15px; margin-bottom: 20px; background: rgba(0,255,65,0.03);">
    <h5 style="letter-spacing: 2px; font-size: 0.9rem; color: var(--green);">📷 SCAN RECEIPT — AUTO FILL</h5>
    <small style="color: var(--text-secondary);">Take a photo of a paper receipt (or pick an image) and we'll extract the amount, date, merchant and category for you to review.</small>

    <div class="mt-3">
        <input type="file" id="receiptInput" accept="image/*" capture="environment" class="form-control">
    </div>
    <div class="mt-2">
        <img id="receiptPreview" alt="Receipt preview">
        <button type="button" id="scanBtn" class="btn btn-outline-success w-100" disabled>🔍 SCAN &amp; AUTO-FILL</button>
    </div>
    <div id="scanStatus" style="display:none;" class="mt-2"></div>
    <details id="rawWrap" style="display:none;">
        <summary style="color: var(--text-secondary); font-size: 0.8rem; cursor: pointer;">Extracted raw text (for review)</summary>
        <pre id="rawText"></pre>
    </details>
</div>
<!-- ── /Receipt Scan ──────────────────────────────────── -->

<form method="POST">
<?php echo Security::csrfField(); ?>
<div class="mb-3">
<label>Title</label>
<input type="text" name="title" class="form-control" placeholder="Expense title" required maxlength="255">
</div>
<div class="mb-3">
<label>Amount (₹)</label>
<input type="number" step="0.01" min="0.01" max="99999999.99" name="amount" class="form-control" placeholder="0.00" required>
</div>
<div class="mb-3">
<label>Category</label>
<select name="category" class="form-control" required>
<option value="">Select Category</option>
<option>Food</option>
<option>Travel</option>
<option>Shopping</option>
<option>Bills</option>
<option>Others</option>
</select>
</div>
<div class="mb-3">
<label>Date</label>
<input type="date" name="expense_date" class="form-control" required max="<?php echo date('Y-m-d', strtotime('+1 year')); ?>">
</div>
<div class="mb-3">
<label>Bank Account <span style="color: var(--text-secondary);">(optional)</span></label>
<select name="bank_account_id" class="form-control">
<option value="">No bank account (cash / other)</option>
<?php foreach ($bank_accounts as $ba) { ?>
<option value="<?php echo (int) $ba['id']; ?>">
<?php echo htmlspecialchars(Banking::displayName($ba) . ' · ' . $ba['bank_name'] . ' ' . Banking::maskAccount($ba['account_number']) . ' · ₹' . Banking::money($ba['current_balance'])); ?>
</option>
<?php } ?>
</select>
<small style="color: var(--text-secondary);">The selected account balance will decrease by this expense.</small>
</div>
<div class="mb-3">
<label>Description</label>
<textarea name="description" class="form-control" rows="3" placeholder="Optional description" maxlength="1000"></textarea>
</div>
<div class="d-flex gap-2">
<button class="btn btn-success" name="save">💾 SAVE EXPENSE</button>
<a href="dashboard.php" class="btn btn-secondary">← BACK</a>
</div>
</form>
</div>
</div>
</div>
</div>
</div>

<script>
// ── Receipt scanning (OCR) ──────────────────────────────────────
(function () {
    const input = document.getElementById('receiptInput');
    const preview = document.getElementById('receiptPreview');
    const scanBtn = document.getElementById('scanBtn');
    const status = document.getElementById('scanStatus');
    const rawWrap = document.getElementById('rawWrap');
    const rawText = document.getElementById('rawText');
    const csrfToken = (document.querySelector('input[name="_csrf"]') || {}).value || '';
    let selectedFile = null;
    let busy = false;

    function setStatus(type, html) {
        status.style.display = 'block';
        status.className = 'alert alert-' + type;
        status.innerHTML = html;
    }

    function field(name) { return document.querySelector('[name="' + name + '"]'); }

    function setField(name, value) {
        const el = field(name);
        if (!el || value === null || value === undefined || value === '') return false;
        el.value = value;
        el.classList.remove('scan-flash');
        void el.offsetWidth;          // restart animation
        el.classList.add('scan-flash');
        return true;
    }

    // Client-side preview via FileReader (CSP-safe data: URL) + downscale/compress
    function readAndCompress(file, maxDim, quality) {
        return new Promise(function (resolve, reject) {
            const reader = new FileReader();
            reader.onerror = function () { reject(new Error('Could not read the selected file.')); };
            reader.onload = function () {
                const img = new Image();
                img.onerror = function () { reject(new Error('Not a valid image file.')); };
                img.onload = function () {
                    let w = img.width, h = img.height;
                    if (w > maxDim || h > maxDim) {
                        const scale = maxDim / Math.max(w, h);
                        w = Math.round(w * scale); h = Math.round(h * scale);
                    }
                    const canvas = document.createElement('canvas');
                    canvas.width = w; canvas.height = h;
                    canvas.getContext('2d').drawImage(img, 0, 0, w, h);
                    canvas.toBlob(function (blob) { resolve({ blob: blob, dataUrl: reader.result }); }, 'image/jpeg', quality);
                };
                img.src = reader.result;
            };
            reader.readAsDataURL(file);
        });
    }

    input.addEventListener('change', function () {
        rawWrap.style.display = 'none';
        const file = this.files && this.files[0];
        if (!file) {
            selectedFile = null;
            scanBtn.disabled = true;
            preview.style.display = 'none';
            return;
        }
        if (!file.type.startsWith('image/')) {
            selectedFile = null;
            scanBtn.disabled = true;
            preview.style.display = 'none';
            setStatus('danger', '❌ That is not an image. Please choose a JPG or PNG receipt photo.');
            return;
        }
        selectedFile = file;
        readAndCompress(file, 1600, 0.85).then(function (out) {
            preview.src = out.dataUrl;
            preview.style.display = 'inline-block';
            scanBtn.disabled = false;
            status.style.display = 'none';
        }).catch(function (err) {
            scanBtn.disabled = true;
            setStatus('danger', '❌ ' + err.message);
        });
    });

    scanBtn.addEventListener('click', function () {
        if (busy || !selectedFile) return;
        busy = true;
        scanBtn.disabled = true;
        setStatus('info', '⏳ Scanning receipt… this usually takes 5–15 seconds.');

        // Ensure the payload stays under OCR.space's 1 MB free limit
        readAndCompress(selectedFile, 1600, 0.85)
            .then(function prepare(out) {
                if (out.blob && out.blob.size <= 950000) return out.blob;
                return readAndCompress(selectedFile, 1200, 0.6).then(function (out2) {
                    if (out2.blob && out2.blob.size <= 950000) return out2.blob;
                    return readAndCompress(selectedFile, 900, 0.4).then(function (out3) { return out3.blob; });
                });
            })
            .then(function (blob) {
                const fd = new FormData();
                fd.append('receipt', blob, 'receipt.jpg');
                return fetch('api/scan_receipt.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrfToken },
                    body: fd
                });
            })
            .then(function (resp) { return resp.json().catch(function () { return null; }); })
            .then(function (data) {
                busy = false;
                if (!data) {
                    setStatus('danger', '❌ Bad response from the server. Please try again.');
                    return;
                }
                if (data.error) {   // covers both {error} (403 CSRF) and {success:false,error}
                    setStatus('danger', '❌ ' + data.error);
                    if (data.code) {   // stale session/token: recover automatically
                        setTimeout(function () {
                            window.location.href = data.login_required ? 'login.php?expired=1' : 'add_expense.php';
                        }, 1600);
                    }
                    return;
                }
                if (!data.success) {
                    setStatus('danger', '❌ Scan failed. Please try again.');
                    return;
                }
                applyFields(data);
            })
            .catch(function (err) {
                busy = false;
                setStatus('danger', '❌ Network error while scanning: ' + err.message);
            })
            .finally(function () { scanBtn.disabled = false; });
    });

    function applyFields(data) {
        const f = data.fields || {};
        const filled = [];

        if (f.amount !== null && f.amount !== undefined) {
            if (setField('amount', Number(f.amount).toFixed(2))) filled.push('Amount ₹' + Number(f.amount).toFixed(2));
        }
        if (f.date) {
            if (setField('expense_date', f.date)) filled.push('Date ' + f.date);
        }
        if (f.merchant) {
            if (setField('title', f.merchant)) filled.push('Merchant “' + f.merchant + '”');
        }
        if (f.category) {
            const sel = field('category');
            const opt = sel && Array.prototype.some.call(sel.options, function (o) { return o.value === f.category || o.text === f.category; });
            if (sel && opt) {
                sel.value = f.category;
                sel.classList.remove('scan-flash');
                void sel.offsetWidth;
                sel.classList.add('scan-flash');
                filled.push('Category ' + f.category);
            }
        }

        if (data.raw_text) {
            rawText.textContent = data.raw_text;
            rawWrap.style.display = 'block';
        }

        const warnings = data.warnings || [];
        if (filled.length > 0) {
            let html = '✅ <strong>Scan complete.</strong> Filled: ' + filled.map(function (s) { return '<code>' + s + '</code>'; }).join(' ') +
                       '<br>Please review the values below, then press <strong>SAVE EXPENSE</strong>.';
            if (warnings.length) {
                html += '<br><span style="color:#ffc800;">⚠️ ' + warnings.join('<br>⚠️ ') + '</span>';
            }
            setStatus('success', html);
        } else {
            setStatus('warning', '⚠️ The receipt was read, but no fields could be extracted. Fill the form manually — the raw text is shown below.' +
                (warnings.length ? '<br><span style="color:#ffc800;">⚠️ ' + warnings.join('<br>⚠️ ') + '</span>' : ''));
        }
    }
})();
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>