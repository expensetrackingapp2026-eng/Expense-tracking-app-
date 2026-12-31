<?php
class SMSEngine {
    private $conn;
    private $user_id;

    private $keywords_income = ['credited', 'received', 'deposited', 'credit', 'inward', 'refund', 'cashback', 'reversed'];
    private $keywords_expense = ['debited', 'spent', 'paid', 'purchase', 'withdrawn', 'debit', 'outward', 'transfer', 'sent', 'payment'];

    private $blocked_keywords = ['otp', 'pin', 'password', 'cvv', 'atm pin', 'upi pin', 'net banking'];
    private $blocked_amounts = [0, 0.00, 1.00, 100000];

    public function __construct($conn, $user_id) {
        $this->conn = $conn;
        $this->user_id = intval($user_id);
    }

    public function validateAndProcess($sender_id, $sms_body) {
        $result = [
            'valid' => false,
            'confidence' => 0,
            'reason' => '',
            'transaction' => null
        ];

        $sender_id = trim(strtoupper($sender_id));
        $sms_body = trim($sms_body);

        if ($this->containsBlockedKeywords($sms_body)) {
            $result['reason'] = 'SMS contains sensitive keywords (OTP/PIN/password). Rejected for security.';
            return $result;
        }

        $bank = $this->validateSenderId($sender_id);
        if (!$bank) {
            $result['reason'] = 'Unknown sender ID. Not recognized as a bank SMS.';
            $result['confidence'] = 5;
            return $result;
        }

        $parsed = $this->parseSms($sms_body, $bank);
        if (!$parsed) {
            $result['reason'] = 'Could not parse transaction details from SMS.';
            $result['confidence'] = 10;
            return $result;
        }

        if (!$this->validateAmount($parsed['amount'])) {
            $result['reason'] = 'Invalid or suspicious amount detected.';
            $result['confidence'] = 15;
            return $result;
        }

        if ($this->isDuplicate($parsed)) {
            $result['reason'] = 'Duplicate transaction detected (same amount, date, and ID within 5 minutes).';
            $result['confidence'] = 5;
            return $result;
        }

        $confidence = $this->calculateConfidence($bank, $parsed, $sms_body);
        $txn_type = $this->detectTransactionType($sms_body);
        $status = ($confidence >= 80) ? 'auto_verified' : 'pending';

        $transaction = $this->saveTransaction($sender_id, $sms_body, $parsed, $txn_type, $bank, $confidence, $status);

        // High-confidence SMS are accepted without review, so their expense has
        // to be recorded right away. Previously they were only marked
        // auto_verified and never reached the expenses table (and they never
        // appeared in the pending list either, so nothing could approve them).
        if ($status === 'auto_verified') {
            $this->recordExpenseFor($transaction);
        }

        $result['valid'] = true;
        $result['confidence'] = $confidence;
        $result['transaction'] = $transaction;
        $result['reason'] = $status === 'auto_verified'
            ? 'Transaction auto-verified and added to expenses (high confidence)'
            : 'Pending verification (low confidence)';

        return $result;
    }

    private function containsBlockedKeywords($sms_body) {
        $lower = strtolower($sms_body);
        foreach ($this->blocked_keywords as $kw) {
            if (strpos($lower, $kw) !== false) return true;
        }
        return false;
    }

