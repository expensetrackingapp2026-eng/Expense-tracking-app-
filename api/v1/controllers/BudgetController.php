<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/** Monthly budget limit, pace and category pressure (same user_settings field). */
final class BudgetController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        if ($route !== 'budget') api_fail('Endpoint not found.', 404, 'not_found');
        if ($method === 'GET') $this->show();
        elseif ($method === 'POST') $this->save();
        else api_fail('GET or POST required.', 405, 'method_not_allowed');
    }

    private function summary(int $uid, string $month): array
    {
        $settings = Security::fetchOne($this->conn, "SELECT monthly_budget FROM user_settings WHERE user_id = ?", [$uid], 'i');
        $budget = $settings ? (float) $settings['monthly_budget'] : 0.0;

        $start = $month . '-01';
        $daysInMonth = (int) date('t', strtotime($start));
        $currentMonth = date('Y-m');
        $dayOfMonth = $month === $currentMonth ? (int) date('j') : ($month < $currentMonth ? $daysInMonth : 1);

        $spentRow = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date LIKE ?",
            [$uid, $month . '%'], 'is');
        $spent = (float) $spentRow['t'];
        $count = (int) $spentRow['c'];
        $remaining = round($budget - $spent, 2);
        $pct = $budget > 0 ? ($spent / $budget) * 100 : 0.0;
        $dailyAvg = $dayOfMonth > 0 ? $spent / $dayOfMonth : 0.0;
        $projected = $dailyAvg * $daysInMonth;
        $daysLeft = max(0, $daysInMonth - ($month <= $currentMonth ? $dayOfMonth : 0));
        $perDayLeft = ($daysLeft > 0 && $remaining > 0) ? $remaining / $daysLeft : 0.0;

        $dailyRows = Security::fetchAll($this->conn,
            "SELECT DAY(expense_date) AS d, COALESCE(SUM(amount),0) AS t
               FROM expenses WHERE user_id = ? AND expense_date LIKE ?
              GROUP BY DAY(expense_date)", [$uid, $month . '%'], 'is');
        $byDay = [];
        foreach ($dailyRows as $r) $byDay[(int) $r['d']] = (float) $r['t'];
        $daily = [];
        $running = 0.0;
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $running += $byDay[$d] ?? 0.0;
            $daily[] = ['day' => $d, 'amount' => round($byDay[$d] ?? 0.0, 2), 'cumulative' => round($running, 2)];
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
                'percent' => $spent > 0 ? round(($total / $spent) * 100, 1) : 0.0,
            ];
        }

        return [
            'month' => $month,
            'month_label' => date('F Y', strtotime($start)),
            'days_in_month' => $daysInMonth,
            'day_of_month' => $dayOfMonth,
            'monthly_budget' => api_money_out($budget),
            'spent' => api_money_out($spent),
            'remaining' => api_money_out($remaining),
            'percent' => round($pct, 2),
            'percent_clamped' => round(min(100, max(0, $pct)), 1),
            'over_budget' => $remaining < 0,
            'daily_average' => api_money_out($dailyAvg),
            'projected' => api_money_out($projected),
            'per_day_left' => api_money_out($perDayLeft),
            'transaction_count' => $count,
            'daily' => $daily,
            'categories' => $categories,
        ];
    }

    private function show(): void
    {
        api_require_method('GET');
        $user = api_require_auth(true);
        $month = api_validate_month(api_query('month', date('Y-m')));
        api_respond($this->summary((int) $user['id'], $month));
    }

    private function save(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'budget_write');
        $in = api_input();
        $raw = $in['monthly_budget'] ?? $in['budget'] ?? null;
        if ($raw === null || $raw === '') api_fail('Enter a monthly budget.', 422, 'invalid_budget');
        $value = filter_var($raw, FILTER_VALIDATE_FLOAT);
        if ($value === false || $value < 0 || $value > 99999999.99) {
            api_fail('Enter a budget between ₹0 and ₹99,999,999.99.', 422, 'invalid_budget');
        }
        $value = round((float) $value, 2);

        $existing = Security::fetchOne($this->conn, "SELECT user_id FROM user_settings WHERE user_id = ?", [$uid], 'i');
        if ($existing) {
            Security::execute($this->conn, "UPDATE user_settings SET monthly_budget = ? WHERE user_id = ?", [$value, $uid], 'di');
        } else {
            Security::insert($this->conn, "INSERT INTO user_settings(user_id, monthly_budget) VALUES(?, ?)", [$uid, $value], 'id');
        }

        $data = $this->summary($uid, date('Y-m'));
        $data['message'] = 'Budget updated.';
        api_respond($data, 'Budget updated.');
    }
}
