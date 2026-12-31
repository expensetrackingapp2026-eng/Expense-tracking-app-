<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/** Monthly report plus a 12-month comparison, aggregated from the ledgers. */
final class ReportsController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        if ($route !== 'reports' || $method !== 'GET') api_fail('Endpoint not found.', 404, 'not_found');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];

        $month = api_validate_month(api_query('month', date('Y-m')));
        $year = substr($month, 0, 4);
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));

        $expense = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM expenses WHERE user_id = ? AND expense_date BETWEEN ? AND ?",
            [$uid, $start, $end], 'iss');
        $income = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS t, COUNT(*) AS c FROM incomes WHERE user_id = ? AND income_date BETWEEN ? AND ?",
            [$uid, $start, $end], 'iss');
        $expenseTotal = (float) $expense['t'];
        $incomeTotal = (float) $income['t'];

        $catRows = Security::fetchAll($this->conn,
            "SELECT category, COALESCE(SUM(amount),0) AS total, COUNT(*) AS c
               FROM expenses WHERE user_id = ? AND expense_date BETWEEN ? AND ?
              GROUP BY category ORDER BY total DESC", [$uid, $start, $end], 'iss');
        $categories = [];
        foreach ($catRows as $r) {
            $total = (float) $r['total'];
            $categories[] = [
                'category' => (string) ($r['category'] ?? 'Others'),
                'total' => api_money_out($total),
                'count' => (int) $r['c'],
                'percent' => $expenseTotal > 0 ? round(($total / $expenseTotal) * 100, 1) : 0.0,
            ];
        }

        $topRows = Security::fetchAll($this->conn,
            "SELECT id, title, category, amount, expense_date FROM expenses
              WHERE user_id = ? AND expense_date BETWEEN ? AND ?
              ORDER BY amount DESC LIMIT 5", [$uid, $start, $end], 'iss');
        $top = array_map(fn(array $r): array => [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'category' => (string) ($r['category'] ?? ''),
            'amount' => api_money_out($r['amount']),
            'date' => (string) $r['expense_date'],
        ], $topRows);

        $months = [];
        $yearExpense = 0.0;
        $yearIncome = 0.0;
        for ($m = 1; $m <= 12; $m++) {
            $ym = sprintf('%s-%02d', $year, $m);
            $e = Security::fetchOne($this->conn,
                "SELECT COALESCE(SUM(amount),0) AS t FROM expenses WHERE user_id = ? AND expense_date LIKE ?", [$uid, $ym . '%'], 'is');
            $n = Security::fetchOne($this->conn,
                "SELECT COALESCE(SUM(amount),0) AS t FROM incomes WHERE user_id = ? AND income_date LIKE ?", [$uid, $ym . '%'], 'is');
            $ev = (float) $e['t'];
            $nv = (float) $n['t'];
            $yearExpense += $ev;
            $yearIncome += $nv;
            $months[] = [
                'month' => $ym,
                'label' => date('F', strtotime($ym . '-01')),
                'short_label' => date('M', strtotime($ym . '-01')),
                'income' => api_money_out($nv),
                'expense' => api_money_out($ev),
                'net' => api_money_out($nv - $ev),
            ];
        }

        api_respond([
            'month' => $month,
            'month_label' => date('F Y', strtotime($start)),
            'year' => $year,
            'summary' => [
                'income' => api_money_out($incomeTotal),
                'income_count' => (int) $income['c'],
                'expense' => api_money_out($expenseTotal),
                'expense_count' => (int) $expense['c'],
                'net' => api_money_out($incomeTotal - $expenseTotal),
                'transaction_count' => (int) $income['c'] + (int) $expense['c'],
            ],
            'categories' => $categories,
            'top_expenses' => $top,
            'months' => $months,
            'year_totals' => [
                'income' => api_money_out($yearIncome),
                'expense' => api_money_out($yearExpense),
                'net' => api_money_out($yearIncome - $yearExpense),
            ],
        ]);
    }
}
