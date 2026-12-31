<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/**
 * Manual bank accounts and their ledger. Responses never include the full
 * account number: only the masked form (**** **** 1234). Every lookup and
 * mutation is scoped to the signed-in user through Banking.
 */
final class BankController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        switch ($method . ' ' . $route) {
            case 'GET banks/accounts':          $this->index(); break;
            case 'GET banks/accounts/detail':   $this->detail(); break;
            case 'POST banks/accounts':         $this->create(); break;
            case 'POST banks/accounts/update':  $this->update(); break;
            case 'POST banks/accounts/delete':  $this->delete(); break;
            case 'POST banks/accounts/default': $this->makeDefault(); break;
            case 'POST banks/accounts/toggle':  $this->toggle(); break;
            default: api_fail('Endpoint not found.', 404, 'not_found');
        }
    }

    private function index(): void
    {
        api_require_method('GET');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $accounts = [];
        $total = 0.0;
        foreach (Banking::accountsForUser($this->conn, $uid) as $row) {
            $accounts[] = api_bank_account_public($this->conn, $uid, $row);
            if ((int) $row['is_active'] === 1) $total += (float) $row['current_balance'];
        }
        api_respond([
            'accounts' => $accounts,
            'count' => count($accounts),
            'total_balance' => api_money_out($total),
        ]);
    }

    private function detail(): void
    {
        api_require_method('GET');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        $id = Security::validateInt(api_query('id'));
        if (!$id) api_fail('Invalid bank account.', 422, 'invalid_id');
        $account = Banking::getAccount($this->conn, $uid, $id);
        if (!$account) api_fail('Bank account not found.', 404, 'not_found');

        $rows = Security::fetchAll($this->conn,
            "SELECT id, transaction_type, source_type, source_id, amount, balance_after, transaction_date, description, created_at
               FROM bank_transactions
              WHERE bank_account_id = ? AND user_id = ?
              ORDER BY transaction_date DESC, id DESC LIMIT 100", [$id, $uid], 'ii');
        $transactions = array_map(fn(array $r): array => [
            'id' => (int) $r['id'],
            'transaction_type' => (string) $r['transaction_type'],
            'source_type' => (string) $r['source_type'],
            'source_id' => $r['source_id'] !== null ? (int) $r['source_id'] : null,
            'amount' => api_money_out($r['amount']),
            'balance_after' => api_money_out($r['balance_after']),
            'transaction_date' => (string) $r['transaction_date'],
            'description' => (string) ($r['description'] ?? ''),
            'created_at' => (string) $r['created_at'],
        ], $rows);

        api_respond([
            'account' => api_bank_account_public($this->conn, $uid, $account),
            'transactions' => $transactions,
        ]);
    }

    private function ensureConfirm(array $in, string $accountNumber): void
    {
        if (array_key_exists('confirm_account_number', $in)) {
            $confirm = trim((string) ($in['confirm_account_number'] ?? ''));
            $digits = preg_replace('/[\s\-]/', '', $accountNumber);
            $confirmDigits = preg_replace('/[\s\-]/', '', $confirm);
            if ($confirmDigits !== '' && !hash_equals((string) $digits, (string) $confirmDigits)) {
                api_fail('Account numbers do not match.', 422, 'account_mismatch');
            }
        }
    }

    private function create(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'bank_write');
        $in = api_input();

        $accountNumber = api_str($in, 'account_number');
        $this->ensureConfirm($in, $accountNumber);

        $check = Banking::validateInput($in);
        if (!$check['ok']) api_fail((string) $check['error'], 422, 'validation_failed');

        $wantDefault = api_bool($in['is_default'] ?? false);
        $res = Banking::createAccount($this->conn, $uid, $check['data'], $wantDefault);
        if (!$res['ok']) {
            $msg = (string) ($res['error'] ?? 'Could not save the bank account.');
            api_fail($msg, strpos($msg, 'already added') !== false ? 409 : 422, 'bank_create_failed');
        }
        $account = Banking::getAccount($this->conn, $uid, (int) $res['id']);
        api_respond(['account' => api_bank_account_public($this->conn, $uid, $account)], 'Bank account added.', 201);
    }

    private function update(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'bank_write');
        $in = api_input();
        $id = Security::validateInt($in['id'] ?? api_query('id'));
        if (!$id) api_fail('Invalid bank account.', 422, 'invalid_id');

        $account = Banking::getAccount($this->conn, $uid, $id);
        if (!$account) api_fail('Bank account not found.', 404, 'not_found');

        // A blank account number on edit keeps the existing one. The full number
        // is never sent to the client, so it is never echoed back in a form.
        $newNumber = api_str($in, 'account_number');
        $confirm = api_str($in, 'confirm_account_number');
        if ($newNumber === '' && $confirm === '') {
            $in['account_number'] = (string) $account['account_number'];
        } else {
            if ($confirm !== '') $this->ensureConfirm($in, $newNumber);
        }

        $check = Banking::validateInput($in);
        if (!$check['ok']) api_fail((string) $check['error'], 422, 'validation_failed');

        $wantDefault = array_key_exists('is_default', $in) ? api_bool($in['is_default']) : ((int) $account['is_default'] === 1);
        $wantActive = array_key_exists('is_active', $in) ? api_bool($in['is_active']) : ((int) $account['is_active'] === 1);

        $res = Banking::updateAccount($this->conn, $uid, $id, $check['data'], $wantDefault, $wantActive);
        if (!$res['ok']) {
            $msg = (string) ($res['error'] ?? 'Could not update the bank account.');
            $status = strpos($msg, 'not found') !== false ? 404 : (strpos($msg, 'already added') !== false ? 409 : 422);
            api_fail($msg, $status, 'bank_update_failed');
        }
        $fresh = Banking::getAccount($this->conn, $uid, $id);
        api_respond(['account' => api_bank_account_public($this->conn, $uid, $fresh)], 'Bank account updated.');
    }

    private function validIdInput(): int
    {
        $in = api_input();
        $id = Security::validateInt($in['id'] ?? api_query('id'));
        if (!$id) api_fail('Invalid bank account.', 422, 'invalid_id');
        return $id;
    }

    private function delete(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'bank_write');
        $id = $this->validIdInput();
        if (!Banking::getAccount($this->conn, $uid, $id)) {
            api_fail('Bank account not found.', 404, 'not_found');
        }
        $res = Banking::deleteAccount($this->conn, $uid, $id);
        if (!$res['ok']) {
            $msg = (string) ($res['error'] ?? 'Could not delete the bank account.');
            api_fail($msg, strpos($msg, 'not found') !== false ? 404 : 422, 'bank_delete_failed');
        }
        api_respond(['deleted' => true, 'id' => $id], 'Bank account deleted.');
    }

    private function makeDefault(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'bank_write');
        $id = $this->validIdInput();
        $res = Banking::setDefault($this->conn, $uid, $id);
        if (!$res['ok']) {
            $msg = (string) ($res['error'] ?? 'Could not set the default account.');
            api_fail($msg, strpos($msg, 'not found') !== false ? 404 : 422, 'bank_default_failed');
        }
        api_respond(['id' => $id, 'is_default' => true], 'Default bank account updated.');
    }

    private function toggle(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'bank_write');
        $id = $this->validIdInput();
        $res = Banking::toggleActive($this->conn, $uid, $id);
        if (!$res['ok']) {
            $msg = (string) ($res['error'] ?? 'Could not change the account status.');
            api_fail($msg, strpos($msg, 'not found') !== false ? 404 : 422, 'bank_toggle_failed');
        }
        $active = (int) ($res['is_active'] ?? 0) === 1;
        api_respond(['id' => $id, 'is_active' => $active], $active ? 'Bank account activated.' : 'Bank account deactivated.');
    }
}
