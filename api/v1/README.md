# Expense Tracker Mobile API v1

REST API used by the native Android app. It shares the existing MySQL database,
domain classes (`Banking`, `Savings`, `Security`) and authentication rules with
the PHP website, so a user can start on one client and continue on the other.

- **Base URL:** `/ExpenseTracker/api/v1/index.php?route=<route>`
- **Auth:** `Authorization: Bearer <token>` (returned by `auth/login` or `auth/otp/verify`)
- **Content type:** JSON request and response bodies
- **Tokens:** 128-char random tokens, stored only as SHA-256 hashes in `api_tokens`,
  with a 30-day sliding expiry. Password change and logout revoke tokens.
- **Migration:** `migrations/mobile_api.sql` creates `api_tokens`.

## Response envelope

```json
{ "success": true, "message": "OK", "data": { } }
{ "success": false, "error": "Human readable message", "code": "machine_code" }
```

HTTP status codes: `200` OK, `401` missing/invalid token, `403` forbidden,
`404` not found, `409` conflict, `422` validation error, `429` rate limited,
`500/503` server/database errors.

## Routes

### Public

| Method | Route | Body / query |
| --- | --- | --- |
| GET | `health` | — |
| POST | `auth/register` | `name`, `email`, `mobile_number`, `password` |
| POST | `auth/login` | `identifier` (email or mobile), `password`, `device_name` |
| POST | `auth/otp/request` | `identifier` |
| POST | `auth/otp/resend` | `email` |
| POST | `auth/otp/verify` | `email`, `otp`, `device_name` |
| GET | `meta` | — (categories, icons, colors, payment methods, budgets) |

### Authenticated

| Method | Route | Notes |
| --- | --- | --- |
| POST | `auth/logout` | Revokes the current token |
| GET | `me` | Profile, onboarding flags, record counts |
| POST | `me/update` | `name`, `email`, `mobile_number`, optional `monthly_budget` |
| POST | `me/password` | `current_password`, `new_password`, `confirm_password`; revokes all tokens |
| POST | `me/verify-password` | `password`; confirms the password for the Android Piggy Bank fallback. No token is issued. Rate-limited (10 per 300 s). |
| POST | `onboarding/profile` | `name`, `mobile_number`, `monthly_budget` |
| POST | `onboarding/bank` | Optional first bank account |
| POST | `onboarding/skip` | Completes onboarding without a bank account |
| GET | `dashboard` | Totals, budget, Piggy summary, charts, recent activity |
| GET | `expenses` | Filters: `month`, `category`, `search`, `from`, `to`, `limit`, `offset` |
| POST | `expenses` | `title`, `amount`, `category`, `expense_date`, optional `note`, `payment_method`, `bank_account_id` |
| POST | `expenses/update` | `id` + fields |
| POST | `expenses/delete` | `id` |
| GET | `incomes` | Same filters as expenses |
| POST | `incomes` | Same fields as expenses |
| POST | `incomes/update` | `id` + fields |
| POST | `incomes/delete` | `id` |
| GET | `budget` | `month` (YYYY-MM) |
| POST | `budget` | `month`, `amount` |
| GET | `savings` | Piggy Bank goals, totals, auto-save setting, history |
| GET | `savings/goal` | `id` |
| POST | `savings/goals` | `name`, `target_amount`, `target_date`, optional `icon`, `color`, `notes` |
| POST | `savings/goals/update` | `id` + fields |
| POST | `savings/goals/delete` | `id` |
| POST | `savings/deposit` | `goal_id`, `amount`, optional `note`, `bank_account_id` |
| POST | `savings/withdraw` | `goal_id`, `amount`, optional `note` |
| POST | `savings/settings` | Auto-save / round-up settings |
| GET | `banks/accounts` | Accounts + summary |
| GET | `banks/accounts/detail` | `id` |
| POST | `banks/accounts` | Bank account fields |
| POST | `banks/accounts/update` | `id` + fields |
| POST | `banks/accounts/delete` | `id` |
| POST | `banks/accounts/default` | `id` |
| POST | `banks/accounts/toggle` | `id`, active flag |
| GET | `reports` | `month`; summary, categories, 12-month series, top expenses |

## Password verification endpoint

`POST me/verify-password` is used only by the Android Piggy Bank lock when the
user chooses the password fallback. It requires a valid Bearer token, verifies
the account password with `password_verify`, never returns or creates a token,
and is rate-limited per user.

## Tests

`tests/mobile_api_test.php` exercises every route end-to-end against the live
Apache/MySQL stack, including isolation between users, OTP activation, token
revocation and `me/verify-password`. It creates and removes its own test users.

```bash
C:\xampp\php\php.exe tests\mobile_api_test.php "http://127.0.0.1:8080/ExpenseTracker/api/v1/index.php"
# API test result: 134 passed, 0 failed
```
