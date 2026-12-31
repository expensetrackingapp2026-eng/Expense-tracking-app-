<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/**
 * Expenses and incomes — the same ledgers the website uses.
 * Saving, editing or deleting a linked transaction keeps the bank ledger in
 * sync through Banking::syncTransaction() / Banking::deleteTransaction().
 */
final class TransactionsController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        switch ($method . ' ' . $route) {
            case 'GET expenses':            $this->index('expense'); break;
            case 'POST expenses':           $this->create('expense'); break;
            case 'POST expenses/update':    $this->update('expense'); break;
            case 'POST expenses/delete':    $this->delete('expense'); break;
            case 'GET incomes':             $this->index('income'); break;
            case 'POST incomes':            $this->create('income'); break;
            case 'POST incomes/update':     $this->update('income'); break;
            case 'POST incomes/delete':     $this->delete('income'); break;
            default: api_fail('Endpoint not found.', 404, 'not_found');
        }
    }

    private function meta(string $type): array
    {
        if ($type === 'expense') {
            return [
                'table' => 'expenses', 'date_col' => 'expense_date', 'date_key' => 'expense_date',
                'label' => 'Expense', 'bank_source' => 'expense',
            ];
        }
        return [
            'table' => 'incomes', 'date_col' => 'income_date', 'date_key' => 'income_date',
            'label' => 'Income', 'bank_source' => 'income',
        ];
    }

    private function validateCategory(string $type, $category)
    {
        return $type === 'expense'
            ? Security::validateCategory((string) $category)
            : Security::validateIncomeCategory((string) $category);
    }

    private function rowSql(string $type): string
    {
        $m = $this->meta($type);
        return "SELECT t.*, b.bank_name AS bank_name, b.nickname AS bank_nickname
                  FROM {$m['table']} t
                  LEFT JOIN bank_accounts b ON b.id = t.bank_account_id AND b.user_id = t.user_id";
    }

    private function fetchRow(int $uid, int $id, string $type): ?array
    {
        $m = $this->meta($type);
        $row = Security::fetchOne($this->conn,
            $this->rowSql($type) . " WHERE t.id = ? AND t.user_id = ? LIMIT 1", [$id, $uid], 'ii');
        return $row ? $this->format($row, $type) : null;
    }

    private function format(array $r, string $type): array
    {
        $m = $this->meta($type);
        return [
            'id' => (int) $r['id'],
            'type' => $type,
            'title' => (string) $r['title'],
            'amount' => api_money_out($r['amount']),
            'category' => (string) ($r['category'] ?? ''),
            'date' => (string) ($r[$m['date_col']] ?? ''),
            'description' => (string) ($r['description'] ?? ''),
            'bank_account_id' => $r['bank_account_id'] !== null ? (int) $r['bank_account_id'] : null,
            'bank_name' => $r['bank_name'] ?? null,
            'bank_nickname' => $r['bank_nickname'] ?? null,
            'created_at' => (string) $r['created_at'],
        ];
    }

    private function index(string $type): void
    {
        api_require_method('GET');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $m = $this->meta($type);

        $where = "t.user_id = ?";
        $params = [$uid];
        $types = 'i';

        $month = api_query('month');
        if ($month !== '') {
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) api_fail('Invalid month. Use YYYY-MM.', 422, 'invalid_month');
            $where .= " AND t.{$m['date_col']} LIKE ?";
            $params[] = $month . '%';
            $types .= 's';
        }
        $category = api_query('category');
        if ($category !== '') {
            if (!$this->validateCategory($type, $category)) api_fail('Invalid category.', 422, 'invalid_category');
            $where .= " AND t.category = ?";
            $params[] = $category;
            $types .= 's';
        }
        $q = api_query('q');
        if ($q !== '') {
            $like = '%' . substr($q, 0, 60) . '%';
            $where .= " AND (t.title LIKE ? OR t.description LIKE ?)";
            $params[] = $like; $params[] = $like;
            $types .= 'ss';
        }
        $from = api_query('from');
        if ($from !== '') {
            $f = Security::validateDate($from);
            if (!$f) api_fail('Invalid from date. Use YYYY-MM-DD.', 422, 'invalid_date');
            $where .= " AND t.{$m['date_col']} >= ?";
            $params[] = $f; $types .= 's';
        }
        $to = api_query('to');
        if ($to !== '') {
            $t = Security::validateDate($to);
            if (!$t) api_fail('Invalid to date. Use YYYY-MM-DD.', 422, 'invalid_date');
            $where .= " AND t.{$m['date_col']} <= ?";
            $params[] = $t; $types .= 's';
        }

        $limit = (int) api_query('limit', '100');
        $limit = max(1, min(300, $limit));

        $sql = $this->rowSql($type) . " WHERE $where ORDER BY t.{$m['date_col']} DESC, t.id DESC LIMIT ?";
        $params[] = $limit;
        $types .= 'i';
        $rows = Security::fetchAll($this->conn, $sql, $params, $types);
        $items = array_map(fn(array $r): array => $this->format($r, $type), $rows);

        $totalRow = Security::fetchOne($this->conn,
            "SELECT COALESCE(SUM(amount),0) AS total, COUNT(*) AS c FROM {$m['table']} t WHERE $where",
            array_slice($params, 0, count($params) - 1), substr($types, 0, -1));

        api_respond([
            'items' => $items,
            'count' => count($items),
            'total' => api_money_out($totalRow['total'] ?? 0),
            'total_count' => (int) ($totalRow['c'] ?? 0),
            'type' => $type,
        ]);
    }

    /** @return array validated fields; exits with a 422 error on bad input */
    private function validated(string $type, array $in, int $allowBankId = 0): array
    {
        $m = $this->meta($type);
        $title = api_clean_text($in['title'] ?? '', 100);
        $amount = Security::validateAmount($in['amount'] ?? '');
        $category = $this->validateCategory($type, $in['category'] ?? '');
        $dateInput = api_str($in, $m['date_key']);
        $date = Security::validateDate($dateInput);
        $description = api_clean_text($in['description'] ?? '', 1000);

        if ($title === '' || mb_strlen($title) > 100) api_fail('Please enter a valid title (1-100 characters).', 422, 'invalid_title');
        if ($amount === false) api_fail('Please enter a valid amount between 0.01 and 99,999,999.99.', 422, 'invalid_amount');
        if (!$category) api_fail($type === 'expense' ? 'Please select a valid expense category.' : 'Please select a valid income category.', 422, 'invalid_category');
        if (!$date) api_fail('Please enter a valid date (YYYY-MM-DD).', 422, 'invalid_date');

        $bankRaw = $in['bank_account_id'] ?? '';
        $bankRaw = is_scalar($bankRaw) ? trim((string) $bankRaw) : '';
        $bankCheck = Banking::parsePostedAccount($this->conn, (int) api_require_auth(true)['id'], $bankRaw, $allowBankId);
        if (!$bankCheck['ok']) api_fail((string) $bankCheck['error'], 422, 'invalid_bank_account');

        return [
            'title' => $title,
            'amount' => (float) $amount,
            'category' => (string) $category,
            'date' => (string) $date,
            'description' => $description,
            'bank_account_id' => $bankCheck['id'],
        ];
    }

    private function create(string $type): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $m = $this->meta($type);
        api_user_write_limit($uid, $type . '_write');
        $data = $this->validated($type, api_input(), 0);

        $id = Security::insert($this->conn,
            "INSERT INTO {$m['table']} (user_id, title, amount, category, {$m['date_col']}, description, bank_account_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$uid, $data['title'], $data['amount'], $data['category'], $data['date'], $data['description'], $data['bank_account_id']],
            'isdsssi');
        if (!$id) api_fail('Could not save this ' . strtolower($m['label']) . '. Please try again.', 500, 'save_failed');

        $sync = Banking::syncTransaction($this->conn, $uid, $m['bank_source'], (int) $id,
            $data['bank_account_id'], $data['amount'], $data['date'], $data['title']);
        if (!$sync['ok']) {
            Security::execute($this->conn, "DELETE FROM {$m['table']} WHERE id = ? AND user_id = ?", [(int) $id, $uid], 'ii');
            api_fail((string) ($sync['error'] ?? 'Could not update the bank balance.'), 422, 'bank_sync_failed');
        }

        api_respond(['item' => $this->fetchRow($uid, (int) $id, $type)], $m['label'] . ' saved.', 201);
    }

    private function update(string $type): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $m = $this->meta($type);
        api_user_write_limit($uid, $type . '_write');

        $in = api_input();
        $id = Security::validateInt($in['id'] ?? api_query('id'));
        if (!$id) api_fail('Invalid ' . strtolower($m['label']) . ' id.', 422, 'invalid_id');

        $existing = Security::fetchOne($this->conn,
            "SELECT * FROM {$m['table']} WHERE id = ? AND user_id = ? LIMIT 1", [$id, $uid], 'ii');
        if (!$existing) api_fail($m['label'] . ' not found.', 404, 'not_found');

        $oldBankId = (int) ($existing['bank_account_id'] ?? 0);
        $data = $this->validated($type, $in, $oldBankId);

        $ok = Security::execute($this->conn,
            "UPDATE {$m['table']}
                SET title = ?, amount = ?, category = ?, {$m['date_col']} = ?, description = ?, bank_account_id = ?
              WHERE id = ? AND user_id = ?",
            [$data['title'], $data['amount'], $data['category'], $data['date'], $data['description'], $data['bank_account_id'], $id, $uid],
            'sdsssiii');
        if ($ok === false) api_fail('Could not update this ' . strtolower($m['label']) . '. Please try again.', 500, 'update_failed');

        $sync = Banking::syncTransaction($this->conn, $uid, $m['bank_source'], $id,
            $data['bank_account_id'], $data['amount'], $data['date'], $data['title']);
        if (!$sync['ok']) {
            // Restore the previous values so the bank ledger and this row stay in step.
            Security::execute($this->conn,
                "UPDATE {$m['table']}
                    SET title = ?, amount = ?, category = ?, {$m['date_col']} = ?, description = ?, bank_account_id = ?
                  WHERE id = ? AND user_id = ?",
                [$existing['title'], $existing['amount'], $existing['category'], $existing[$m['date_col']],
                 $existing['description'], $oldBankId ?: null, $id, $uid],
                'sdsssiii');
            api_fail((string) ($sync['error'] ?? 'Could not update the bank balance.'), 422, 'bank_sync_failed');
        }

        api_respond(['item' => $this->fetchRow($uid, $id, $type)], $m['label'] . ' updated.');
    }

    private function delete(string $type): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $m = $this->meta($type);
        api_user_write_limit($uid, $type . '_write');

        $in = api_input();
        $id = Security::validateInt($in['id'] ?? api_query('id'));
        if (!$id) api_fail('Invalid ' . strtolower($m['label']) . ' id.', 422, 'invalid_id');

        $existing = Security::fetchOne($this->conn,
            "SELECT id FROM {$m['table']} WHERE id = ? AND user_id = ? LIMIT 1", [$id, $uid], 'ii');
        if (!$existing) api_fail($m['label'] . ' not found.', 404, 'not_found');

        $rev = Banking::deleteTransaction($this->conn, $uid, $m['bank_source'], $id);
        if (!$rev['ok']) api_fail((string) ($rev['error'] ?? 'Could not update the bank balance.'), 422, 'bank_sync_failed');

        Security::execute($this->conn, "DELETE FROM {$m['table']} WHERE id = ? AND user_id = ?", [$id, $uid], 'ii');
        api_respond(['deleted' => true, 'id' => $id], $m['label'] . ' deleted.');
    }
}
