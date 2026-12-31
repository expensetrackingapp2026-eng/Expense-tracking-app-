package com.expensetracker.app.data

import com.google.gson.JsonElement

data class ApiEnvelope<T>(
    val success: Boolean = false,
    val data: T? = null,
    val message: String? = null,
    val error: String? = null,
    val code: String? = null,
)

data class UserDto(
    val id: Int = 0,
    val name: String = "",
    val email: String = "",
    val mobile_number: String? = null,
    val email_verified: Boolean = false,
    val onboarding_completed: Boolean = false,
    val onboarding_step: String = "profile",
    val monthly_budget: Double = 0.0,
)

data class AuthData(
    val token: String? = null,
    val expires_at: String? = null,
    val user: UserDto? = null,
    val requires_otp: Boolean? = null,
    val email: String? = null,
    val purpose: String? = null,
    val activated: Boolean? = null,
    val message: String? = null,
)

data class MeData(
    val user: UserDto? = null,
    val counts: CountsDto? = null,
)

data class CountsDto(
    val expenses: Int = 0,
    val incomes: Int = 0,
    val bank_accounts: Int = 0,
    val savings_goals: Int = 0,
)

data class BankOption(val name: String = "", val code: String = "")

data class IconOption(val key: String = "", val emoji: String = "")

data class MetaData(
    val expense_categories: List<String> = emptyList(),
    val income_categories: List<String> = emptyList(),
    val banks: List<BankOption> = emptyList(),
    val account_types: List<String> = emptyList(),
    val savings_categories: List<String> = emptyList(),
    val savings_icons: List<IconOption> = emptyList(),
    val savings_frequencies: List<String> = emptyList(),
    val currency: String = "INR",
    val currency_symbol: String = "₹",
)

data class DashboardUser(val id: Int = 0, val name: String = "")

data class BudgetSummary(
    val monthly_budget: Double = 0.0,
    val spent: Double = 0.0,
    val remaining: Double = 0.0,
    val percent: Double = 0.0,
    val over_budget: Boolean = false,
)

data class PiggySummary(
    val goals: Int = 0,
    val active: Int = 0,
    val completed: Int = 0,
    val total_saved: Double = 0.0,
    val locked: Double = 0.0,
    val deposited: Double = 0.0,
    val withdrawn: Double = 0.0,
    val target_total: Double = 0.0,
    val progress: Double = 0.0,
)

data class GoalTotals(
    val target: Double = 0.0,
    val saved: Double = 0.0,
    val percent: Double = 0.0,
)

data class ChartSeries(
    val labels: List<String> = emptyList(),
    val expense: List<Double> = emptyList(),
    val income: List<Double> = emptyList(),
)

data class CategoryTotal(
    val category: String = "",
    val total: Double = 0.0,
    val count: Int = 0,
    val percent: Double = 0.0,
)

data class RecentTxn(
    val kind: String = "expense",
    val id: Int = 0,
    val title: String = "",
    val category: String = "",
    val amount: Double = 0.0,
    val date: String = "",
)

data class BankSummary(
    val count: Int = 0,
    val total_balance: Double = 0.0,
)

data class DashboardData(
    val user: DashboardUser = DashboardUser(),
    val month: String = "",
    val today: String = "",
    val balance: Double = 0.0,
    val available_balance: Double = 0.0,
    val total_income: Double = 0.0,
    val total_expenses: Double = 0.0,
    val income_month: Double = 0.0,
    val income_month_count: Int = 0,
    val expense_month: Double = 0.0,
    val expense_month_count: Int = 0,
    val expense_today: Double = 0.0,
    val expense_today_count: Int = 0,
    val savings_month: Double = 0.0,
    val budget: BudgetSummary = BudgetSummary(),
    val piggy: PiggySummary = PiggySummary(),
    val savings_goal: GoalTotals = GoalTotals(),
    val week: ChartSeries = ChartSeries(),
    val months: ChartSeries = ChartSeries(),
    val categories: List<CategoryTotal> = emptyList(),
    val recent: List<RecentTxn> = emptyList(),
    val bank: BankSummary = BankSummary(),
)

data class TransactionDto(
    val id: Int = 0,
    val type: String = "expense",
    val title: String = "",
    val amount: Double = 0.0,
    val category: String = "",
    val date: String = "",
    val description: String = "",
    val bank_account_id: Int? = null,
    val bank_name: String? = null,
    val bank_nickname: String? = null,
    val created_at: String = "",
)

data class TransactionsData(
    val items: List<TransactionDto> = emptyList(),
    val count: Int = 0,
    val total: Double = 0.0,
    val total_count: Int = 0,
    val type: String = "expense",
)

data class TransactionMutationData(
    val item: TransactionDto? = null,
    val deleted: Boolean? = null,
    val id: Int? = null,
)

data class BankAccountDto(
    val id: Int = 0,
    val bank_name: String = "",
    val bank_code: String = "",
    val account_holder_name: String = "",
    val account_number_masked: String = "",
    val ifsc_code: String = "",
    val account_type: String = "",
    val branch_name: String = "",
    val opening_balance: Double = 0.0,
    val current_balance: Double = 0.0,
    val nickname: String = "",
    val display_name: String = "",
    val is_default: Boolean = false,
    val is_active: Boolean = true,
    val has_linked_transactions: Boolean = false,
    val linked_transactions_count: Int = 0,
    val created_at: String = "",
)

