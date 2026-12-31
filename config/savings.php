<?php
/**
 * Piggy Bank — locked savings domain logic.
 *
 * Money model
 *   income − expenses          = balance shown on the dashboard
 *   SUM(goals.saved_amount)    = money currently held in piggy banks
 *   available balance          = income − expenses − SUM(saved_amount)
 *
 * Deposits never create expense rows, so reports and budgets stay untouched.
 * Every balance change goes through deposit()/withdraw(), which run inside a
 * MySQL transaction with a per-user row lock (`SELECT ... FOR UPDATE`), so two
 * concurrent requests can never spend the same rupee twice.
 *
 * A goal unlocks only when saved_amount reaches target_amount; from then on the
 * user may withdraw any amount up to the saved balance (status stays
 * "completed", even after a partial withdrawal).
 */
if (!defined('SECURITY_INCLUDED')) { die('Direct access not allowed.'); }

class Savings {

    /** Float comparisons: anything below half a paisa is equal. */
    const EPS = 0.005;

    public static function categories() {
        return ['Gadget', 'Travel', 'Education', 'Emergency', 'Home', 'Vehicle', 'Wedding', 'Gift', 'Other'];
    }

    /** Allow-listed icons — the emoji is never taken from user input. */
    public static function icons() {
        return [
            'piggy'     => '🐷',
            'phone'     => '📱',
            'laptop'    => '💻',
            'bike'      => '🏍️',
            'shield'    => '🛡️',
            'plane'     => '✈️',
            'cap'       => '🎓',
            'home'      => '🏠',
            'gift'      => '🎁',
            'ring'      => '💍',
            'car'       => '🚗',
            'briefcase' => '💼',
        ];
    }

    public static function iconEmoji($key) {
        $icons = self::icons();
        return $icons[$key] ?? $icons['piggy'];
    }

    public static function validateCategory($category) {
        return in_array($category, self::categories(), true) ? $category : false;
    }

    public static function validateIcon($icon) {
        return array_key_exists($icon, self::icons()) ? $icon : false;
    }

    public static function money($value) {
        return number_format((float) $value, 2);
    }

    public static function percent($saved, $target) {
        if ((float) $target <= 0) return 0.0;
        return min(100, max(0, ((float) $saved / (float) $target) * 100));
    }

    // ── Balances ────────────────────────────────────────────────────

    /** All-time money: income − expenses − everything held in piggy banks. */
    public static function availableBalance($conn, $user_id) {
        $income  = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ?", [$user_id], "i");
        $expense = Security::fetchOne($conn, "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ?", [$user_id], "i");
        $saved   = self::totalSaved($conn, $user_id);
        return round((float) $income['t'] - (float) $expense['t'] - $saved, 2);
    }

    public static function totalSaved($conn, $user_id) {
        $row = Security::fetchOne($conn,
            "SELECT COALESCE(SUM(saved_amount),0) AS t FROM savings_goals WHERE user_id = ?", [$user_id], "i");
        return round((float) $row['t'], 2);
    }

