package com.expensetracker.app.ui

import android.os.Build
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.viewModelScope
import com.expensetracker.app.ExpenseApp
import com.expensetracker.app.data.ApiException
import com.expensetracker.app.data.AppRepository
import com.expensetracker.app.data.AuthData
import com.expensetracker.app.data.BankDetailData
import com.expensetracker.app.data.BanksData
import com.expensetracker.app.data.BudgetData
import com.expensetracker.app.data.CountsDto
import com.expensetracker.app.data.DashboardData
import com.expensetracker.app.data.MetaData
import com.expensetracker.app.data.ReportsData
import com.expensetracker.app.data.SavingsData
import com.expensetracker.app.data.SessionManager
import com.expensetracker.app.data.SessionState
import com.expensetracker.app.data.TransactionsData
import com.expensetracker.app.data.UserDto
import com.expensetracker.app.security.AppUnlockResult
import com.expensetracker.app.security.BiometricSecurityController
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import java.io.IOException

fun Throwable.userMessage(): String = when (this) {
    is ApiException -> message ?: "Request failed. Please try again."
    is IOException -> "No internet connection. Check your connection and try again."
    else -> message ?: "Something went wrong. Please try again."
}

private fun deviceName(): String =
    "${Build.MANUFACTURER} ${Build.MODEL}".trim().ifBlank { "Android device" }

// ── Authentication / onboarding / biometric app unlock ──────────

