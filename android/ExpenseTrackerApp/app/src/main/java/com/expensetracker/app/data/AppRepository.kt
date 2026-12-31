package com.expensetracker.app.data

import com.google.gson.GsonBuilder
import java.io.IOException
import java.util.UUID

data class CachedResult<T>(val data: T, val fromCache: Boolean)

/**
 * Single source of truth for app screens. Online calls go through Retrofit to
 * the PHP API; dashboard and transaction lists fall back to Room cache when
 * the network is unavailable. Savings goals are deliberately never cached on
 * disk so the Piggy Bank stays protected while locked.
 */
class AppRepository(
    private val executor: ApiExecutor,
    private val database: AppDatabase,
) {
    private val gson = GsonBuilder().create()
    private val dao = database.cacheDao()

    private suspend fun cacheSnapshot(key: String, json: String) {
        runCatching { dao.saveSnapshot(CachedSnapshotEntity(key, json, System.currentTimeMillis())) }
    }

    private suspend fun readSnapshot(key: String): String? =
        runCatching { dao.snapshot(key)?.json }.getOrNull()

    private suspend fun clearVolatileCache() {
        runCatching {
            dao.clearTransactions()
            dao.clearVolatileSnapshots()
        }
    }

    private suspend inline fun <reified T> mutate(route: String, body: Map<String, Any?>): T {
        val result = executor.postReq<T>(route, body)
        clearVolatileCache()
        return result
    }

    // ── Authentication ────────────────────────────────────────────

    suspend fun login(identifier: String, password: String, deviceName: String): AuthData {
        val data = executor.postReq<AuthData>(
            "auth/login",
            mapOf("identifier" to identifier, "password" to password, "device_name" to deviceName),
        )
        data.user?.let { cacheSnapshot(KEY_USER, gson.toJson(it)) }
        return data
    }

    suspend fun register(
        name: String,
        email: String,
        mobile: String,
        password: String,
    ): AuthData = executor.postReq(
        "auth/register",
        mapOf("name" to name, "email" to email, "mobile_number" to mobile, "password" to password),
    )

    suspend fun requestOtp(identifier: String): AuthData =
        executor.postReq("auth/otp/request", mapOf("identifier" to identifier))

    suspend fun resendOtp(email: String): AuthData =
        executor.postReq("auth/otp/resend", mapOf("email" to email))

    suspend fun verifyOtp(email: String, otp: String, deviceName: String): AuthData {
        val data = executor.postReq<AuthData>(
            "auth/otp/verify",
            mapOf("email" to email, "otp" to otp, "device_name" to deviceName),
        )
        data.user?.let { cacheSnapshot(KEY_USER, gson.toJson(it)) }
        return data
    }

    suspend fun logout() {
        runCatching { executor.postReq<RawData>("auth/logout", emptyMap()) }
        clearVolatileCache()
    }

    suspend fun me(): MeData {
        return try {
            val me = executor.getReq<MeData>("me")
            me.user?.let { cacheSnapshot(KEY_USER, gson.toJson(it)) }
            me
        } catch (e: IOException) {
            val cached = readSnapshot(KEY_USER)?.let { runCatching { gson.fromJson(it, UserDto::class.java) }.getOrNull() }
            if (cached != null) MeData(user = cached) else throw e
        }
    }

    suspend fun updateProfile(
        name: String,
        email: String,
        mobile: String,
        monthlyBudget: String?,
    ): UserDto {
        val body = mutableMapOf<String, Any?>(
            "name" to name,
            "email" to email,
            "mobile_number" to mobile,
        )
        if (monthlyBudget != null) body["monthly_budget"] = monthlyBudget
        val result = mutate<MeData>("me/update", body)
        val user = result.user ?: throw ApiException("invalid_response", "Profile update returned no user.", 500)
        cacheSnapshot(KEY_USER, gson.toJson(user))
        return user
    }

    suspend fun changePassword(current: String, new: String, confirm: String): RawData =
        executor.postReq("me/password", mapOf(
            "current_password" to current,
            "new_password" to new,
            "confirm_password" to confirm,
        ))

    suspend fun verifyPassword(password: String): Boolean =
        executor.postReq<VerifyPasswordData>("me/verify-password", mapOf("password" to password)).verified

    suspend fun onboardingProfile(name: String, mobile: String, monthlyBudget: String): AuthData {
        val result = executor.postReq<AuthData>(
            "onboarding/profile",
            mapOf("name" to name, "mobile_number" to mobile, "monthly_budget" to monthlyBudget),
        )
        result.user?.let { cacheSnapshot(KEY_USER, gson.toJson(it)) }
        return result
    }

    suspend fun onboardingBank(fields: Map<String, Any?>): AuthData {
        val result = executor.postReq<AuthData>("onboarding/bank", fields)
        result.user?.let { cacheSnapshot(KEY_USER, gson.toJson(it)) }
        return result
    }

    suspend fun onboardingSkip(): UserDto {
        val result = executor.postReq<MeData>("onboarding/skip", emptyMap())
        val user = result.user ?: throw ApiException("invalid_response", "Onboarding returned no user.", 500)
        cacheSnapshot(KEY_USER, gson.toJson(user))
        return user
    }

    // ── Meta, dashboard, budget, reports ──────────────────────────

    suspend fun meta(): CachedResult<MetaData> {
        return try {
            val meta = executor.getReq<MetaData>("meta")
            cacheSnapshot("meta", gson.toJson(meta))
            CachedResult(meta, false)
        } catch (e: IOException) {
            val cached = readSnapshot("meta")?.let { runCatching { gson.fromJson(it, MetaData::class.java) }.getOrNull() }
            if (cached != null) CachedResult(cached, true) else throw e
        }
    }

    suspend fun dashboard(maskPiggyForCache: Boolean): CachedResult<DashboardData> {
        return try {
            val data = executor.getReq<DashboardData>("dashboard")
            val cacheCopy = if (maskPiggyForCache) {
                data.copy(piggy = PiggySummary(), savings_goal = GoalTotals())
            } else data
            cacheSnapshot("dashboard", gson.toJson(cacheCopy))
            CachedResult(data, false)
        } catch (e: IOException) {
            val cached = readSnapshot("dashboard")?.let { runCatching { gson.fromJson(it, DashboardData::class.java) }.getOrNull() }
            if (cached != null) CachedResult(cached, true) else throw e
        }
    }

    suspend fun budget(month: String): BudgetData =
        executor.getReq("budget", mapOf("month" to month))

    suspend fun saveBudget(amount: String): BudgetData =
        mutate("budget", mapOf("monthly_budget" to amount))

    suspend fun reports(month: String): ReportsData =
        executor.getReq("reports", mapOf("month" to month))

    // ── Expenses and incomes ──────────────────────────────────────

    suspend fun transactions(
        type: String,
        month: String,
        category: String,
        query: String,
    ): CachedResult<TransactionsData> {
        val params = buildMap {
            if (month.isNotBlank()) put("month", month)
            if (category.isNotBlank()) put("category", category)
            if (query.isNotBlank()) put("q", query)
            put("limit", "200")
        }
        val cacheKey = listOf(type, month, category, query).joinToString("|")
        return try {
            val data = executor.getReq<TransactionsData>(if (type == "income") "incomes" else "expenses", params)
            runCatching {
                dao.saveTransactions(CachedTransactionsEntity(cacheKey, gson.toJson(data), System.currentTimeMillis()))
            }
            CachedResult(data, false)
        } catch (e: IOException) {
            val cached = runCatching { dao.transactions(cacheKey)?.json }.getOrNull()
                ?.let { runCatching { gson.fromJson(it, TransactionsData::class.java) }.getOrNull() }
            if (cached != null) CachedResult(cached, true) else throw e
        }
    }

    suspend fun saveTransaction(
        type: String,
        editingId: Int?,
        title: String,
        amount: String,
        category: String,
        date: String,
        description: String,
        bankAccountId: Int?,
    ): TransactionDto {
        val base = if (type == "income") "incomes" else "expenses"
        val route = if (editingId == null) base else "$base/update"
        val dateKey = if (type == "income") "income_date" else "expense_date"
        val body = mutableMapOf<String, Any?>(
            "title" to title,
            "amount" to amount,
            "category" to category,
            dateKey to date,
            "description" to description,
            "bank_account_id" to (bankAccountId?.toString() ?: ""),
        )
        if (editingId != null) body["id"] = editingId
        val result = mutate<TransactionMutationData>(route, body)
        return result.item ?: throw ApiException("invalid_response", "The saved transaction was not returned.", 500)
    }

    suspend fun deleteTransaction(type: String, id: Int): RawData {
        val base = if (type == "income") "incomes" else "expenses"
        return mutate("$base/delete", mapOf("id" to id))
    }

    // ── Bank accounts ────────────────────────────────────────────

    suspend fun banks(): BanksData = executor.getReq("banks/accounts")

    suspend fun bankDetail(id: Int): BankDetailData =
        executor.getReq("banks/accounts/detail", mapOf("id" to id.toString()))

    suspend fun createBank(fields: Map<String, Any?>): BankAccountDto =
        mutate<BankMutationData>("banks/accounts", fields).account
            ?: throw ApiException("invalid_response", "The new bank account was not returned.", 500)

    suspend fun updateBank(id: Int, fields: Map<String, Any?>): BankAccountDto {
        val body = fields.toMutableMap()
        body["id"] = id
        return mutate<BankMutationData>("banks/accounts/update", body).account
            ?: throw ApiException("invalid_response", "The updated bank account was not returned.", 500)
    }

    suspend fun deleteBank(id: Int): RawData =
        mutate("banks/accounts/delete", mapOf("id" to id))

    suspend fun setDefaultBank(id: Int): RawData =
        mutate("banks/accounts/default", mapOf("id" to id))

    suspend fun toggleBank(id: Int): RawData =
        mutate("banks/accounts/toggle", mapOf("id" to id))

    // ── Piggy Bank / savings ─────────────────────────────────────

    suspend fun savings(): SavingsData = executor.getReq("savings")

    suspend fun createGoal(fields: Map<String, Any?>): GoalMutationData =
        mutate("savings/goals", fields)

    suspend fun updateGoal(id: Int, fields: Map<String, Any?>): GoalMutationData {
        val body = fields.toMutableMap()
        body["id"] = id
        return mutate("savings/goals/update", body)
    }

    suspend fun deleteGoal(id: Int): GoalMutationData =
        mutate("savings/goals/delete", mapOf("id" to id))

    suspend fun deposit(goalId: Int, amount: String, note: String): GoalMutationData =
        mutate(
            "savings/deposit",
            mapOf(
                "goal_id" to goalId,
                "amount" to amount,
                "description" to note,
                "request_id" to UUID.randomUUID().toString(),
            ),
        )

    suspend fun withdraw(goalId: Int, amount: String, note: String): GoalMutationData =
        mutate(
            "savings/withdraw",
            mapOf(
                "goal_id" to goalId,
                "amount" to amount,
                "description" to note,
                "request_id" to UUID.randomUUID().toString(),
            ),
        )

    suspend fun saveSavingsSettings(enabled: Boolean, amount: String, frequency: String): SavingsSettingsDto =
        mutate<SavingsSettingsData>(
            "savings/settings",
            mapOf(
                "auto_save_enabled" to enabled,
                "auto_save_amount" to amount,
                "auto_save_frequency" to frequency,
            ),
        ).settings

    companion object {
        private const val KEY_USER = "me_user"
    }
}
