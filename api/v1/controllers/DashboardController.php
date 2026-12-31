<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/**
 * Dashboard payload — the same numbers the website dashboard shows:
 * all-time balance, spendable balance after locked savings, monthly budget,
 * Piggy Bank summary, six-month trend, category mix and recent activity.
 */
final class DashboardController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        if ($method !== 'GET' || $route !== 'dashboard') api_fail('Endpoint not found.', 404, 'not_found');

        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $today = date('Y-m-d');
        $month = date('Y-m');
        $monthStart = $month . '-01';
        $monthEnd = date('Y-m-t', strtotime($monthStart));

        $expenseAll = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ?", [$uid], 'i');
        $incomeAll = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ?", [$uid], 'i');

        $expenseMonth = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date LIKE ?",
            [$uid, $month . '%'], 'is');
        $incomeMonth = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM incomes WHERE user_id = ? AND income_date LIKE ?",
            [$uid, $month . '%'], 'is');
        $expenseToday = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date = ?",
            [$uid, $today], 'is');

        $settings = Security::fetchOne($this->conn,
            "SELECT monthly_budget FROM user_settings WHERE user_id = ?", [$uid], 'i');
        $budget = $settings ? (float) $settings['monthly_budget'] : 0.0;
        $spentMonth = (float) $expenseMonth['t'];
        $incomeMonthVal = (float) $incomeMonth['t'];

        $balanceAll = (float) $incomeAll['t'] - (float) $expenseAll['t'];
        $piggy = Savings::summary($this->conn, $uid);
        $available = Savings::availableBalance($this->conn, $uid);

        $goalTotals = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(target_amount),0) AS target, COALESCE(SUM(saved_amount),0) AS saved
               FROM savings_goals WHERE user_id = ? AND status = 'active'", [$uid], 'i');
        $goalTarget = (float) ($goalTotals['target'] ?? 0);
        $goalSaved = (float) ($goalTotals['saved'] ?? 0);

        // Last 7 days.
        $weekLabels = $weekExpense = $weekIncome = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-$i days"));
            $weekLabels[] = date('D', strtotime($day));
            $e = Security::fetchOne($this->conn,
                "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ? AND expense_date = ?", [$uid, $day], 'is');
            $n = Security::fetchOne($this->conn,
                "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ? AND income_date = ?", [$uid, $day], 'is');
            $weekExpense[] = api_money_out($e['t']);
            $weekIncome[] = api_money_out($n['t']);
        }

        // Last 6 months.
        $monthLabels = $monthExpense = $monthIncome = [];
        for ($i = 5; $i >= 0; $i--) {
            $ym = date('Y-m', strtotime("-$i months"));
            $monthLabels[] = date('M', strtotime($ym . '-01'));
            $e = Security::fetchOne($this->conn,
                "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ? AND expense_date LIKE ?", [$uid, $ym . '%'], 'is');
            $n = Security::fetchOne($this->conn,
                "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ? AND income_date LIKE ?", [$uid, $ym . '%'], 'is');
            $monthExpense[] = api_money_out($e['t']);
            $monthIncome[] = api_money_out($n['t']);
        }

        $catRows = Security::fetchAll($this->conn,
            "SELECT category, COALESCE(SUM(amount),0) AS total, COUNT(*) AS c
               FROM expenses WHERE user_id = ? AND expense_date LIKE ?
              GROUP BY category ORDER BY total DESC", [$uid, $month . '%'], 'is');
        $categories = [];
        foreach ($catRows as $r) {
            $total = (float) $r['total'];
            $categories[] = [
                'category' => (string) ($r['category'] ?? 'Others'),
                'total' => api_money_out($total),
                'count' => (int) $r['c'],
                'percent' => $spentMonth > 0 ? round(($total / $spentMonth) * 100, 1) : 0.0,
            ];
        }

        $recentRows = Security::fetchAll($this->conn,
            "SELECT 'expense' AS kind, id, title, category, amount, expense_date AS txn_date FROM expenses WHERE user_id = ?
             UNION ALL
             SELECT 'income' AS kind, id, title, category, amount, income_date AS txn_date FROM incomes WHERE user_id = ?
             ORDER BY txn_date DESC, id DESC LIMIT 8", [$uid, $uid], 'ii');
        $recent = array_map(fn(array $r): array => [
            'kind' => (string) $r['kind'],
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'category' => (string) ($r['category'] ?? ''),
            'amount' => api_money_out($r['amount']),
            'date' => (string) $r['txn_date'],
        ], $recentRows);

        $bank = Security::fetchOne($this->conn,
            "SELECT COUNT(*) AS c, COALESCE(SUM(CASE WHEN is_active = 1 THEN current_balance ELSE 0 END),0) AS total
               FROM bank_accounts WHERE user_id = ?", [$uid], 'i');

        api_respond([
            'user' => ['id' => $uid, 'name' => (string) $user['name']],
            'month' => $month,
            'today' => $today,
            'balance' => api_money_out($balanceAll),
            'available_balance' => api_money_out($available),
            'total_income' => api_money_out($incomeAll['t']),
            'total_expenses' => api_money_out($expenseAll['t']),
            'income_month' => api_money_out($incomeMonthVal),
            'income_month_count' => (int) $incomeMonth['c'],
            'expense_month' => api_money_out($spentMonth),
            'expense_month_count' => (int) $expenseMonth['c'],
            'expense_today' => api_money_out($expenseToday['t']),
            'expense_today_count' => (int) $expenseToday['c'],
            'savings_month' => api_money_out($incomeMonthVal - $spentMonth),
            'budget' => [
                'monthly_budget' => api_money_out($budget),
                'spent' => api_money_out($spentMonth),
                'remaining' => api_money_out($budget - $spentMonth),
                'percent' => $budget > 0 ? round(min(100, ($spentMonth / $budget) * 100), 1) : 0.0,
                'over_budget' => ($budget - $spentMonth) < 0,
            ],
            'piggy' => [
                'goals' => (int) $piggy['goals'],
                'active' => (int) $piggy['active'],
                'completed' => (int) $piggy['completed'],
                'total_saved' => api_money_out($piggy['total_saved']),
                'locked' => api_money_out($piggy['locked']),
                'deposited' => api_money_out($piggy['deposited']),
                'withdrawn' => api_money_out($piggy['withdrawn']),
                'target_total' => api_money_out($piggy['target_total']),
                'progress' => round((float) $piggy['progress'], 2),
            ],
            'savings_goal' => [
                'target' => api_money_out($goalTarget),
                'saved' => api_money_out($goalSaved),
                'percent' => $goalTarget > 0 ? round(min(100, ($goalSaved / $goalTarget) * 100), 1) : 0.0,
            ],
            'week' => ['labels' => $weekLabels, 'expense' => $weekExpense, 'income' => $weekIncome],
            'months' => ['labels' => $monthLabels, 'expense' => $monthExpense, 'income' => $monthIncome],
            'categories' => $categories,
            'recent' => $recent,
            'bank' => [
                'count' => (int) $bank['c'],
                'total_balance' => api_money_out($bank['total']),
            ],
        ]);
    }
}
