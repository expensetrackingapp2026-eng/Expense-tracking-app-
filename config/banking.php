<?php
/**
 * Bank Account Management — domain logic.
 *
 * Money model
 *   bank_accounts.current_balance = opening_balance + credits − debits
 *   Every change to current_balance also writes a bank_transactions row with
 *   the resulting balance (balance_after) for a complete audit trail.
 *
 * Integration with expenses / incomes
 *   expenses.bank_account_id and incomes.bank_account_id keep the link.
 *   bank_transactions(source_type, source_id) is UNIQUE, so one expense can
 *   never be deducted twice. Editing or deleting an expense/income reverses the
 *   old ledger effect first, then applies the new one.
 *
 * Security
 *   * No internet banking password, ATM PIN, CVV or OTP is ever accepted or
 *     stored. Only account identifiers typed in by the user are kept.
 *   * Every query is a prepared statement and every lookup is scoped to the
 *     signed-in user.
 *   * Account numbers are masked in the dashboard.
 *
 * Future RBI Account Aggregator integration
 *   provider_type = 'manual' marks user-entered accounts. A future AA
 *   connector can add rows with provider_type = 'account_aggregator',
 *   external_account_ref and last_synced_at without changing the ledger.
 *   No real bank connection is simulated here.
 */
if (!defined('SECURITY_INCLUDED')) { die('Direct access not allowed.'); }

class Banking {

    const TYPES = ['Savings', 'Current', 'Salary', 'Other'];

    /** Popular Indian banks for the bank-name dropdown. "Other" lets the user type any name. */
    const BANKS = [
        'State Bank of India',
        'HDFC Bank',
        'ICICI Bank',
        'Axis Bank',
        'Kotak Mahindra Bank',
        'Punjab National Bank',
        'Bank of Baroda',
        'Canara Bank',
        'Union Bank of India',
        'Bank of India',
        'Central Bank of India',
        'Indian Bank',
        'IDBI Bank',
        'Yes Bank',
        'IndusInd Bank',
        'Federal Bank',
    ];

    /** Short logo text for a bank (HDFC, SBI, ...). Falls back to initials. */
    public static function bankCode($bank_name) {
        static $codes = [
            'State Bank of India' => 'SBI',
            'HDFC Bank' => 'HDFC',
            'ICICI Bank' => 'ICICI',
            'Axis Bank' => 'AXIS',
            'Kotak Mahindra Bank' => 'KOTAK',
            'Punjab National Bank' => 'PNB',
            'Bank of Baroda' => 'BOB',
            'Canara Bank' => 'CANARA',
            'Union Bank of India' => 'UNION',
            'Bank of India' => 'BOI',
            'Central Bank of India' => 'CBI',
            'Indian Bank' => 'INDIAN',
            'IDBI Bank' => 'IDBI',
            'Yes Bank' => 'YES',
            'IndusInd Bank' => 'INDUS',
            'Federal Bank' => 'FEDERAL',
        ];
        $name = trim((string) $bank_name);
        if (isset($codes[$name])) return $codes[$name];
        $words = preg_split('/\s+/', $name);
        $out = '';
        foreach ($words as $w) {
            if ($w === '') continue;
            $out .= mb_strtoupper(mb_substr($w, 0, 1));
            if (mb_strlen($out) >= 4) break;
        }
        return $out !== '' ? $out : 'BANK';
    }

    // ── Validation ──────────────────────────────────────────────────