class AuthViewModel(
    private val repo: AppRepository,
    private val session: SessionManager,
    private val security: BiometricSecurityController,
) : ViewModel() {
    data class UiState(
        val loading: Boolean = false,
        val error: String? = null,
        val info: String? = null,
        val otpEmail: String? = null,
        val otpPurpose: String = "register",
        val meta: MetaData? = null,
    )

    private val _ui = MutableStateFlow(UiState())
    val ui: StateFlow<UiState> = _ui.asStateFlow()

    fun clearMessages() {
        _ui.update { it.copy(error = null, info = null) }
    }

    fun clearOtp() {
        _ui.update { it.copy(otpEmail = null, error = null, info = null) }
    }

    fun restoreSession() {
        if (!session.hasRegularSessionPending()) return
        viewModelScope.launch {
            try {
                val me = repo.me()
                val user = me.user
                if (user != null) session.onRestored(user) else session.handleUnauthorized()
            } catch (e: Exception) {
                if (session.state.value is SessionState.Loading) {
                    session.setLoggedOut(e.userMessage())
                }
            }
        }
    }

    fun login(identifier: String, password: String) {
        if (_ui.value.loading) return
        if (identifier.isBlank() || password.isBlank()) {
            _ui.update { it.copy(error = "Enter your email or mobile number and your password.") }
            return
        }
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null, info = null) }
            try {
                val data = repo.login(identifier.trim(), password, deviceName())
                handleAuthResponse(data, identifier.trim())
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun register(name: String, email: String, mobile: String, password: String, confirm: String) {
        if (_ui.value.loading) return
        if (password != confirm) {
            _ui.update { it.copy(error = "Passwords do not match.") }
            return
        }
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null, info = null) }
            try {
                val data = repo.register(name.trim(), email.trim(), mobile.trim(), password)
                handleAuthResponse(data, email.trim())
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    private fun handleAuthResponse(data: AuthData, fallbackEmail: String) {
        if (data.requires_otp == true) {
            _ui.update {
                it.copy(
                    loading = false,
                    error = null,
                    info = data.message,
                    otpEmail = data.email ?: fallbackEmail,
                    otpPurpose = data.purpose ?: "register",
                )
            }
            return
        }
        if (data.token != null) {
            session.onAuthSuccess(data)
            _ui.update { UiState() }
            return
        }
        _ui.update { it.copy(loading = false, error = "Unexpected response from the server. Please try again.") }
    }

    fun requestOtp(identifier: String) {
        if (_ui.value.loading) return
        if (identifier.isBlank()) {
            _ui.update { it.copy(error = "Enter your email address or mobile number.") }
            return
        }
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null, info = null) }
            try {
                val data = repo.requestOtp(identifier.trim())
                _ui.update {
                    it.copy(
                        loading = false,
                        info = data.message,
                        otpEmail = data.email ?: identifier.trim(),
                        otpPurpose = data.purpose ?: "login",
                    )
                }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun resendOtp(email: String) {
        if (_ui.value.loading) return
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null) }
            try {
                val data = repo.resendOtp(email)
                _ui.update { it.copy(loading = false, info = data.message ?: "A new code was sent.") }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun verifyOtp(email: String, otp: String) {
        if (_ui.value.loading) return
        if (otp.isBlank()) {
            _ui.update { it.copy(error = "Enter the 6-digit code.") }
            return
        }
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null) }
            try {
                val data = repo.verifyOtp(email, otp.trim(), deviceName())
                if (data.token != null) {
                    session.onAuthSuccess(data)
                    _ui.update { UiState() }
                } else {
                    _ui.update { it.copy(loading = false, error = "Verification did not return a session.") }
                }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun loadMeta() {
        if (_ui.value.meta != null) return
        viewModelScope.launch {
            try {
                val meta = repo.meta().data
                _ui.update { it.copy(meta = meta) }
            } catch (_: Exception) {
                // Form error is shown when the user submits.
            }
        }
    }

    fun submitOnboardingProfile(name: String, mobile: String, budget: String, onDone: (Boolean) -> Unit) {
        if (_ui.value.loading) return
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null) }
            try {
                val data = repo.onboardingProfile(name.trim(), mobile.trim(), budget.trim())
                data.user?.let { session.updateUser(it) }
                _ui.update { it.copy(loading = false, error = null) }
                onDone(true)
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }

    fun submitOnboardingBank(fields: Map<String, Any?>, onDone: (Boolean) -> Unit) {
        if (_ui.value.loading) return
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null) }
            try {
                val data = repo.onboardingBank(fields)
                session.updateUser(data.user)
                _ui.update { it.copy(loading = false, error = null) }
                onDone(true)
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }

    fun skipOnboarding() {
        if (_ui.value.loading) return
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null) }
            try {
                val user = repo.onboardingSkip()
                session.updateUser(user)
                _ui.update { it.copy(loading = false, error = null) }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun unlockWithBiometric(activity: FragmentActivity, onFailed: (String) -> Unit = {}) {
        if (_ui.value.loading) return
        viewModelScope.launch {
            _ui.update { it.copy(loading = true, error = null, info = null) }
            when (val result = security.unlockAppWithBiometric(activity) { message ->
                    _ui.update { it.copy(error = message) }
                }) {
                is AppUnlockResult.Success -> {
                    session.onBiometricTokenReady(result.token)
                    try {
                        val me = repo.me()
                        val user = me.user
                        if (user != null) {
                            session.completeBiometricUnlock(user)
                            _ui.update { it.copy(loading = false, error = null, info = null) }
                        } else {
                            session.onBiometricValidationFailed("Could not load your profile.")
                            _ui.update { it.copy(loading = false, error = "Could not load your profile. Please try again.") }
                        }
                    } catch (e: Exception) {
                        if (e is ApiException && e.status == 401) {
                            // SessionManager was notified by the API interceptor.
                            _ui.update { it.copy(loading = false, error = null) }
                        } else {
                            session.onBiometricValidationFailed(e.userMessage())
                            _ui.update {
                                it.copy(
                                    loading = false,
                                    error = if (e is IOException) {
                                        "Could not verify your session. Check your connection and try again."
                                    } else e.userMessage(),
                                )
                            }
                        }
                    }
                }
                is AppUnlockResult.Cancelled ->
                    _ui.update { it.copy(loading = false, error = result.message ?: "Authentication cancelled. Tap retry when ready.") }
                is AppUnlockResult.Failed ->
                    _ui.update { it.copy(loading = false, error = result.message) }
                is AppUnlockResult.NotAvailable ->
                    _ui.update { it.copy(loading = false, error = result.message) }
                is AppUnlockResult.LockedOut ->
                    _ui.update { it.copy(loading = false, error = result.message) }
                AppUnlockResult.Invalidated ->
                    _ui.update { it.copy(loading = false, error = null) }
            }
        }
    }

    fun usePasswordInstead() {
        session.abandonBiometricLogin()
    }

    fun logout() {
        viewModelScope.launch {
            runCatching { repo.logout() }
            session.setLoggedOut()
        }
    }
}

