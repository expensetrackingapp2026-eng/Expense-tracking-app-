package com.expensetracker.app.data

import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

sealed interface SessionState {
    data object Loading : SessionState
    data class LoggedOut(val message: String? = null) : SessionState
    data object BiometricLocked : SessionState
    data class NeedsOnboarding(val user: UserDto) : SessionState
    data class LoggedIn(val user: UserDto) : SessionState
}

/**
 * Holds the signed-in session, the fingerprint-login preference and the
 * in-memory Piggy Bank lock. The Bearer token is kept in memory only after a
 * fingerprint unlock; at rest it lives in Keystore-backed storage.
 */
class SessionManager(
    private val prefs: SecurePrefs,
    private val bioStore: BiometricTokenStore,
) {
    private val _state = MutableStateFlow<SessionState>(SessionState.Loading)
    val state: StateFlow<SessionState> = _state.asStateFlow()

    private val _fingerprintEnabled = MutableStateFlow(false)
    val fingerprintEnabled: StateFlow<Boolean> = _fingerprintEnabled.asStateFlow()

    private val _piggyLockEnabled = MutableStateFlow(prefs.piggyLockEnabled)
    val piggyLockEnabled: StateFlow<Boolean> = _piggyLockEnabled.asStateFlow()

    private val _piggyUnlocked = MutableStateFlow(!prefs.piggyLockEnabled)
    val piggyUnlocked: StateFlow<Boolean> = _piggyUnlocked.asStateFlow()

    private val _confirmOpsEnabled = MutableStateFlow(prefs.confirmOpsEnabled)
    val confirmOpsEnabled: StateFlow<Boolean> = _confirmOpsEnabled.asStateFlow()

    @Volatile private var token: String? = null

    init {
        val hasBiometricToken = prefs.fingerprintEnabled && bioStore.hasStoredToken()
        if (prefs.fingerprintEnabled && !hasBiometricToken) {
            prefs.fingerprintEnabled = false
        }
        _fingerprintEnabled.value = hasBiometricToken
        if (hasBiometricToken) {
            _state.value = SessionState.BiometricLocked
        } else {
            val stored = prefs.loadToken()
            if (stored != null) {
                token = stored
                _state.value = SessionState.Loading
            } else {
                _state.value = SessionState.LoggedOut()
            }
        }
    }

    fun currentToken(): String? = token

    fun hasRegularSessionPending(): Boolean =
        token != null && _state.value is SessionState.Loading

    fun onAuthSuccess(data: AuthData) {
        val newToken = data.token ?: return
        // A password or OTP login starts a fresh session; any stale fingerprint
        // enrollment from an older session is removed.
        if (prefs.fingerprintEnabled || bioStore.hasStoredToken()) {
            bioStore.clear()
            prefs.fingerprintEnabled = false
            _fingerprintEnabled.value = false
        }
        token = newToken
        prefs.saveToken(newToken)
        updateUser(data.user)
    }

    fun onRestored(user: UserDto) {
        updateUser(user)
    }

    fun onBiometricTokenReady(newToken: String) {
        token = newToken
    }

    fun completeBiometricUnlock(user: UserDto) {
        updateUser(user)
    }

    fun onBiometricValidationFailed(message: String) {
        if (_state.value is SessionState.BiometricLocked) {
            token = null
            _state.value = SessionState.BiometricLocked
        }
    }

    fun updateUser(user: UserDto?) {
        if (user == null) return
        _state.value = if (user.onboarding_completed) SessionState.LoggedIn(user) else SessionState.NeedsOnboarding(user)
    }

    fun onFingerprintEnabled() {
        prefs.fingerprintEnabled = true
        prefs.clearToken()
        _fingerprintEnabled.value = true
    }

    fun disableFingerprint(): Boolean {
        val active = token
        if (active != null && _state.value !is SessionState.BiometricLocked) {
            prefs.saveToken(active)
        }
        prefs.fingerprintEnabled = false
        bioStore.clear()
        _fingerprintEnabled.value = false
        return true
    }

    /** Called when the saved biometric key is invalidated by enrollment change. */
    fun onBiometricInvalidated() {
        token = null
        prefs.clearToken()
        bioStore.clear()
        prefs.fingerprintEnabled = false
        _fingerprintEnabled.value = false
        _piggyUnlocked.value = false
        _state.value = SessionState.LoggedOut(
            "Fingerprint data changed. For your security, log in with your password and enable fingerprint login again.",
        )
    }

    /** User chose password on the lock screen. Discard the biometric enrollment. */
    fun abandonBiometricLogin() {
        token = null
        prefs.clearToken()
        bioStore.clear()
        prefs.fingerprintEnabled = false
        _fingerprintEnabled.value = false
        _state.value = SessionState.LoggedOut()
    }

    fun handleUnauthorized() {
        val wasBiometric = _state.value is SessionState.BiometricLocked || _fingerprintEnabled.value
        token = null
        prefs.clearToken()
        bioStore.clear()
        prefs.fingerprintEnabled = false
        _fingerprintEnabled.value = false
        _piggyUnlocked.value = false
        _state.value = SessionState.LoggedOut(
            if (wasBiometric) "Your fingerprint session ended. Please log in with your password."
            else "Your session expired. Please log in again.",
        )
    }

    fun setLoggedOut(message: String? = null) {
        token = null
        prefs.clearToken()
        bioStore.clear()
        prefs.fingerprintEnabled = false
        _fingerprintEnabled.value = false
        _piggyUnlocked.value = false
        _state.value = SessionState.LoggedOut(message)
    }

    fun setPiggyLock(enabled: Boolean) {
        prefs.piggyLockEnabled = enabled
        _piggyLockEnabled.value = enabled
        _piggyUnlocked.value = !enabled
    }

    fun unlockPiggy() {
        if (_piggyLockEnabled.value) _piggyUnlocked.value = true
    }

    fun lockPiggy() {
        if (_piggyLockEnabled.value) _piggyUnlocked.value = false
    }

    fun isPiggyAccessible(): Boolean = !_piggyLockEnabled.value || _piggyUnlocked.value

    fun setConfirmOps(enabled: Boolean) {
        prefs.confirmOpsEnabled = enabled
        _confirmOpsEnabled.value = enabled
    }
}