    /** Indian IFSC: 4 letters, 0, 6 alphanumeric (e.g. HDFC0001234). */
    public static function validateIfsc($code) {
        $code = strtoupper(preg_replace('/\s+/', '', (string) $code));
        return preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $code) ? $code : false;
    }

    /** Account number: 8 to 18 digits (spaces and dashes are ignored). */
    public static function validateAccountNumber($number) {
        $number = preg_replace('/[\s\-]/', '', (string) $number);
        return preg_match('/^[0-9]{8,18}$/', $number) ? $number : false;
    }

    public static function validateAccountType($type) {
        return in_array($type, self::TYPES, true) ? $type : false;
    }

    /** Opening balance: 0 or more, up to 12 digits before the decimal. */
    public static function validateMoney($value) {
        if ($value === '' || $value === null) return 0.0;
        if (!is_scalar($value)) return false;
        $v = filter_var(trim((string) $value), FILTER_VALIDATE_FLOAT);
        if ($v === false || $v < 0 || $v > 999999999999.99) return false;
        return round((float) $v, 2);
    }

    private static function cleanText($value, $max) {
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $value));
        if ($value === '') return '';
        return mb_substr($value, 0, $max);
    }

    /**
     * Validate and normalise the add/edit form input.
     * @return array{ok:bool,data?:array,error?:string}
     */
    public static function validateInput($input) {
        $bank_name     = self::cleanText($input['bank_name'] ?? '', 100);
        $holder        = self::cleanText($input['account_holder_name'] ?? '', 100);
        $account_raw   = (string) ($input['account_number'] ?? '');
        $ifsc_raw      = (string) ($input['ifsc_code'] ?? '');
        $account_type  = self::validateAccountType((string) ($input['account_type'] ?? ''));
        $branch        = self::cleanText($input['branch_name'] ?? '', 150);
        $opening       = self::validateMoney($input['opening_balance'] ?? '');
        $nickname      = self::cleanText($input['nickname'] ?? '', 100);

        if (mb_strlen($bank_name) < 2) {
            return ['ok' => false, 'error' => 'Enter a valid bank name (at least 2 characters).'];
        }
        if (mb_strlen($holder) < 2) {
            return ['ok' => false, 'error' => 'Enter a valid account holder name (at least 2 characters).'];
        }
        $account_number = self::validateAccountNumber($account_raw);
        if ($account_number === false) {
            return ['ok' => false, 'error' => 'Account number must be 8 to 18 digits.'];
        }
        $ifsc = self::validateIfsc($ifsc_raw);
        if ($ifsc === false) {
            return ['ok' => false, 'error' => 'Enter a valid 11-character IFSC code (for example HDFC0001234).'];
        }
        if ($account_type === false) {
            return ['ok' => false, 'error' => 'Select an account type: Savings, Current, Salary or Other.'];
        }
        if (mb_strlen($branch) < 2) {
            return ['ok' => false, 'error' => 'Enter a valid branch name.'];
        }
        if ($opening === false) {
            return ['ok' => false, 'error' => 'Opening balance must be between 0 and 999,999,999,999.99.'];
        }

        return ['ok' => true, 'data' => [
            'bank_name'           => $bank_name,
            'account_holder_name' => $holder,
            'account_number'      => $account_number,
            'ifsc_code'           => $ifsc,
            'account_type'        => $account_type,
            'branch_name'         => $branch,
            'opening_balance'     => $opening,
            'nickname'            => $nickname,
        ]];
    }

    // ── Display helpers ─────────────────────────────────────────────

    /** Mask all but the last 4 digits. */
    public static function maskAccount($number) {
        $digits = preg_replace('/[^0-9]/', '', (string) $number);
        if ($digits === '') return '••••';
        return '**** **** ' . substr($digits, -4);
    }

    public static function displayName($account) {
        $nick = trim((string) ($account['nickname'] ?? ''));
        return $nick !== '' ? $nick : (string) $account['bank_name'];
    }

    public static function money($value) {
        return number_format((float) $value, 2);
    }

    public static function today() {
        return date('Y-m-d');
    }

    // ── Flash messages ──────────────────────────────────────────────

    public static function flash($message, $type = 'success') {
        $_SESSION['bank_flash'] = ['msg' => $message, 'type' => $type];
    }

    public static function takeFlash() {
        if (empty($_SESSION['bank_flash'])) return null;
        $flash = $_SESSION['bank_flash'];
        unset($_SESSION['bank_flash']);
        return $flash;
    }

    // ── Reads (always scoped to the signed-in user) ─────────────────

    public static function getAccount($conn, $user_id, $id) {
        return Security::fetchOne($conn,
            "SELECT * FROM bank_accounts WHERE id = ? AND user_id = ? LIMIT 1",
            [(int) $id, (int) $user_id], "ii");
    }

    public static function accountsForUser($conn, $user_id) {
        return Security::fetchAll($conn,
            "SELECT * FROM bank_accounts WHERE user_id = ?
              ORDER BY is_default DESC, is_active DESC, id ASC",
            [(int) $user_id], "i");
    }

    /** Active accounts (plus one optional already-linked account for edit forms). */
    public static function accountsForSelect($conn, $user_id, $include_id = 0) {
        $include_id = (int) $include_id;
        if ($include_id > 0) {
            return Security::fetchAll($conn,
                "SELECT * FROM bank_accounts WHERE user_id = ? AND (is_active = 1 OR id = ?)
                  ORDER BY is_default DESC, bank_name ASC",
                [(int) $user_id, $include_id], "ii");
        }
        return Security::fetchAll($conn,
            "SELECT * FROM bank_accounts WHERE user_id = ? AND is_active = 1
              ORDER BY is_default DESC, bank_name ASC",
            [(int) $user_id], "i");
    }

    // ── Low-level transaction helpers ───────────────────────────────

    private static function lockAccount($conn, $user_id, $id) {
        $stmt = $conn->prepare("SELECT * FROM bank_accounts WHERE id = ? AND user_id = ? FOR UPDATE");
        if (!$stmt) throw new Exception('Could not read the bank account. Please try again.');
        $uid = (int) $user_id; $aid = (int) $id;
        $stmt->bind_param("ii", $aid, $uid);
        if (!$stmt->execute()) { $stmt->close(); throw new Exception('Could not read the bank account. Please try again.'); }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    private static function setBalance($conn, $user_id, $account_id, $balance) {
        $stmt = $conn->prepare("UPDATE bank_accounts SET current_balance = ? WHERE id = ? AND user_id = ?");
        if (!$stmt) throw new Exception('Could not update the bank balance. Please try again.');
        $bal = round((float) $balance, 2);
        $aid = (int) $account_id; $uid = (int) $user_id;
        $stmt->bind_param("dii", $bal, $aid, $uid);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) throw new Exception('Could not update the bank balance. Please try again.');
    }

    private static function insertLedger($conn, $user_id, $account_id, $type, $source_type, $source_id, $amount, $balance_after, $date, $description) {
        $stmt = $conn->prepare(
            "INSERT INTO bank_transactions
                (user_id, bank_account_id, transaction_type, source_type, source_id, amount, balance_after, transaction_date, description)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) throw new Exception('Could not record the bank transaction. Please try again.');
        $uid = (int) $user_id;
        $aid = (int) $account_id;
        $sid = (int) $source_id;
        $amt = round((float) $amount, 2);
        $bal = round((float) $balance_after, 2);
        $desc = mb_substr((string) $description, 0, 255);
        $stmt->bind_param("iissiddss", $uid, $aid, $type, $source_type, $sid, $amt, $bal, $date, $desc);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) throw new Exception('Could not record the bank transaction. Please try again.');
    }

    private static function deleteLedgerRow($conn, $id) {
        $stmt = $conn->prepare("DELETE FROM bank_transactions WHERE id = ?");
        if (!$stmt) throw new Exception('Could not update the bank transaction. Please try again.');
        $id = (int) $id;
        $stmt->bind_param("i", $id);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) throw new Exception('Could not update the bank transaction. Please try again.');
    }

    // ── Add / edit / delete accounts ────────────────────────────────

    /**
     * @param array $data validated by validateInput()
     * @return array{ok:bool,id?:int,error?:string}
     */
    public static function createAccount($conn, $user_id, $data, $want_default = false) {
        $user_id = (int) $user_id;
        if (!$conn->begin_transaction()) {
            return ['ok' => false, 'error' => 'Could not save the bank account. Please try again.'];
        }
        try {
            $existing_default = Security::fetchOne($conn,
                "SELECT id FROM bank_accounts WHERE user_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1",
                [$user_id], "i");
            $is_default = ($want_default || !$existing_default) ? 1 : 0;
            if ($is_default) {
                Security::execute($conn, "UPDATE bank_accounts SET is_default = 0 WHERE user_id = ?", [$user_id], "i");
            }

            $opening = round((float) $data['opening_balance'], 2);
            $stmt = $conn->prepare(
                "INSERT INTO bank_accounts
                    (user_id, bank_name, account_holder_name, account_number, ifsc_code, account_type,
                     branch_name, opening_balance, current_balance, nickname, is_default, is_active, provider_type)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'manual')");
            if (!$stmt) throw new Exception('Could not save the bank account. Please try again.');
            $bank = $data['bank_name'];
            $holder = $data['account_holder_name'];
            $number = $data['account_number'];
            $ifsc = $data['ifsc_code'];
            $type = $data['account_type'];
            $branch = $data['branch_name'];
            $nick = $data['nickname'];
            $stmt->bind_param("issssssddsi",
                $user_id, $bank, $holder, $number, $ifsc, $type, $branch, $opening, $opening, $nick, $is_default);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new Exception('This account number is already added for your profile.');
            }
            $account_id = (int) $stmt->insert_id;
            $stmt->close();

            // Opening balance ledger entry (source_id = account id keeps it unique).
            self::insertLedger($conn, $user_id, $account_id,
                $opening < 0 ? 'debit' : 'credit', 'opening_balance', $account_id,
                abs($opening), $opening, self::today(), 'Opening balance');

            if (!$conn->commit()) throw new Exception('Could not save the bank account. Please try again.');
            return ['ok' => true, 'id' => $account_id];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[BANK] createAccount: ' . $e->getMessage());
            $safe = strpos($e->getMessage(), 'account number is already') !== false
                ? 'This account number is already added for your profile.'
                : 'Could not save the bank account. Please try again.';
            return ['ok' => false, 'error' => $safe];
        }
    }

    /**
     * Update details. A change in opening balance is applied to current_balance
     * as a delta, so recorded expenses/incomes stay accurate.
     * @return array{ok:bool,error?:string}
     */
    public static function updateAccount($conn, $user_id, $id, $data, $want_default = false, $want_active = true) {
        $user_id = (int) $user_id;
        $id = (int) $id;
        if (!$conn->begin_transaction()) {
            return ['ok' => false, 'error' => 'Could not update the bank account. Please try again.'];
        }
        try {
            $account = self::lockAccount($conn, $user_id, $id);
            if (!$account) throw new Exception('Bank account not found.');

            $is_active = $want_active ? 1 : 0;
            $is_default = ($want_default && $is_active) ? 1 : 0;
            if ($is_default) {
                Security::execute($conn, "UPDATE bank_accounts SET is_default = 0 WHERE user_id = ? AND id <> ?", [$user_id, $id], "ii");
            }

            $old_opening = (float) $account['opening_balance'];
            $new_opening = round((float) $data['opening_balance'], 2);
            $new_balance = round((float) $account['current_balance'] + ($new_opening - $old_opening), 2);

            $stmt = $conn->prepare(
                "UPDATE bank_accounts SET
                    bank_name = ?, account_holder_name = ?, account_number = ?, ifsc_code = ?, account_type = ?,
                    branch_name = ?, opening_balance = ?, current_balance = ?, nickname = ?,
                    is_default = ?, is_active = ?
                 WHERE id = ? AND user_id = ?");
            if (!$stmt) throw new Exception('Could not update the bank account. Please try again.');
            $bank = $data['bank_name'];
            $holder = $data['account_holder_name'];
            $number = $data['account_number'];
            $ifsc = $data['ifsc_code'];
            $type = $data['account_type'];
            $branch = $data['branch_name'];
            $nick = $data['nickname'];
            $stmt->bind_param("ssssssddsiiii",
                $bank, $holder, $number, $ifsc, $type, $branch, $new_opening, $new_balance, $nick,
                $is_default, $is_active, $id, $user_id);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new Exception('This account number is already added for your profile.');
            }
            $stmt->close();

            // Keep the opening balance ledger row in sync.
            // Check that the row exists first: MySQL reports 0 affected rows when
            // the new values equal the old ones, so affected_rows cannot be used
            // to detect a missing row (that caused a duplicate-key failure on edit).
            $open_row = Security::fetchOne($conn,
                "SELECT id FROM bank_transactions
                  WHERE source_type = 'opening_balance' AND source_id = ? AND bank_account_id = ? AND user_id = ? LIMIT 1",
                [$id, $id, $user_id], "iii");
            $open_type = $new_opening < 0 ? 'debit' : 'credit';
            $open_amt = abs($new_opening);
            if ($open_row) {
                $stmt = $conn->prepare(
                    "UPDATE bank_transactions SET transaction_type = ?, amount = ?, balance_after = ?, transaction_date = ?
                      WHERE id = ? AND user_id = ?");
                if (!$stmt) throw new Exception('Could not update the opening balance entry.');
                $today = self::today();
                $open_id = (int) $open_row['id'];
                $stmt->bind_param("sddsii", $open_type, $open_amt, $new_opening, $today, $open_id, $user_id);
                if (!$stmt->execute()) { $stmt->close(); throw new Exception('Could not update the opening balance entry.'); }
                $stmt->close();
            } else {
                // Opening row missing (older data) — create it.
                self::insertLedger($conn, $user_id, $id, $open_type, 'opening_balance', $id,
                    $open_amt, $new_opening, self::today(), 'Opening balance');
            }

            if (!$is_default) {
                self::ensureDefault($conn, $user_id);
            }

            if (!$conn->commit()) throw new Exception('Could not update the bank account. Please try again.');
            return ['ok' => true];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[BANK] updateAccount: ' . $e->getMessage());
            $safe = strpos($e->getMessage(), 'already added') !== false
                ? 'This account number is already added for your profile.'
                : (strpos($e->getMessage(), 'not found') !== false
                    ? 'Bank account not found.'
                    : 'Could not update the bank account. Please try again.');
            return ['ok' => false, 'error' => $safe];
        }
    }

    /** Give the user a default account if an active account exists but none is default. */
    private static function ensureDefault($conn, $user_id) {
        $default = Security::fetchOne($conn,
            "SELECT id FROM bank_accounts WHERE user_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1",
            [(int) $user_id], "i");
        if ($default) return;
        $next = Security::fetchOne($conn,
            "SELECT id FROM bank_accounts WHERE user_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1",
            [(int) $user_id], "i");
        if ($next) {
            Security::execute($conn, "UPDATE bank_accounts SET is_default = 1 WHERE id = ? AND user_id = ?",
                [(int) $next['id'], (int) $user_id], "ii");
        }
    }

    /**
     * Delete an account safely. Accounts that have linked expenses/incomes are
     * refused (the user can deactivate them instead) so the ledger never loses
     * its history.
     * @return array{ok:bool,error?:string}
     */
    public static function deleteAccount($conn, $user_id, $id) {
        $user_id = (int) $user_id;
        $id = (int) $id;
        if (!$conn->begin_transaction()) {
            return ['ok' => false, 'error' => 'Could not delete the bank account. Please try again.'];
        }
        try {
            $account = self::lockAccount($conn, $user_id, $id);
            if (!$account) throw new Exception('Bank account not found.');

            $linked = Security::fetchOne($conn,
                "SELECT COUNT(*) AS c FROM bank_transactions
                  WHERE bank_account_id = ? AND user_id = ? AND source_type IN ('expense', 'income')",
                [$id, $user_id], "ii");
            $count = (int) ($linked['c'] ?? 0);
            if ($count === 0) {
                $e = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM expenses WHERE bank_account_id = ? AND user_id = ?", [$id, $user_id], "ii");
                $i = Security::fetchOne($conn, "SELECT COUNT(*) AS c FROM incomes WHERE bank_account_id = ? AND user_id = ?", [$id, $user_id], "ii");
                $count = (int) ($e['c'] ?? 0) + (int) ($i['c'] ?? 0);
            }
            if ($count > 0) {
                $conn->rollback();
                return ['ok' => false, 'error' => "This account has {$count} linked transaction(s). Deactivate it instead of deleting."];
            }

            if (Security::execute($conn, "DELETE FROM bank_accounts WHERE id = ? AND user_id = ?", [$id, $user_id], "ii") === false) {
                throw new Exception('Could not delete the bank account. Please try again.');
            }
            self::ensureDefault($conn, $user_id);
            if (!$conn->commit()) throw new Exception('Could not delete the bank account. Please try again.');
            return ['ok' => true];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[BANK] deleteAccount: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not delete the bank account. Please try again.'];
        }
    }

    /** @return array{ok:bool,error?:string} */
    public static function setDefault($conn, $user_id, $id) {
        $user_id = (int) $user_id;
        $id = (int) $id;
        $account = self::getAccount($conn, $user_id, $id);
        if (!$account) return ['ok' => false, 'error' => 'Bank account not found.'];
        if (!(int) $account['is_active']) {
            return ['ok' => false, 'error' => 'Activate the account before making it the default.'];
        }
        if (!$conn->begin_transaction()) {
            return ['ok' => false, 'error' => 'Could not set the default account.'];
        }
        try {
            if (Security::execute($conn, "UPDATE bank_accounts SET is_default = 0 WHERE user_id = ?", [$user_id], "i") === false) {
                throw new Exception('update failed');
            }
            if (Security::execute($conn, "UPDATE bank_accounts SET is_default = 1 WHERE id = ? AND user_id = ?", [$id, $user_id], "ii") === false) {
                throw new Exception('update failed');
            }
            if (!$conn->commit()) throw new Exception('commit failed');
            return ['ok' => true];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[BANK] setDefault: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not set the default account.'];
        }
    }

    /** @return array{ok:bool,is_active?:int,error?:string} */
    public static function toggleActive($conn, $user_id, $id) {
        $user_id = (int) $user_id;
        $id = (int) $id;
        $account = self::getAccount($conn, $user_id, $id);
        if (!$account) return ['ok' => false, 'error' => 'Bank account not found.'];

        $new_active = (int) $account['is_active'] ? 0 : 1;
        if ($new_active === 0) {
            $ok = Security::execute($conn,
                "UPDATE bank_accounts SET is_active = 0, is_default = 0 WHERE id = ? AND user_id = ?",
                [$id, $user_id], "ii");
        } else {
            $ok = Security::execute($conn,
                "UPDATE bank_accounts SET is_active = 1 WHERE id = ? AND user_id = ?",
                [$id, $user_id], "ii");
        }
        if ($ok === false) return ['ok' => false, 'error' => 'Could not change the account status.'];
        self::ensureDefault($conn, $user_id);
        return ['ok' => true, 'is_active' => $new_active];
    }

    // ── Expense / income integration ────────────────────────────────

    /**
     * Apply (or re-apply) the bank effect of one expense or income.
     * Reverses any previous ledger row for the same source first, so calling
     * this twice can never double-deduct.
     *
     * @param string $source_type 'expense' (debit) or 'income' (credit)
     * @param int|null $account_id null removes the bank link and reverses the old effect
     * @return array{ok:bool,error?:string}
     */
    public static function syncTransaction($conn, $user_id, $source_type, $source_id, $account_id, $amount, $date, $description = '') {
        $user_id = (int) $user_id;
        $source_id = (int) $source_id;
        if (!in_array($source_type, ['expense', 'income'], true)) {
            return ['ok' => false, 'error' => 'Invalid transaction type.'];
        }
        $amount = round((float) $amount, 2);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Invalid amount.'];
        $account_id = $account_id ? (int) $account_id : null;
        $direction = $source_type === 'expense' ? 'debit' : 'credit';
        $valid_date = Security::validateDate((string) $date);
        $date = $valid_date ?: self::today();
        $description = mb_substr(trim((string) $description), 0, 250);

        if (!$conn->begin_transaction()) {
            return ['ok' => false, 'error' => 'Could not update the bank balance. Please try again.'];
        }
        try {
            $stmt = $conn->prepare("SELECT * FROM bank_transactions WHERE source_type = ? AND source_id = ? FOR UPDATE");
            if (!$stmt) throw new Exception('Could not read the bank transaction.');
            $stmt->bind_param("si", $source_type, $source_id);
            if (!$stmt->execute()) { $stmt->close(); throw new Exception('Could not read the bank transaction.'); }
            $old = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            // 1) Reverse the previous effect (safe for edits, prevents double deduction).
            if ($old) {
                $old_acc = self::lockAccount($conn, $user_id, (int) $old['bank_account_id']);
                if (!$old_acc) throw new Exception('The linked bank account no longer exists.');
                $restored = (float) $old_acc['current_balance']
                    + ($old['transaction_type'] === 'debit' ? (float) $old['amount'] : -(float) $old['amount']);
                self::setBalance($conn, $user_id, (int) $old_acc['id'], $restored);
                self::deleteLedgerRow($conn, (int) $old['id']);
            }

            // 2) Apply the new effect.
            if ($account_id !== null) {
                $acc = self::lockAccount($conn, $user_id, $account_id);
                if (!$acc) throw new Exception('Selected bank account was not found.');
                $same_account = $old && (int) $old['bank_account_id'] === $account_id;
                if (!(int) $acc['is_active'] && !$same_account) {
                    throw new Exception('Selected bank account is inactive. Choose an active account.');
                }
                $new_balance = round((float) $acc['current_balance'] + ($direction === 'credit' ? $amount : -$amount), 2);
                self::setBalance($conn, $user_id, $account_id, $new_balance);
                self::insertLedger($conn, $user_id, $account_id, $direction, $source_type, $source_id,
                    $amount, $new_balance, $date, $description);
            }

            if (!$conn->commit()) throw new Exception('Could not update the bank balance. Please try again.');
            return ['ok' => true];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[BANK] syncTransaction: ' . $e->getMessage());
            $safe = 'Could not update the bank balance. Please try again.';
            if (strpos($e->getMessage(), 'inactive') !== false) $safe = $e->getMessage();
            elseif (strpos($e->getMessage(), 'not found') !== false) $safe = 'Selected bank account was not found.';
            return ['ok' => false, 'error' => $safe];
        }
    }

    /**
     * Reverse and remove the bank effect when an expense/income is deleted.
     * @return array{ok:bool,error?:string}
     */
    public static function deleteTransaction($conn, $user_id, $source_type, $source_id) {
        $user_id = (int) $user_id;
        $source_id = (int) $source_id;
        if (!in_array($source_type, ['expense', 'income'], true)) {
            return ['ok' => false, 'error' => 'Invalid transaction type.'];
        }
        if (!$conn->begin_transaction()) {
            return ['ok' => false, 'error' => 'Could not update the bank balance. Please try again.'];
        }
        try {
            $stmt = $conn->prepare("SELECT * FROM bank_transactions WHERE source_type = ? AND source_id = ? FOR UPDATE");
            if (!$stmt) throw new Exception('read failed');
            $stmt->bind_param("si", $source_type, $source_id);
            if (!$stmt->execute()) { $stmt->close(); throw new Exception('read failed'); }
            $old = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($old) {
                $acc = self::lockAccount($conn, $user_id, (int) $old['bank_account_id']);
                if ($acc) {
                    $restored = (float) $acc['current_balance']
                        + ($old['transaction_type'] === 'debit' ? (float) $old['amount'] : -(float) $old['amount']);
                    self::setBalance($conn, $user_id, (int) $acc['id'], $restored);
                }
                self::deleteLedgerRow($conn, (int) $old['id']);
            }
            if (!$conn->commit()) throw new Exception('commit failed');
            return ['ok' => true];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[BANK] deleteTransaction: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not update the bank balance. Please try again.'];
        }
    }

    /**
     * Validate a posted bank_account_id for the signed-in user.
     * An empty value means "no bank account" (null).
     * @param int $allow_id an existing linked account that may be inactive (edit forms)
     * @return array{ok:bool,id:?int,error?:string}
     */
    public static function parsePostedAccount($conn, $user_id, $raw, $allow_id = 0) {
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === '0') return ['ok' => true, 'id' => null];
        $id = Security::validateInt($raw);
        if (!$id) return ['ok' => false, 'id' => null, 'error' => 'Select a valid bank account.'];
        $account = self::getAccount($conn, $user_id, $id);
        if (!$account) return ['ok' => false, 'id' => null, 'error' => 'Selected bank account was not found.'];
        if (!(int) $account['is_active'] && (int) $allow_id !== $id) {
            return ['ok' => false, 'id' => null, 'error' => 'Selected bank account is inactive. Choose an active account.'];
        }
        return ['ok' => true, 'id' => $id];
    }
}