    private function validateSenderId($sender_id) {
        $stmt = $this->conn->prepare("SELECT * FROM bank_senders WHERE UPPER(sender_id) = ? AND is_active = 1");
        $stmt->bind_param("s", $sender_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $bank = $result->fetch_assoc();
        $stmt->close();
        return $bank;
    }

    private function parseSms($sms_body, $bank) {
        $parsed = [
            'amount' => null,
            'date' => null,
            'transaction_id' => null,
            'merchant' => null,
            'balance' => null
        ];

        if (preg_match('/' . $bank['amount_pattern'] . '/i', $sms_body, $m)) {
            $parsed['amount'] = floatval(str_replace(',', '', $m[1]));
        } else {
            return null;
        }

        if (preg_match('/' . $bank['date_pattern'] . '/i', $sms_body, $m)) {
            $date_str = str_replace('/', '-', $m[1]);
            $date = DateTime::createFromFormat('d-m-Y', $date_str);
            if (!$date) $date = DateTime::createFromFormat('d-m-y', $date_str);
            if ($date) {
                $parsed['date'] = $date->format('Y-m-d H:i:s');
            }
        }

        if ($bank['txnid_pattern'] && preg_match('/' . $bank['txnid_pattern'] . '/i', $sms_body, $m)) {
            $parsed['transaction_id'] = trim($m[1]);
        }

        if ($bank['merchant_pattern'] && preg_match('/' . $bank['merchant_pattern'] . '/i', $sms_body, $m)) {
            $parsed['merchant'] = trim($m[1]);
        }

        if ($bank['balance_pattern'] && preg_match('/' . $bank['balance_pattern'] . '/i', $sms_body, $m)) {
            $parsed['balance'] = floatval(str_replace(',', '', $m[1]));
        }

        return $parsed;
    }

    private function validateAmount($amount) {
        if ($amount === null || $amount <= 0) return false;
        if (in_array($amount, $this->blocked_amounts)) return false;
        if ($amount > 10000000) return false;
        return true;
    }

    private function isDuplicate($parsed) {
        $time_window = date('Y-m-d H:i:s', strtotime('-5 minutes'));
        $params = [$this->user_id, $parsed['amount'], $time_window];
        $types = "ids";
        $where_extra = "";

        if ($parsed['transaction_id']) {
            $where_extra = " AND transaction_id = ?";
            $params[] = $parsed['transaction_id'];
            $types .= "s";
        } elseif ($parsed['date']) {
            $where_extra = " AND transaction_date = ?";
            $params[] = $parsed['date'];
            $types .= "s";
        } else {
            return false;
        }

        $stmt = $this->conn->prepare("SELECT COUNT(*) AS cnt FROM sms_transactions WHERE user_id = ? AND amount = ? AND created_at > ? $where_extra");
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row['cnt'] > 0;
    }

    private function calculateConfidence($bank, $parsed, $sms_body) {
        $score = 0;
        $score += 30;
        if ($parsed['amount'] > 0) $score += 20;
        if ($parsed['date']) $score += 15;
        if ($parsed['transaction_id']) $score += 15;
        if ($parsed['merchant']) $score += 10;
        if ($parsed['balance']) $score += 5;

        $lower = strtolower($sms_body);
        $has_income_kw = false;
        $has_expense_kw = false;
        foreach ($this->keywords_income as $kw) {
            if (strpos($lower, $kw) !== false) { $has_income_kw = true; break; }
        }
        foreach ($this->keywords_expense as $kw) {
            if (strpos($lower, $kw) !== false) { $has_expense_kw = true; break; }
        }
        if ($has_income_kw || $has_expense_kw) $score += 5;

        return min(100, $score);
    }

    private function detectTransactionType($sms_body) {
        $lower = strtolower($sms_body);
        foreach ($this->keywords_expense as $kw) {
            if (strpos($lower, $kw) !== false) return 'expense';
        }
        foreach ($this->keywords_income as $kw) {
            if (strpos($lower, $kw) !== false) return 'income';
        }
        return 'unknown';
    }

    private function saveTransaction($sender_id, $sms_body, $parsed, $txn_type, $bank, $confidence, $status) {
        $stmt = $this->conn->prepare("INSERT INTO sms_transactions(user_id, sender_id, sms_body, amount, transaction_type, merchant, transaction_id, bank_name, transaction_date, balance, confidence_score, status, bank_sender_id) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $txn_date = $parsed['date'] ?? null;
        $merchant = $parsed['merchant'] ?? null;
        $txn_id = $parsed['transaction_id'] ?? null;
        $balance = $parsed['balance'] ?? null;
        $bank_name = $bank['bank_name'];
        $bank_sender_id = $bank['id'];
        $stmt->bind_param("issdsssssddsi",
            $this->user_id, $sender_id, $sms_body, $parsed['amount'],
            $txn_type, $merchant, $txn_id, $bank_name,
            $txn_date, $balance, $confidence, $status, $bank_sender_id
        );
        $stmt->execute();
        $id = $stmt->insert_id;
        $stmt->close();

        return $this->getTransaction($id);
    }

    private function getTransaction($id) {
        $stmt = $this->conn->prepare("SELECT * FROM sms_transactions WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $txn = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $txn;
    }

    public function getPendingTransactions() {
        $stmt = $this->conn->prepare("SELECT * FROM sms_transactions WHERE user_id = ? AND status = 'pending' ORDER BY created_at DESC");
        $stmt->bind_param("i", $this->user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $results = [];
        while ($row = $result->fetch_assoc()) {
            $results[] = $row;
        }
        $stmt->close();
        return $results;
    }

    public function verifyTransaction($id, $verified) {
        $id = intval($id);
        $status = $verified ? 'verified' : 'rejected';

        $stmt = $this->conn->prepare("UPDATE sms_transactions SET status = ?, verified_at = NOW() WHERE id = ? AND user_id = ?");
        $stmt->bind_param("sii", $status, $id, $this->user_id);
        $stmt->execute();
        $stmt->close();

        if ($verified) {
            $this->recordExpenseFor($this->getTransaction($id));
        }

        return true;
    }

    /**
     * Insert the expense that belongs to an SMS transaction.
     * Income SMS are kept in the SMS history only: the expenses table has no
     * income type, so writing them there would inflate spending totals.
     */
    private function recordExpenseFor($txn) {
        if (!$txn || (float) $txn['amount'] <= 0) return false;
        if (($txn['transaction_type'] ?? '') === 'income') return false;

        $title = ($txn['merchant'] ?: $txn['bank_name']) . ' (SMS)';
        $category = 'Others';
        $date = $this->expenseDateFrom($txn['transaction_date'] ?? null);
        $desc = 'Auto-detected from SMS. TXN ID: ' . ($txn['transaction_id'] ?: 'N/A');

        $stmt = $this->conn->prepare("INSERT INTO expenses(user_id, title, amount, category, expense_date, description) VALUES(?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("isssss", $this->user_id, $title, $txn['amount'], $category, $date, $desc);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool) $ok;
    }

    /** Bank SMS dates arrive as d-m-Y, d/m/Y or Y-m-d; normalise to Y-m-d. */
    private function expenseDateFrom($raw) {
        $raw = trim((string) $raw);
        if ($raw === '') return date('Y-m-d');

        $candidate = substr($raw, 0, 10);
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y'] as $format) {
            $d = DateTime::createFromFormat('!' . $format, $candidate);
            if ($d && $d->format($format) === $candidate) {
                return $d->format('Y-m-d');
            }
        }
        $ts = strtotime($raw);
        return $ts ? date('Y-m-d', $ts) : date('Y-m-d');
    }

    public function getStats() {
        $stats = ['total' => 0, 'pending' => 0, 'verified' => 0, 'auto_verified' => 0, 'rejected' => 0];

        $statuses = ['total' => null, 'pending' => 'pending', 'verified' => "verified','auto_verified", 'auto_verified' => 'auto_verified', 'rejected' => 'rejected'];

        foreach ($statuses as $key => $status_val) {
            if ($status_val === null) {
                $stmt = $this->conn->prepare("SELECT COUNT(*) AS c FROM sms_transactions WHERE user_id = ?");
                $stmt->bind_param("i", $this->user_id);
            } else {
                if ($key === 'verified') {
                    $sql = "SELECT COUNT(*) AS c FROM sms_transactions WHERE user_id = ? AND status IN ('verified','auto_verified')";
                    $stmt = $this->conn->prepare($sql);
                    $stmt->bind_param("i", $this->user_id);
                } else {
                    $sql = "SELECT COUNT(*) AS c FROM sms_transactions WHERE user_id = ? AND status = ?";
                    $stmt = $this->conn->prepare($sql);
                    $stmt->bind_param("is", $this->user_id, $status_val);
                }
            }
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stats[$key] = $row['c'];
            $stmt->close();
        }

        return $stats;
    }
}
?>