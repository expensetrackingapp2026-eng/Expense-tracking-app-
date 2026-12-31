<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/**
 * Signed-in profile, password change and first-time onboarding.
 * Onboarding progress is stored in users.onboarding_step / onboarding_completed,
 * exactly like onboarding.php, so a user who starts on one client can finish
 * on the other.
 */
final class ProfileController
{
    private mysqli $conn;

    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        switch ($method . ' ' . $route) {
            case 'GET me':                        $this->me(); break;
            case 'POST me/update':                $this->updateProfile(); break;
            case 'POST me/password':              $this->changePassword(); break;
            case 'POST me/verify-password':       $this->verifyPassword(); break;
            case 'POST onboarding/profile':       $this->onboardingProfile(); break;
            case 'POST onboarding/bank':          $this->onboardingBank(); break;
            case 'POST onboarding/skip':          $this->onboardingSkip(); break;
            default: api_fail('Endpoint not found.', 404, 'not_found');
        }
    }

    private function me(): void
    {
        api_require_method('GET');
        $user = api_require_auth(false);
        $uid = (int) $user['id'];
        $counts = [
            'expenses' => (int) (Security::fetchOne($this->conn, "SELECT COUNT(*) c FROM expenses WHERE user_id = ?", [$uid], 'i')['c'] ?? 0),
            'incomes' => (int) (Security::fetchOne($this->conn, "SELECT COUNT(*) c FROM incomes WHERE user_id = ?", [$uid], 'i')['c'] ?? 0),
            'bank_accounts' => (int) (Security::fetchOne($this->conn, "SELECT COUNT(*) c FROM bank_accounts WHERE user_id = ?", [$uid], 'i')['c'] ?? 0),
            'savings_goals' => (int) (Security::fetchOne($this->conn, "SELECT COUNT(*) c FROM savings_goals WHERE user_id = ?", [$uid], 'i')['c'] ?? 0),
        ];
        api_respond(['user' => api_public_user($this->conn, $uid), 'counts' => $counts]);
    }

    private function updateProfile(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'profile');

        $in = api_input();
        $name = api_validate_name($in['name'] ?? '');
        $email = Security::validateEmail($in['email'] ?? '');
        $mobileRaw = api_str($in, 'mobile_number');
        $mobile = $mobileRaw === '' ? '' : Security::validateMobile($mobileRaw);

        if (!$name) api_fail('Name must be 2-100 letters, spaces, dots, hyphens or apostrophes.', 422, 'invalid_name');
        if (!$email) api_fail('Enter a valid email address.', 422, 'invalid_email');
        if ($mobileRaw !== '' && $mobile === '') api_fail('Enter a valid mobile number (10 to 15 digits) or leave it blank.', 422, 'invalid_mobile');

        $existing = Security::fetchOne($this->conn,
            "SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1", [$email, $uid], 'si');
        if ($existing) api_fail('Email already taken by another account.', 409, 'email_exists');

        if ($mobile !== '') {
            foreach (Security::findUsersByMobile($this->conn, $mobile) as $match) {
                if ((int) $match['id'] !== $uid) api_fail('That mobile number is already used by another account.', 409, 'mobile_exists');
            }
        }

        $budgetRaw = null;
        if (array_key_exists('monthly_budget', $in)) {
            $budgetRaw = api_str($in, 'monthly_budget');
            if ($budgetRaw !== '') {
                $b = filter_var($budgetRaw, FILTER_VALIDATE_FLOAT);
                if ($b === false || $b < 0 || $b > 99999999.99) {
                    api_fail('Monthly budget must be between 0 and 99,999,999.99.', 422, 'invalid_budget');
                }
                $budgetRaw = round((float) $b, 2);
            }
        }

        $ok = Security::execute($this->conn,
            "UPDATE users SET name = ?, email = ?, mobile_number = ? WHERE id = ?",
            [$name, $email, $mobile !== '' ? $mobile : null, $uid], 'sssi');
        if ($ok === false) api_fail('Could not update your profile. Please try again.', 500, 'update_failed');

        if ($budgetRaw !== null && $budgetRaw !== '') {
            $this->saveBudget((float) $budgetRaw, $uid);
        }

        api_respond(['user' => api_public_user($this->conn, $uid)], 'Profile updated.');
    }

    private function saveBudget(float $value, int $uid): void
    {
        $existing = Security::fetchOne($this->conn, "SELECT user_id FROM user_settings WHERE user_id = ?", [$uid], 'i');
        if ($existing) {
            Security::execute($this->conn, "UPDATE user_settings SET monthly_budget = ? WHERE user_id = ?", [$value, $uid], 'di');
        } else {
            Security::insert($this->conn, "INSERT INTO user_settings(user_id, monthly_budget) VALUES(?, ?)", [$uid, $value], 'id');
        }
    }

    private function changePassword(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_user_write_limit($uid, 'profile');

        $in = api_input();
        $current = (string) ($in['current_password'] ?? '');
        $new = (string) ($in['new_password'] ?? '');
        $confirm = (string) ($in['confirm_password'] ?? '');

        $row = Security::fetchOne($this->conn, "SELECT password FROM users WHERE id = ?", [$uid], 'i');
        if (!$row || !Security::verifyPassword($current, (string) $row['password'])) {
            api_fail('Current password is incorrect.', 422, 'invalid_current_password');
        }
        if ($new !== $confirm) api_fail('New passwords do not match.', 422, 'password_mismatch');
        $pw = Security::validatePassword($new);
        if (!$pw['valid']) api_fail((string) $pw['error'], 422, 'weak_password');

        $hashed = Security::hashPassword($new);
        if (Security::execute($this->conn, "UPDATE users SET password = ? WHERE id = ?", [$hashed, $uid], 'si') === false) {
            api_fail('Could not change the password. Please try again.', 500, 'update_failed');
        }
        api_revoke_all_tokens($this->conn, $uid);
        api_respond(['reauth_required' => true], 'Password changed. Please log in again.');
    }

    /**
     * Confirms the signed-in user's current password without issuing a new
     * token. Used by the Android app as a secure fallback when biometric or
     * device-credential unlock is unavailable (for example on the Piggy Bank
     * lock screen). Passwords are checked against the existing bcrypt hash.
     */
    private function verifyPassword(): void
    {
        api_require_method('POST');
        $user = api_require_auth(true);
        $uid = (int) $user['id'];
        api_rate_limit('api_verify_pw_' . $uid, 10, 300);

        $password = (string) (api_input()['password'] ?? '');
        if ($password === '') api_fail('Enter your account password.', 422, 'missing_password');

        $row = Security::fetchOne($this->conn, "SELECT password FROM users WHERE id = ? LIMIT 1", [$uid], 'i');
        if (!$row || !Security::verifyPassword($password, (string) $row['password'])) {
            api_fail('Incorrect password.', 422, 'invalid_password');
        }
        api_respond(['verified' => true], 'Password verified.');
    }

    private function onboardingProfile(): void
    {
        api_require_method('POST');
        $user = api_require_auth(false);
        $uid = (int) $user['id'];
        api_rate_limit('api_onboarding_' . $uid, 30, 300);

        if ((int) $user['onboarding_completed'] === 1) {
            api_fail('Onboarding is already complete.', 409, 'already_onboarded');
        }

        $in = api_input();
        $name = api_validate_name($in['name'] ?? '');
        $mobileRaw = api_str($in, 'mobile_number');
        $mobile = $mobileRaw === '' ? '' : Security::validateMobile($mobileRaw);
        $budgetInput = api_str($in, 'monthly_budget');

        if (!$name) api_fail('Name must be 2-100 letters, spaces, dots, hyphens or apostrophes.', 422, 'invalid_name');
        if ($mobileRaw !== '' && $mobile === '') api_fail('Enter a valid mobile number (10 to 15 digits) or leave it blank.', 422, 'invalid_mobile');

        $budget = null;
        if ($budgetInput !== '') {
            $b = filter_var($budgetInput, FILTER_VALIDATE_FLOAT);
            if ($b === false || $b < 0 || $b > 99999999.99) {
                api_fail('Monthly budget must be between 0 and 99,999,999.99.', 422, 'invalid_budget');
            }
            $budget = round((float) $b, 2);
        }

        if ($mobile !== '') {
            foreach (Security::findUsersByMobile($this->conn, $mobile) as $match) {
                if ((int) $match['id'] !== $uid) api_fail('That mobile number is already used by another account.', 409, 'mobile_exists');
            }
        }

        $ok = Security::execute($this->conn,
            "UPDATE users SET name = ?, mobile_number = ?, onboarding_step = 'bank' WHERE id = ?",
            [$name, $mobile !== '' ? $mobile : null, $uid], 'ssi');
        if ($ok === false) api_fail('Could not save your profile. Please try again.', 500, 'update_failed');

        if ($budget !== null) $this->saveBudget($budget, $uid);
        api_respond(['user' => api_public_user($this->conn, $uid), 'next_step' => 'bank'], 'Profile saved.');
    }

    private function completeOnboarding(int $uid): void
    {
        Security::execute($this->conn,
            "UPDATE users SET onboarding_completed = 1, onboarding_step = 'done', onboarding_completed_at = NOW() WHERE id = ?",
            [$uid], 'i');
    }

    private function onboardingSkip(): void
    {
        api_require_method('POST');
        $user = api_require_auth(false);
        $uid = (int) $user['id'];
        api_rate_limit('api_onboarding_' . $uid, 30, 300);
        if ((int) $user['onboarding_completed'] === 1) {
            api_fail('Onboarding is already complete.', 409, 'already_onboarded');
        }
        $this->completeOnboarding($uid);
        api_respond(['user' => api_public_user($this->conn, $uid)], 'Onboarding complete. You can add a bank account later.');
    }

    private function onboardingBank(): void
    {
        api_require_method('POST');
        $user = api_require_auth(false);
        $uid = (int) $user['id'];
        api_rate_limit('api_onboarding_' . $uid, 30, 300);
        if ((int) $user['onboarding_completed'] === 1) {
            api_fail('Onboarding is already complete. Add accounts from Bank Accounts.', 409, 'already_onboarded');
        }

        $in = api_input();
        $check = Banking::validateInput($in);
        if (!$check['ok']) api_fail((string) $check['error'], 422, 'validation_failed');

        $res = Banking::createAccount($this->conn, $uid, $check['data'], true);
        if (!$res['ok']) {
            $msg = (string) ($res['error'] ?? 'Could not save the bank account.');
            api_fail($msg, strpos($msg, 'already added') !== false ? 409 : 422, 'bank_create_failed');
        }
        $this->completeOnboarding($uid);
        $account = Banking::getAccount($this->conn, $uid, (int) $res['id']);
        api_respond([
            'user' => api_public_user($this->conn, $uid),
            'account' => $account ? api_bank_account_public($this->conn, $uid, $account) : null,
        ], 'Bank account added. Welcome to Expense Tracker.');
    }
}
