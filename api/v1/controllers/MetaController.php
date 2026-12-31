<?php
declare(strict_types=1);
if (!defined('MOBILE_API')) { http_response_code(403); exit('Direct access not allowed.'); }

/** Public option lists shared by website and Android (no user data). */
final class MetaController
{
    private mysqli $conn;
    public function __construct(mysqli $conn) { $this->conn = $conn; }

    public function handle(string $method, string $route): void
    {
        if ($method !== 'GET' || $route !== 'meta') api_fail('Endpoint not found.', 404, 'not_found');

        $icons = [];
        foreach (Savings::icons() as $key => $emoji) {
            $icons[] = ['key' => $key, 'emoji' => $emoji];
        }
        $banks = [];
        foreach (Banking::BANKS as $bank) {
            $banks[] = ['name' => $bank, 'code' => Banking::bankCode($bank)];
        }

        api_respond([
            'expense_categories' => ['Food', 'Travel', 'Shopping', 'Bills', 'Others'],
            'income_categories' => Security::incomeCategories(),
            'banks' => $banks,
            'account_types' => Banking::TYPES,
            'savings_categories' => Savings::categories(),
            'savings_icons' => $icons,
            'savings_frequencies' => ['daily', 'weekly', 'monthly', 'custom'],
            'monthly_budget_max' => 99999999.99,
            'currency' => 'INR',
            'currency_symbol' => '₹',
        ]);
    }
}