    /** Dashboard numbers for the piggy bank. */
    public static function summary($conn, $user_id) {
        $goals = Security::fetchAll($conn, "SELECT * FROM savings_goals WHERE user_id = ?", [$user_id], "i");

        $summary = [
            'goals' => count($goals),
            'active' => 0,
            'completed' => 0,
            'total_saved' => 0.0,
            'locked' => 0.0,
            'deposited' => 0.0,
            'withdrawn' => 0.0,
            'target_total' => 0.0,
            'progress' => 0.0,
        ];

        foreach ($goals as $g) {
            $summary['total_saved'] += (float) $g['saved_amount'];
            $summary['target_total'] += (float) $g['target_amount'];
            if ($g['status'] === 'completed') {
                $summary['completed']++;
            } else {
                $summary['active']++;
                $summary['locked'] += (float) $g['saved_amount'];
            }
        }

        $flows = Security::fetchOne($conn,
            "SELECT
                COALESCE(SUM(CASE WHEN transaction_type = 'deposit' THEN amount END),0) AS deposited,
                COALESCE(SUM(CASE WHEN transaction_type = 'withdrawal' THEN amount END),0) AS withdrawn
             FROM savings_transactions WHERE user_id = ?", [$user_id], "i");

        $summary['deposited'] = round((float) $flows['deposited'], 2);
        $summary['withdrawn'] = round((float) $flows['withdrawn'], 2);
        $summary['total_saved'] = round($summary['total_saved'], 2);
        $summary['locked'] = round($summary['locked'], 2);
        $summary['progress'] = self::percent($summary['total_saved'], $summary['target_total']);

        return $summary;
    }

    // ── Goals ───────────────────────────────────────────────────────

    public static function getGoal($conn, $user_id, $goal_id) {
        return Security::fetchOne($conn,
            "SELECT * FROM savings_goals WHERE id = ? AND user_id = ?", [$goal_id, $user_id], "ii");
    }

    /** Filtered + sorted goal list for the piggy bank dashboard. */
    public static function goals($conn, $user_id, $q = '', $status = 'all', $sort = 'newest') {
        $where = "user_id = ?";
        $params = [$user_id];
        $types = "i";

        if ($q !== '') {
            $where .= " AND (goal_name LIKE ? OR description LIKE ? OR category LIKE ?)";
            $like = '%' . $q . '%';
            $params[] = $like; $params[] = $like; $params[] = $like;
            $types .= "sss";
        }
        if ($status === 'active' || $status === 'completed') {
            $where .= " AND status = ?";
            $params[] = $status;
            $types .= "s";
        }

        $order = "created_at DESC, id DESC";
        switch ($sort) {
            case 'oldest':     $order = "created_at ASC, id ASC"; break;
            case 'progress':   $order = "(saved_amount / NULLIF(target_amount,0)) DESC"; break;
            case 'remaining':  $order = "(target_amount - saved_amount) ASC"; break;
            case 'target':     $order = "target_amount DESC"; break;
            case 'date':       $order = "target_date IS NULL, target_date ASC"; break;
            case 'name':       $order = "goal_name ASC"; break;
        }

        return Security::fetchAll($conn, "SELECT * FROM savings_goals WHERE $where ORDER BY $order", $params, $types);
    }

    /** Search / filter / page through the savings ledger. */
    public static function transactions($conn, $user_id, $filters = [], $limit = 100) {
        $where = "t.user_id = ?";
        $params = [$user_id];
        $types = "i";

        if (!empty($filters['goal_id'])) {
            $where .= " AND t.goal_id = ?";
            $params[] = (int) $filters['goal_id'];
            $types .= "i";
        }
        if (!empty($filters['type']) && in_array($filters['type'], ['deposit', 'withdrawal'], true)) {
            $where .= " AND t.transaction_type = ?";
            $params[] = $filters['type'];
            $types .= "s";
        }
        if (!empty($filters['from'])) {
            $where .= " AND DATE(t.transaction_date) >= ?";
            $params[] = $filters['from'];
            $types .= "s";
        }
        if (!empty($filters['to'])) {
            $where .= " AND DATE(t.transaction_date) <= ?";
            $params[] = $filters['to'];
            $types .= "s";
        }

        $limit = max(1, min(500, (int) $limit));

        return Security::fetchAll($conn,
            "SELECT t.*, g.goal_name, g.icon, g.status AS goal_status
               FROM savings_transactions t
               JOIN savings_goals g ON g.id = t.goal_id
              WHERE $where
              ORDER BY t.transaction_date DESC, t.id DESC
              LIMIT $limit",
            $params, $types);
    }

    // ── Money movement ──────────────────────────────────────────────

    /**
     * Deposit into a goal.
     * @return array{ok:bool,error?:string,duplicate?:bool,goal_id?:int,balance_after?:float,completed?:bool}
     */
    public static function deposit($conn, $user_id, $goal_id, $amount, $request_id = null, $note = '') {
        $amount = round((float) $amount, 2);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Enter a deposit amount greater than zero.'];
        if ($amount > 99999999.99) return ['ok' => false, 'error' => 'That amount is too large.'];

        try {
            $conn->begin_transaction();

            // Serialise every money movement for this user.
            Security::fetchOne($conn, "SELECT id FROM users WHERE id = ? FOR UPDATE", [$user_id], "i");

            if ($request_id) {
                $seen = Security::fetchOne($conn,
                    "SELECT id, goal_id FROM savings_transactions WHERE request_id = ? LIMIT 1", [$request_id], "s");
                if ($seen) {
                    $conn->commit();
                    return ['ok' => true, 'duplicate' => true, 'goal_id' => (int) $seen['goal_id']];
                }
            }

            $goal = Security::fetchOne($conn,
                "SELECT * FROM savings_goals WHERE id = ? AND user_id = ? FOR UPDATE", [$goal_id, $user_id], "ii");
            if (!$goal) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'Savings goal not found.'];
            }
            if ($goal['status'] !== 'active') {
                $conn->rollback();
                return ['ok' => false, 'error' => 'This goal is already completed. You can withdraw from it.'];
            }

            $saved = (float) $goal['saved_amount'];
            $target = (float) $goal['target_amount'];
            $remaining = round($target - $saved, 2);

            if ($amount - $remaining > self::EPS) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'You can add at most ₹' . self::money($remaining) . ' to complete this goal.'];
            }

            $available = self::availableBalance($conn, $user_id);
            if ($amount - $available > self::EPS) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'Insufficient available balance. You can add up to ₹' . self::money(max(0, $available)) . '.'];
            }

            $new_saved = round($saved + $amount, 2);
            $completed = ($new_saved + self::EPS) >= $target;

            $txn_id = Security::insert($conn,
                "INSERT INTO savings_transactions
                    (user_id, goal_id, transaction_type, amount, balance_after, description, request_id)
                 VALUES (?, ?, 'deposit', ?, ?, ?, ?)",
                [$user_id, $goal_id, $amount, $new_saved, $note !== '' ? $note : null, $request_id ?: null],
                "iiddss");

            if (!$txn_id) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'Could not record the deposit. Please try again.'];
            }

            $updated = Security::execute($conn,
                "UPDATE savings_goals
                    SET saved_amount = ?, status = ?, completed_at = ?
                  WHERE id = ? AND user_id = ?",
                [$new_saved, $completed ? 'completed' : 'active',
                 $completed ? date('Y-m-d H:i:s') : null, $goal_id, $user_id],
                "dssii");
            if ($updated === false) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'Could not update the goal. Please try again.'];
            }

            $conn->commit();

            return ['ok' => true, 'goal_id' => (int) $goal_id, 'balance_after' => $new_saved,
                    'completed' => $completed, 'txn_id' => (int) $txn_id];
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('[SAVINGS DEPOSIT] ' . $e->getMessage());
            return ['ok' => false, 'error' => 'The deposit could not be completed. Nothing was deducted.'];
        }
    }

    /**
     * Withdraw from a COMPLETED goal only. Partial withdrawals keep the goal
     * completed and reduce saved_amount (and therefore free up balance).
     */
    public static function withdraw($conn, $user_id, $goal_id, $amount, $request_id = null, $note = '') {
        $amount = round((float) $amount, 2);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Enter a withdrawal amount greater than zero.'];

        try {
            $conn->begin_transaction();
            Security::fetchOne($conn, "SELECT id FROM users WHERE id = ? FOR UPDATE", [$user_id], "i");

            if ($request_id) {
                $seen = Security::fetchOne($conn,
                    "SELECT id, goal_id FROM savings_transactions WHERE request_id = ? LIMIT 1", [$request_id], "s");
                if ($seen) {
                    $conn->commit();
                    return ['ok' => true, 'duplicate' => true, 'goal_id' => (int) $seen['goal_id']];
                }
            }

            $goal = Security::fetchOne($conn,
                "SELECT * FROM savings_goals WHERE id = ? AND user_id = ? FOR UPDATE", [$goal_id, $user_id], "ii");
            if (!$goal) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'Savings goal not found.'];
            }

            // The locked rule, enforced server-side: never trust the UI.
            if ($goal['status'] !== 'completed') {
                $remaining = round((float) $goal['target_amount'] - (float) $goal['saved_amount'], 2);
                $conn->rollback();
                return ['ok' => false, 'locked' => true,
                        'error' => 'This goal is still locked. Add ₹' . self::money(max(0, $remaining)) .
                                   ' more to reach 100% and unlock withdrawals.'];
            }

            $saved = (float) $goal['saved_amount'];
            if ($amount - $saved > self::EPS) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'You can withdraw at most ₹' . self::money($saved) . ' from this goal.'];
            }

            $new_saved = round($saved - $amount, 2);

            $txn_id = Security::insert($conn,
                "INSERT INTO savings_transactions
                    (user_id, goal_id, transaction_type, amount, balance_after, description, request_id)
                 VALUES (?, ?, 'withdrawal', ?, ?, ?, ?)",
                [$user_id, $goal_id, $amount, $new_saved, $note !== '' ? $note : null, $request_id ?: null],
                "iiddss");

            if (!$txn_id) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'Could not record the withdrawal. Please try again.'];
            }

            $updated = Security::execute($conn,
                "UPDATE savings_goals SET saved_amount = ? WHERE id = ? AND user_id = ?",
                [$new_saved, $goal_id, $user_id], "dii");
            if ($updated === false) {
                $conn->rollback();
                return ['ok' => false, 'error' => 'Could not update the goal. Please try again.'];
            }

            $conn->commit();
            return ['ok' => true, 'goal_id' => (int) $goal_id, 'balance_after' => $new_saved, 'txn_id' => (int) $txn_id];
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('[SAVINGS WITHDRAW] ' . $e->getMessage());
            return ['ok' => false, 'error' => 'The withdrawal could not be completed. Nothing was changed.'];
        }
    }

    /** RFC 4122 v4 id used as the idempotency key for one form submission. */
    public static function requestId() {
        $d = random_bytes(16);
        $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
        $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    // ── Auto-save preferences ───────────────────────────────────────

    public static function settings($conn, $user_id) {
        $row = Security::fetchOne($conn, "SELECT * FROM savings_settings WHERE user_id = ?", [$user_id], "i");
        if ($row) return $row;
        return ['auto_save_enabled' => 0, 'auto_save_amount' => 0.00, 'auto_save_frequency' => 'monthly'];
    }

    public static function saveSettings($conn, $user_id, $enabled, $amount, $frequency) {
        $frequencies = ['daily', 'weekly', 'monthly', 'custom'];
        if (!in_array($frequency, $frequencies, true)) $frequency = 'monthly';
        $amount = round((float) $amount, 2);
        $enabled = $enabled ? 1 : 0;
        if ($amount < 0 || $amount > 99999999.99) return false;

        $existing = Security::fetchOne($conn, "SELECT id FROM savings_settings WHERE user_id = ?", [$user_id], "i");
        if ($existing) {
            return Security::execute($conn,
                "UPDATE savings_settings SET auto_save_enabled = ?, auto_save_amount = ?, auto_save_frequency = ? WHERE user_id = ?",
                [$enabled, $amount, $frequency, $user_id], "idsi") !== false;
        }
        return (bool) Security::insert($conn,
            "INSERT INTO savings_settings(user_id, auto_save_enabled, auto_save_amount, auto_save_frequency) VALUES(?, ?, ?, ?)",
            [$user_id, $enabled, $amount, $frequency], "iids");
    }

    /** Human label for the next auto-save run (no money is moved automatically). */
    public static function nextRunLabel($frequency) {
        switch ($frequency) {
            case 'daily':   return 'tomorrow';
            case 'weekly':  return 'next week';
            case 'custom':  return 'on your schedule';
            default:        return 'next month';
        }
    }
}