// ── Dashboard ────────────────────────────────────────────────────

class DashboardViewModel(
    private val repo: AppRepository,
    private val session: SessionManager,
) : ViewModel() {
    data class UiState(
        val loading: Boolean = true,
        val data: DashboardData? = null,
        val error: String? = null,
        val fromCache: Boolean = false,
    )

    private val _ui = MutableStateFlow(UiState())
    val ui: StateFlow<UiState> = _ui.asStateFlow()

    fun refresh() {
        viewModelScope.launch {
            _ui.update { it.copy(loading = it.data == null, error = null) }
            try {
                val result = repo.dashboard(maskPiggyForCache = session.piggyLockEnabled.value)
                _ui.value = UiState(loading = false, data = result.data, fromCache = result.fromCache)
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }
}

// ── Expenses / incomes ───────────────────────────────────────────

class TransactionsViewModel(
    private val repo: AppRepository,
) : ViewModel() {
    data class UiState(
        val loading: Boolean = true,
        val saving: Boolean = false,
        val type: String = "expense",
        val month: String = currentMonth(),
        val category: String = "",
        val query: String = "",
        val data: TransactionsData? = null,
        val error: String? = null,
        val message: String? = null,
        val fromCache: Boolean = false,
        val categories: List<String> = emptyList(),
        val banks: List<com.expensetracker.app.data.BankAccountDto> = emptyList(),
    )

    private val _ui = MutableStateFlow(UiState())
    val ui: StateFlow<UiState> = _ui.asStateFlow()
    private var meta: MetaData? = null

    init {
        loadMetaAndBanks()
        refresh()
    }

    fun clearMessage() {
        _ui.update { it.copy(message = null) }
    }

    fun clearError() {
        _ui.update { it.copy(error = null) }
    }

    fun loadMetaAndBanks() {
        viewModelScope.launch {
            runCatching { repo.meta() }.onSuccess { result ->
                meta = result.data
                _ui.update { state ->
                    state.copy(categories = categoriesFor(state.type))
                }
            }
            runCatching { repo.banks() }.onSuccess { result ->
                _ui.update { it.copy(banks = result.accounts.filter { account -> account.is_active }) }
            }
        }
    }

    private fun categoriesFor(type: String): List<String> {
        val m = meta ?: return emptyList()
        return if (type == "income") m.income_categories else m.expense_categories
    }

    private fun refreshInternal() {
        val snapshot = _ui.value
        _ui.update { it.copy(loading = true, error = null) }
        viewModelScope.launch {
            try {
                val result = repo.transactions(snapshot.type, snapshot.month, snapshot.category, snapshot.query)
                _ui.update { state ->
                    if (state.type != snapshot.type || state.month != snapshot.month ||
                        state.category != snapshot.category || state.query != snapshot.query
                    ) state
                    else state.copy(loading = false, data = result.data, error = null, fromCache = result.fromCache)
                }
            } catch (e: Exception) {
                _ui.update { state ->
                    if (state.type != snapshot.type || state.month != snapshot.month ||
                        state.category != snapshot.category || state.query != snapshot.query
                    ) state
                    else state.copy(loading = false, error = e.userMessage())
                }
            }
        }
    }

    fun refresh() = refreshInternal()

    fun setType(type: String) {
        if (_ui.value.type == type) return
        _ui.update { it.copy(type = type, category = "", data = null, categories = categoriesFor(type)) }
        refreshInternal()
    }

    fun selectMonth(month: String) {
        if (_ui.value.month == month) return
        _ui.update { it.copy(month = month) }
        refreshInternal()
    }

    fun selectCategory(category: String) {
        if (_ui.value.category == category) return
        _ui.update { it.copy(category = category) }
        refreshInternal()
    }

    fun setQuery(query: String) {
        _ui.update { it.copy(query = query) }
    }

    fun search() = refreshInternal()

    fun saveTransaction(
        editingId: Int?,
        title: String,
        amount: String,
        category: String,
        date: String,
        description: String,
        bankAccountId: Int?,
        onDone: (Boolean) -> Unit,
    ) {
        if (_ui.value.saving) return
        val type = _ui.value.type
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                repo.saveTransaction(type, editingId, title.trim(), amount.trim(), category, date, description.trim(), bankAccountId)
                val banks = runCatching { repo.banks().accounts.filter { account -> account.is_active } }.getOrNull()
                _ui.update {
                    it.copy(
                        saving = false,
                        error = null,
                        message = if (type == "income") "Income saved." else "Expense saved.",
                        banks = banks ?: it.banks,
                    )
                }
                onDone(true)
                refreshInternal()
            } catch (e: Exception) {
                _ui.update { it.copy(saving = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }

    fun deleteTransaction(id: Int, onDone: (Boolean) -> Unit) {
        if (_ui.value.saving) return
        val type = _ui.value.type
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                repo.deleteTransaction(type, id)
                val banks = runCatching { repo.banks().accounts.filter { account -> account.is_active } }.getOrNull()
                _ui.update {
                    it.copy(
                        saving = false,
                        error = null,
                        message = if (type == "income") "Income deleted." else "Expense deleted.",
                        banks = banks ?: it.banks,
                    )
                }
                onDone(true)
                refreshInternal()
            } catch (e: Exception) {
                _ui.update { it.copy(saving = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }
}

// ── Piggy Bank / savings ─────────────────────────────────────────

class SavingsViewModel(
    private val repo: AppRepository,
    private val session: SessionManager,
) : ViewModel() {
    data class UiState(
        val locked: Boolean = false,
        val loading: Boolean = false,
        val saving: Boolean = false,
        val data: SavingsData? = null,
        val error: String? = null,
        val message: String? = null,
        val passwordVerifying: Boolean = false,
        val passwordError: String? = null,
    )

    private val _ui = MutableStateFlow(UiState(locked = session.piggyLockEnabled.value && !session.piggyUnlocked.value))
    val ui: StateFlow<UiState> = _ui.asStateFlow()

    init {
        viewModelScope.launch {
            combine(session.piggyLockEnabled, session.piggyUnlocked) { lock, unlocked -> lock && !unlocked }
                .distinctUntilChanged()
                .collect { locked ->
                    if (locked) {
                        // Drop all loaded savings data from memory when the module locks.
                        _ui.value = UiState(locked = true)
                    } else if (_ui.value.locked || _ui.value.data == null) {
                        refresh()
                    }
                }
        }
    }

    fun clearMessage() {
        _ui.update { it.copy(message = null) }
    }

    fun clearError() {
        _ui.update { it.copy(error = null) }
    }

    fun clearPasswordError() {
        _ui.update { it.copy(passwordError = null) }
    }

    fun refresh() {
        if (!session.isPiggyAccessible()) {
            _ui.value = UiState(locked = true)
            return
        }
        viewModelScope.launch {
            _ui.update { it.copy(loading = it.data == null, error = null) }
            try {
                val data = repo.savings()
                if (!session.isPiggyAccessible()) {
                    _ui.value = UiState(locked = true)
                } else {
                    _ui.update { it.copy(loading = false, data = data, locked = false, error = null) }
                }
            } catch (e: Exception) {
                if (!session.isPiggyAccessible()) {
                    _ui.value = UiState(locked = true)
                } else {
                    _ui.update { it.copy(loading = false, error = e.userMessage()) }
                }
            }
        }
    }

    fun unlockWithPassword(password: String, onDone: (Boolean) -> Unit) {
        if (_ui.value.passwordVerifying) return
        if (password.isBlank()) {
            _ui.update { it.copy(passwordError = "Enter your account password.") }
            onDone(false)
            return
        }
        _ui.update { it.copy(passwordVerifying = true, passwordError = null) }
        viewModelScope.launch {
            try {
                val verified = repo.verifyPassword(password)
                if (verified) {
                    _ui.update { it.copy(passwordVerifying = false, passwordError = null) }
                    session.unlockPiggy()
                    onDone(true)
                } else {
                    _ui.update { it.copy(passwordVerifying = false, passwordError = "Incorrect password.") }
                    onDone(false)
                }
            } catch (e: Exception) {
                _ui.update { it.copy(passwordVerifying = false, passwordError = e.userMessage()) }
                onDone(false)
            }
        }
    }

    private fun runAction(
        successMessage: String,
        onDone: (Boolean) -> Unit = {},
        block: suspend () -> Unit,
    ) {
        if (_ui.value.saving) return
        if (!session.isPiggyAccessible()) {
            _ui.value = UiState(locked = true)
            onDone(false)
            return
        }
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                block()
                if (!session.isPiggyAccessible()) {
                    _ui.value = UiState(locked = true)
                    onDone(true)
                    return@launch
                }
                val fresh = repo.savings()
                if (!session.isPiggyAccessible()) {
                    _ui.value = UiState(locked = true)
                } else {
                    _ui.update { it.copy(saving = false, data = fresh, message = successMessage, error = null) }
                }
                onDone(true)
            } catch (e: Exception) {
                if (!session.isPiggyAccessible()) {
                    _ui.value = UiState(locked = true)
                } else {
                    _ui.update { it.copy(saving = false, error = e.userMessage()) }
                }
                onDone(false)
            }
        }
    }

    fun createGoal(fields: Map<String, Any?>, onDone: (Boolean) -> Unit) =
        runAction("Goal created.", onDone) { repo.createGoal(fields) }

    fun updateGoal(id: Int, fields: Map<String, Any?>, onDone: (Boolean) -> Unit) =
        runAction("Goal updated.", onDone) { repo.updateGoal(id, fields) }

    fun deleteGoal(id: Int, onDone: (Boolean) -> Unit) =
        runAction("Goal deleted. The money is back in your available balance.", onDone) { repo.deleteGoal(id) }

    fun deposit(goalId: Int, amount: String, note: String, onDone: (Boolean) -> Unit) =
        runAction("Deposit added to your Piggy Bank.", onDone) { repo.deposit(goalId, amount, note) }

    fun withdraw(goalId: Int, amount: String, note: String, onDone: (Boolean) -> Unit) =
        runAction("Withdrawal completed. Money is back in your available balance.", onDone) {
            repo.withdraw(goalId, amount, note)
        }

    fun saveAutoSave(enabled: Boolean, amount: String, frequency: String, onDone: (Boolean) -> Unit) =
        runAction("Auto-save preference saved.", onDone) {
            repo.saveSavingsSettings(enabled, amount, frequency)
        }
}

// ── Budget ───────────────────────────────────────────────────────

class BudgetViewModel(private val repo: AppRepository) : ViewModel() {
    data class UiState(
        val month: String = currentMonth(),
        val loading: Boolean = true,
        val saving: Boolean = false,
        val data: BudgetData? = null,
        val error: String? = null,
        val message: String? = null,
    )

    private val _ui = MutableStateFlow(UiState())
    val ui: StateFlow<UiState> = _ui.asStateFlow()

    init {
        load()
    }

    fun clearMessage() {
        _ui.update { it.copy(message = null) }
    }

    fun load() {
        val month = _ui.value.month
        viewModelScope.launch {
            _ui.update { it.copy(loading = it.data == null, error = null) }
            try {
                val data = repo.budget(month)
                _ui.update { it.copy(loading = false, data = data, error = null) }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun previousMonth() {
        _ui.update { it.copy(month = shiftMonth(it.month, -1)) }
        load()
    }

    fun nextMonth() {
        _ui.update { it.copy(month = shiftMonth(it.month, 1)) }
        load()
    }

    fun saveBudget(amount: String, onDone: (Boolean) -> Unit) {
        if (_ui.value.saving) return
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                val data = repo.saveBudget(amount.trim())
                _ui.update {
                    it.copy(
                        saving = false,
                        month = currentMonth(),
                        data = data,
                        error = null,
                        message = "Budget updated.",
                    )
                }
                onDone(true)
            } catch (e: Exception) {
                _ui.update { it.copy(saving = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }
}

// ── Reports ──────────────────────────────────────────────────────

class ReportsViewModel(private val repo: AppRepository) : ViewModel() {
    data class UiState(
        val month: String = currentMonth(),
        val loading: Boolean = true,
        val data: ReportsData? = null,
        val error: String? = null,
    )

    private val _ui = MutableStateFlow(UiState())
    val ui: StateFlow<UiState> = _ui.asStateFlow()

    init {
        load()
    }

    fun load() {
        val month = _ui.value.month
        viewModelScope.launch {
            _ui.update { it.copy(loading = it.data == null, error = null) }
            try {
                val data = repo.reports(month)
                _ui.update { it.copy(loading = false, data = data, error = null) }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun previousMonth() {
        _ui.update { it.copy(month = shiftMonth(it.month, -1)) }
        load()
    }

    fun nextMonth() {
        _ui.update { it.copy(month = shiftMonth(it.month, 1)) }
        load()
    }
}

// ── Bank accounts ────────────────────────────────────────────────

class BankViewModel(private val repo: AppRepository) : ViewModel() {
    data class UiState(
        val loading: Boolean = true,
        val saving: Boolean = false,
        val data: BanksData? = null,
        val meta: MetaData? = null,
        val detail: BankDetailData? = null,
        val detailLoading: Boolean = false,
        val error: String? = null,
        val message: String? = null,
    )

    private val _ui = MutableStateFlow(UiState())
    val ui: StateFlow<UiState> = _ui.asStateFlow()

    init {
        load()
        loadMeta()
    }

    fun clearMessage() {
        _ui.update { it.copy(message = null) }
    }

    fun clearError() {
        _ui.update { it.copy(error = null) }
    }

    fun closeDetail() {
        _ui.update { it.copy(detail = null) }
    }

    fun load() {
        viewModelScope.launch {
            _ui.update { it.copy(loading = it.data == null, error = null) }
            try {
                val data = repo.banks()
                _ui.update { it.copy(loading = false, data = data, error = null) }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    private fun loadMeta() {
        viewModelScope.launch {
            runCatching { repo.meta() }.onSuccess { result ->
                _ui.update { it.copy(meta = result.data) }
            }
        }
    }

    private suspend fun refreshBanks() {
        val data = repo.banks()
        _ui.update { it.copy(loading = false, saving = false, data = data) }
    }

    fun saveBank(editingId: Int?, fields: Map<String, Any?>, onDone: (Boolean) -> Unit) {
        if (_ui.value.saving) return
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                if (editingId == null) repo.createBank(fields) else repo.updateBank(editingId, fields)
                refreshBanks()
                _ui.update { it.copy(message = if (editingId == null) "Bank account added." else "Bank account updated.") }
                onDone(true)
            } catch (e: Exception) {
                _ui.update { it.copy(saving = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }

    fun deleteBank(id: Int, onDone: (Boolean) -> Unit) {
        if (_ui.value.saving) return
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                repo.deleteBank(id)
                refreshBanks()
                _ui.update { it.copy(message = "Bank account deleted.") }
                onDone(true)
            } catch (e: Exception) {
                _ui.update { it.copy(saving = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }

    fun setDefaultBank(id: Int) {
        viewModelScope.launch {
            try {
                repo.setDefaultBank(id)
                refreshBanks()
                _ui.update { it.copy(message = "Default bank account updated.") }
            } catch (e: Exception) {
                _ui.update { it.copy(error = e.userMessage()) }
            }
        }
    }

    fun toggleBank(id: Int) {
        viewModelScope.launch {
            try {
                repo.toggleBank(id)
                refreshBanks()
            } catch (e: Exception) {
                _ui.update { it.copy(error = e.userMessage()) }
            }
        }
    }

    fun openDetail(id: Int) {
        viewModelScope.launch {
            _ui.update { it.copy(detailLoading = true, error = null) }
            try {
                val detail = repo.bankDetail(id)
                _ui.update { it.copy(detail = detail, detailLoading = false) }
            } catch (e: Exception) {
                _ui.update { it.copy(detailLoading = false, error = e.userMessage()) }
            }
        }
    }
}

// ── Settings ─────────────────────────────────────────────────────

class SettingsViewModel(
    private val repo: AppRepository,
    private val session: SessionManager,
) : ViewModel() {
    data class UiState(
        val loading: Boolean = true,
        val saving: Boolean = false,
        val user: UserDto? = null,
        val counts: CountsDto? = null,
        val error: String? = null,
        val message: String? = null,
    )

    private val _ui = MutableStateFlow(UiState())
    val ui: StateFlow<UiState> = _ui.asStateFlow()

    init {
        load()
    }

    fun clearMessage() {
        _ui.update { it.copy(message = null, error = null) }
    }

    fun load() {
        viewModelScope.launch {
            _ui.update { it.copy(loading = it.user == null, error = null) }
            try {
                val me = repo.me()
                _ui.update { it.copy(loading = false, user = me.user, counts = me.counts, error = null) }
            } catch (e: Exception) {
                _ui.update { it.copy(loading = false, error = e.userMessage()) }
            }
        }
    }

    fun updateProfile(name: String, email: String, mobile: String, budget: String, onDone: (Boolean) -> Unit) {
        if (_ui.value.saving) return
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                val user = repo.updateProfile(name.trim(), email.trim(), mobile.trim(), budget.trim().ifBlank { null })
                session.updateUser(user)
                _ui.update { it.copy(saving = false, user = user, message = "Profile updated.", error = null) }
                onDone(true)
            } catch (e: Exception) {
                _ui.update { it.copy(saving = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }

    fun changePassword(current: String, new: String, confirm: String, onDone: (Boolean) -> Unit) {
        if (_ui.value.saving) return
        viewModelScope.launch {
            _ui.update { it.copy(saving = true, error = null, message = null) }
            try {
                repo.changePassword(current, new, confirm)
                _ui.update { it.copy(saving = false) }
                // The API revokes all tokens after a password change.
                session.setLoggedOut("Password changed. Please log in again.")
                onDone(true)
            } catch (e: Exception) {
                _ui.update { it.copy(saving = false, error = e.userMessage()) }
                onDone(false)
            }
        }
    }

    fun logout() {
        viewModelScope.launch {
            runCatching { repo.logout() }
            session.setLoggedOut()
        }
    }
}

class AppViewModelFactory(private val app: ExpenseApp) : ViewModelProvider.Factory {
    @Suppress("UNCHECKED_CAST")
    override fun <T : ViewModel> create(modelClass: Class<T>): T {
        val container = app.container
        val viewModel: ViewModel = when {
            modelClass.isAssignableFrom(AuthViewModel::class.java) ->
                AuthViewModel(container.repository, container.session, container.security)
            modelClass.isAssignableFrom(DashboardViewModel::class.java) ->
                DashboardViewModel(container.repository, container.session)
            modelClass.isAssignableFrom(TransactionsViewModel::class.java) ->
                TransactionsViewModel(container.repository)
            modelClass.isAssignableFrom(SavingsViewModel::class.java) ->
                SavingsViewModel(container.repository, container.session)
            modelClass.isAssignableFrom(BudgetViewModel::class.java) ->
                BudgetViewModel(container.repository)
            modelClass.isAssignableFrom(ReportsViewModel::class.java) ->
                ReportsViewModel(container.repository)
            modelClass.isAssignableFrom(BankViewModel::class.java) ->
                BankViewModel(container.repository)
            modelClass.isAssignableFrom(SettingsViewModel::class.java) ->
                SettingsViewModel(container.repository, container.session)
            else -> throw IllegalArgumentException("Unknown ViewModel class: ${modelClass.name}")
        }
        return viewModel as T
    }
}