data class BanksData(
    val accounts: List<BankAccountDto> = emptyList(),
    val count: Int = 0,
    val total_balance: Double = 0.0,
)

data class BankLedgerTxn(
    val id: Int = 0,
    val transaction_type: String = "",
    val source_type: String = "",
    val source_id: Int? = null,
    val amount: Double = 0.0,
    val balance_after: Double = 0.0,
    val transaction_date: String = "",
    val description: String = "",
    val created_at: String = "",
)

data class BankDetailData(
    val account: BankAccountDto = BankAccountDto(),
    val transactions: List<BankLedgerTxn> = emptyList(),
)

data class BankMutationData(
    val account: BankAccountDto? = null,
    val deleted: Boolean? = null,
    val id: Int? = null,
    val is_default: Boolean? = null,
    val is_active: Boolean? = null,
)

data class DailyAmount(
    val day: Int = 0,
    val amount: Double = 0.0,
    val cumulative: Double = 0.0,
)

data class BudgetData(
    val month: String = "",
    val month_label: String = "",
    val days_in_month: Int = 0,
    val day_of_month: Int = 0,
    val monthly_budget: Double = 0.0,
    val spent: Double = 0.0,
    val remaining: Double = 0.0,
    val percent: Double = 0.0,
    val percent_clamped: Double = 0.0,
    val over_budget: Boolean = false,
    val daily_average: Double = 0.0,
    val projected: Double = 0.0,
    val per_day_left: Double = 0.0,
    val transaction_count: Int = 0,
    val daily: List<DailyAmount> = emptyList(),
    val categories: List<CategoryTotal> = emptyList(),
)

data class ReportSummary(
    val income: Double = 0.0,
    val income_count: Int = 0,
    val expense: Double = 0.0,
    val expense_count: Int = 0,
    val net: Double = 0.0,
    val transaction_count: Int = 0,
)

data class TopExpense(
    val id: Int = 0,
    val title: String = "",
    val category: String = "",
    val amount: Double = 0.0,
    val date: String = "",
)

data class MonthReport(
    val month: String = "",
    val label: String = "",
    val short_label: String = "",
    val income: Double = 0.0,
    val expense: Double = 0.0,
    val net: Double = 0.0,
)

data class YearTotals(
    val income: Double = 0.0,
    val expense: Double = 0.0,
    val net: Double = 0.0,
)

data class ReportsData(
    val month: String = "",
    val month_label: String = "",
    val year: String = "",
    val summary: ReportSummary = ReportSummary(),
    val categories: List<CategoryTotal> = emptyList(),
    val top_expenses: List<TopExpense> = emptyList(),
    val months: List<MonthReport> = emptyList(),
    val year_totals: YearTotals = YearTotals(),
)

data class GoalDto(
    val id: Int = 0,
    val goal_name: String = "",
    val description: String = "",
    val category: String = "",
    val icon: String = "piggy",
    val icon_emoji: String = "🐷",
    val target_amount: Double = 0.0,
    val saved_amount: Double = 0.0,
    val remaining: Double = 0.0,
    val percent: Double = 0.0,
    val target_date: String? = null,
    val status: String = "active",
    val completed_at: String? = null,
    val created_at: String = "",
    val updated_at: String = "",
)

data class SavingsTxnDto(
    val id: Int = 0,
    val goal_id: Int = 0,
    val goal_name: String = "",
    val icon_emoji: String = "🐷",
    val transaction_type: String = "deposit",
    val amount: Double = 0.0,
    val balance_after: Double = 0.0,
    val transaction_date: String = "",
    val description: String = "",
)

data class SavingsSummary(
    val goals: Int = 0,
    val active: Int = 0,
    val completed: Int = 0,
    val total_saved: Double = 0.0,
    val locked: Double = 0.0,
    val free_to_move: Double = 0.0,
    val deposited: Double = 0.0,
    val withdrawn: Double = 0.0,
    val target_total: Double = 0.0,
    val progress: Double = 0.0,
)

data class SavingsSettingsDto(
    val auto_save_enabled: Boolean = false,
    val auto_save_amount: Double = 0.0,
    val auto_save_frequency: String = "monthly",
)

data class SavingsMetaDto(
    val categories: List<String> = emptyList(),
    val icons: List<IconOption> = emptyList(),
    val frequencies: List<String> = emptyList(),
)

data class SavingsData(
    val summary: SavingsSummary = SavingsSummary(),
    val available_balance: Double = 0.0,
    val goals: List<GoalDto> = emptyList(),
    val transactions: List<SavingsTxnDto> = emptyList(),
    val settings: SavingsSettingsDto = SavingsSettingsDto(),
    val meta: SavingsMetaDto = SavingsMetaDto(),
)

data class GoalMutationData(
    val goal: GoalDto? = null,
    val available_balance: Double = 0.0,
    val balance_after: Double? = null,
    val completed: Boolean? = null,
    val duplicate: Boolean? = null,
    val deleted: Boolean? = null,
    val id: Int? = null,
)

data class SavingsSettingsData(
    val settings: SavingsSettingsDto = SavingsSettingsDto(),
)

data class VerifyPasswordData(val verified: Boolean = false)

data class RawData(val data: JsonElement? = null)
