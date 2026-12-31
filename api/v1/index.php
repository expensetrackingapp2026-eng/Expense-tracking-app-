<?php
/**
 * Expense Tracker REST API — front controller.
 *
 * Base URL:  /ExpenseTracker/api/v1/index.php?route=<route>
 * Auth:      Authorization: Bearer <token from auth/login or auth/otp/verify>
 * Docs:      api/v1/README.md
 *
 * The routes only validate input and call the existing domain classes
 * (Banking, Savings, Security) and prepared SQL, so the website and the
 * Android app always share the same MySQL data.
 */
declare(strict_types=1);

define('MOBILE_API', true);
require_once __DIR__ . '/bootstrap.php';

$route = trim((string) ($_GET['route'] ?? ''), '/');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    if ($route === 'health' && $method === 'GET') {
        $dbOk = false;
        try {
            $res = $conn->query('SELECT 1 AS ok');
            $dbOk = $res && (int) ($res->fetch_assoc()['ok'] ?? 0) === 1;
        } catch (Throwable $e) {
            $dbOk = false;
        }
        if (!$dbOk) {
            api_fail('Database is not reachable.', 503, 'database_unavailable');
        }
        api_respond([
            'status' => 'ok',
            'service' => 'expense-tracker-api',
            'version' => API_VERSION,
            'time' => date('c'),
            'database' => 'connected',
        ]);
    }

    $prefix = strtolower(explode('/', $route)[0] ?? '');
    $controllers = [
        'auth'       => 'AuthController.php',
        'me'         => 'ProfileController.php',
        'onboarding' => 'ProfileController.php',
        'meta'       => 'MetaController.php',
        'dashboard'  => 'DashboardController.php',
        'expenses'   => 'TransactionsController.php',
        'incomes'    => 'TransactionsController.php',
        'budget'     => 'BudgetController.php',
        'savings'    => 'SavingsController.php',
        'banks'      => 'BankController.php',
        'reports'    => 'ReportsController.php',
    ];

    if ($route === '' || !isset($controllers[$prefix])) {
        api_fail('Endpoint not found.', 404, 'not_found');
    }

    require_once __DIR__ . '/controllers/' . $controllers[$prefix];
    $class = null;
    foreach (['AuthController', 'ProfileController', 'MetaController', 'DashboardController',
              'TransactionsController', 'BudgetController', 'SavingsController',
              'BankController', 'ReportsController'] as $candidate) {
        if (strpos($controllers[$prefix], $candidate . '.php') !== false) {
            $class = $candidate;
            break;
        }
    }
    if (!$class || !class_exists($class)) {
        api_fail('Endpoint not found.', 404, 'not_found');
    }

    $controller = new $class($conn);
    $controller->handle($method, $route);
} catch (Throwable $e) {
    error_log('[MOBILE API] Unhandled: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    api_fail('Server error. Please try again.', 500, 'server_error');
}
