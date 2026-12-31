<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/**
 * Piggy Bank — locked savings goals. Every deposit/withdrawal runs through
 * Savings::deposit()/withdraw() inside a MySQL transaction with row locks, so
 * the website and Android cannot spend the same rupee twice.
 */
final class SavingsController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        switch ($method . ' ' . $route) {
            case 'GET savings':                 $this->index(); break;
            case 'GET savings/goal':            $this->showGoal(); break;
            case 'POST savings/goals':          $this->createGoal(); break;
            case 'POST savings/goals/update':   $this->updateGoal(); break;
            case 'POST savings/goals/delete':   $this->deleteGoal(); break;
            case 'POST savings/deposit':        $this->deposit(); break;
            case 'POST savings/withdraw':       $this->withdraw(); break;
            case 'POST savings/settings':       $this->saveSettings(); break;
            default: api_fail('Endpoint not found.', 404, 'not_found');
        }
    }

    private function settingsOut(array $s): array
    {
        return [
            'auto_save_enabled' => (int) ($s['auto_save_enabled'] ?? 0) === 1,
            'auto_save_amount' => api_money_out($s['auto_save_amount'] ?? 0),
            'auto_save_frequency' => (string) ($s['auto_save_frequency'] ?? 'monthly'),
        ];
    }

    private function index(): void
    {
        api_require_method('GET');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];

        $q = substr(api_query('q'), 0, 60);
        $status = api_query('status', 'all');
        if (!in_array($status, ['all', 'active', 'completed'], true)) $status = 'all';
        $sort = api_query('sort', 'newest');
        if (!in_array($sort, ['newest', 'oldest', 'progress', 'remaining', 'target', 'date', 'name'], true)) $sort = 'newest';

        $summary = Savings::summary($this->conn, $uid);
        $goals = array_map(fn(array $g): array => api_goal_public($g),
            Savings::goals($this->conn, $uid, $q, $status, $sort));
        $txns = array_map(fn(array $t): array => api_savings_txn_public($t),
            Savings::transactions($this->conn, $uid, [], 100));

        $icons = [];
        foreach (Savings::icons() as $key => $emoji) $icons[] = ['key' => $key, 'emoji' => $emoji];

        api_respond([
            'summary' => [
                'goals' => (int) $summary['goals'],
                'active' => (int) $summary['active'],
                'completed' => (int) $summary['completed'],
                'total_saved' => api_money_out($summary['total_saved']),
                'locked' => api_money_out($summary['locked']),
                'free_to_move' => api_money_out($summary['completed'] > 0 ? $summary['total_saved'] - $summary['locked'] : 0),
                'deposited' => api_money_out($summary['deposited']),
                'withdrawn' => api_money_out($summary['withdrawn']),
                'target_total' => api_money_out($summary['target_total']),
                'progress' => round((float) $summary['progress'], 2),
            ],
            'available_balance' => api_money_out(Savings::availableBalance($this->conn, $uid)),
            'goals' => $goals,
            'transactions' => $txns,
            'settings' => $this->settingsOut(Savings::settings($this->conn, $uid)),
            'meta' => [
                'categories' => Savings::categories(),
                'icons' => $icons,
                'frequencies' => ['daily', 'weekly', 'monthly', 'custom'],
            ],
        ]);
    }

    private function showGoal(): void
    {
        api_require_method('GET');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $id = Security::validateInt(api_query('id'));
        if (!$id) api_fail('Invalid savings goal.', 422, 'invalid_id');
        $goal = Savings::getGoal($this->conn, $uid, $id);
        if (!$goal) api_fail('Savings goal not found.', 404, 'not_found');

        $txns = array_map(fn(array $t): array => api_savings_txn_public($t),
            Savings::transactions($this->conn, $uid, ['goal_id' => $id], 100));
        api_respond([
            'goal' => api_goal_public($goal),
            'transactions' => $txns,
            'available_balance' => api_money_out(Savings::availableBalance($this->conn, $uid)),
        ]);
    }

    /** @return array validated goal fields; exits with 422 on failure */
    private function validatedGoal(array $in, ?array $existing = null): array
    {
        $name = api_clean_text($in['goal_name'] ?? '', 100);
        $description = api_clean_text($in['description'] ?? '', 500);
        $target = Security::validateAmount($in['target_amount'] ?? '');
        $category = Savings::validateCategory((string) ($in['category'] ?? ''));
        $icon = Savings::validateIcon((string) ($in['icon'] ?? ''));
        $dateRaw = api_str($in, 'target_date');
        $date = Security::validateDate($dateRaw);

        $nameLen = mb_strlen($name);
        if ($nameLen < 2 || $nameLen > 100) api_fail('Goal name must be between 2 and 100 characters.', 422, 'invalid_name');
        if ($target === false || $target < 1) api_fail('Enter a target amount of at least ₹1.', 422, 'invalid_target');
        if (!$category) api_fail('Choose a valid goal category.', 422, 'invalid_category');
        if (!$icon) api_fail('Choose a valid goal icon.', 422, 'invalid_icon');
        if (!$date) api_fail('Enter a valid target date.', 422, 'invalid_date');
        if ($date < date('Y-m-d') && !($existing && $date === (string) $existing['target_date'])) {
            api_fail('The target date cannot be in the past.', 422, 'invalid_date');
        }
        if ($existing && $target + Savings::EPS < (float) $existing['saved_amount']) {
            api_fail('The target cannot be lower than the ₹' . Savings::money((float) $existing['saved_amount']) . ' already saved.', 422, 'target_below_saved');
        }
        return [
            'goal_name' => $name, 'description' => $description, 'category' => (string) $category,
            'icon' => (string) $icon, 'target_amount' => (float) $target, 'target_date' => (string) $date,
        ];
    }

    private function createGoal(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'savings_write');
        $data = $this->validatedGoal(api_input());

        $id = Security::insert($this->conn,
            "INSERT INTO savings_goals(user_id, goal_name, description, category, icon, target_amount, target_date)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$uid, $data['goal_name'], $data['description'], $data['category'], $data['icon'], $data['target_amount'], $data['target_date']],
            'issssds');
        if (!$id) api_fail('Could not create the goal. Please try again.', 500, 'save_failed');
        $goal = Savings::getGoal($this->conn, $uid, (int) $id);
        api_respond([
            'goal' => api_goal_public($goal),
            'available_balance' => api_money_out(Savings::availableBalance($this->conn, $uid)),
        ], 'Goal created. Add your first deposit whenever you are ready.', 201);
    }

    private function updateGoal(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'savings_write');
        $in = api_input();
        $id = Security::validateInt($in['id'] ?? api_query('id'));
        if (!$id) api_fail('Invalid savings goal.', 422, 'invalid_id');
        $goal = Savings::getGoal($this->conn, $uid, $id);
        if (!$goal) api_fail('Savings goal not found.', 404, 'not_found');

        $data = $this->validatedGoal($in, $goal);
        $saved = (float) $goal['saved_amount'];
        $completed = ($saved + Savings::EPS) >= $data['target_amount'];
        $completedAt = $completed ? ($goal['completed_at'] ?: date('Y-m-d H:i:s')) : null;

        $ok = Security::execute($this->conn,
            "UPDATE savings_goals
                SET goal_name = ?, description = ?, category = ?, icon = ?, target_amount = ?, target_date = ?,
                    status = ?, completed_at = ?
              WHERE id = ? AND user_id = ?",
            [$data['goal_name'], $data['description'], $data['category'], $data['icon'], $data['target_amount'],
             $data['target_date'], $completed ? 'completed' : 'active', $completedAt, $id, $uid],
            'ssssdsssii');
        if ($ok === false) api_fail('Could not update this goal. Please try again.', 500, 'update_failed');

        api_respond([
            'goal' => api_goal_public(Savings::getGoal($this->conn, $uid, $id)),
            'available_balance' => api_money_out(Savings::availableBalance($this->conn, $uid)),
        ], 'Goal updated.');
    }

    private function deleteGoal(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'savings_write');
        $in = api_input();
        $id = Security::validateInt($in['id'] ?? api_query('id'));
        if (!$id) api_fail('Invalid savings goal.', 422, 'invalid_id');
        $goal = Savings::getGoal($this->conn, $uid, $id);
        if (!$goal) api_fail('Savings goal not found.', 404, 'not_found');
        if ((float) $goal['saved_amount'] > Savings::EPS) {
            api_fail('Withdraw the remaining ₹' . Savings::money((float) $goal['saved_amount']) . ' before deleting this goal.', 422, 'goal_has_savings');
        }
        Security::execute($this->conn, "DELETE FROM savings_goals WHERE id = ? AND user_id = ?", [$id, $uid], 'ii');
        api_respond([
            'deleted' => true, 'id' => $id,
            'available_balance' => api_money_out(Savings::availableBalance($this->conn, $uid)),
        ], 'Goal deleted.');
    }

    private function requestId(array $in): ?string
    {
        $rid = api_str($in, 'request_id');
        if ($rid === '') return null;
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $rid)) {
            api_fail('Invalid request id.', 422, 'invalid_request_id');
        }
        return strtolower($rid);
    }

    private function deposit(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'savings_write');
        $in = api_input();
        $goalId = Security::validateInt($in['goal_id'] ?? '');
        if (!$goalId) api_fail('Invalid savings goal.', 422, 'invalid_id');
        $amount = Security::validateAmount($in['amount'] ?? '');
        if ($amount === false || $amount < 1) api_fail('Enter a deposit amount of at least ₹1.', 422, 'invalid_amount');
        $note = api_clean_text($in['description'] ?? '', 255);
        $requestId = $this->requestId($in);

        $res = Savings::deposit($this->conn, $uid, $goalId, (float) $amount, $requestId, $note);
        if (!$res['ok']) api_fail((string) ($res['error'] ?? 'The deposit could not be completed.'), 422, 'deposit_failed');

        $goal = Savings::getGoal($this->conn, $uid, $goalId);
        if (!$goal) api_fail('Savings goal not found.', 404, 'not_found');
        api_respond([
            'goal' => api_goal_public($goal),
            'available_balance' => api_money_out(Savings::availableBalance($this->conn, $uid)),
            'balance_after' => api_money_out($res['balance_after'] ?? $goal['saved_amount']),
            'completed' => !empty($res['completed']),
            'duplicate' => !empty($res['duplicate']),
        ], !empty($res['completed']) ? '🎉 Goal complete! Withdrawals are now unlocked.' : 'Deposit added. Your balance has been updated.');
    }

    private function withdraw(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'savings_write');
        $in = api_input();
        $goalId = Security::validateInt($in['goal_id'] ?? '');
        if (!$goalId) api_fail('Invalid savings goal.', 422, 'invalid_id');
        $amount = Security::validateAmount($in['amount'] ?? '');
        if ($amount === false || $amount < 1) api_fail('Enter a withdrawal amount of at least ₹1.', 422, 'invalid_amount');
        $note = api_clean_text($in['description'] ?? '', 255);
        $requestId = $this->requestId($in);

        $res = Savings::withdraw($this->conn, $uid, $goalId, (float) $amount, $requestId, $note);
        if (!$res['ok']) api_fail((string) ($res['error'] ?? 'The withdrawal could not be completed.'), 422, 'withdraw_failed');

        $goal = Savings::getGoal($this->conn, $uid, $goalId);
        if (!$goal) api_fail('Savings goal not found.', 404, 'not_found');
        api_respond([
            'goal' => api_goal_public($goal),
            'available_balance' => api_money_out(Savings::availableBalance($this->conn, $uid)),
            'balance_after' => api_money_out($res['balance_after'] ?? $goal['saved_amount']),
            'duplicate' => !empty($res['duplicate']),
        ], 'Withdrawal completed. The money is back in your available balance.');
    }

    private function saveSettings(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'savings_write');
        $in = api_input();
        $enabled = api_bool($in['auto_save_enabled'] ?? false);
        $frequency = api_str($in, 'auto_save_frequency', 'monthly');
        if (!in_array($frequency, ['daily', 'weekly', 'monthly', 'custom'], true)) {
            api_fail('Choose a valid auto-save frequency.', 422, 'invalid_frequency');
        }
        $amount = 0.0;
        if ($enabled) {
            $amt = Security::validateAmount($in['auto_save_amount'] ?? '');
            if ($amt === false) api_fail('Enter a valid auto-save amount greater than zero.', 422, 'invalid_amount');
            $amount = (float) $amt;
        }
        if (!Savings::saveSettings($this->conn, $uid, $enabled, $amount, $frequency)) {
            api_fail('Could not save your auto-save preference. Please try again.', 500, 'save_failed');
        }
        api_respond(['settings' => $this->settingsOut(Savings::settings($this->conn, $uid))], 'Auto-save preference saved.');
    }
}
