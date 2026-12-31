package com.expensetracker.app.security

import android.content.Context
import android.os.Build
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricManager.Authenticators.BIOMETRIC_STRONG
import androidx.biometric.BiometricManager.Authenticators.DEVICE_CREDENTIAL
import androidx.biometric.BiometricPrompt
import androidx.core.content.ContextCompat
import androidx.fragment.app.FragmentActivity
import com.expensetracker.app.data.BiometricTokenStore
import com.expensetracker.app.data.SessionManager
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext
import android.security.keystore.KeyPermanentlyInvalidatedException as KeystoreInvalidatedException
import javax.crypto.Cipher
import kotlin.coroutines.resume

sealed interface BiometricResult {
    data object Success : BiometricResult
    data class Cancelled(val message: String? = null) : BiometricResult
    data class Failed(val message: String) : BiometricResult
    data class NotAvailable(val message: String) : BiometricResult
    data class LockedOut(val message: String) : BiometricResult
}

sealed interface AppUnlockResult {
    data class Success(val token: String) : AppUnlockResult
    data class Cancelled(val message: String? = null) : AppUnlockResult
    data class Failed(val message: String) : AppUnlockResult
    data class NotAvailable(val message: String) : AppUnlockResult
    data class LockedOut(val message: String) : AppUnlockResult
    data object Invalidated : AppUnlockResult
}

data class BiometricAvailability(
    val fingerprintAvailable: Boolean,
    val fingerprintStatus: Int,
    val deviceCredentialAvailable: Boolean,
    val secureUnlockAvailable: Boolean,
    val message: String,
)

/**
 * Native Android BiometricPrompt wrapper. It never reads fingerprint images or
 * templates; Android shows the system prompt and returns only success/error.
 */
class BiometricAuth {
    suspend fun authenticate(
        activity: FragmentActivity,
        title: String,
        subtitle: String,
        description: String,
        allowedAuthenticators: Int,
        crypto: BiometricPrompt.CryptoObject? = null,
        negativeText: String = "Cancel",
        onFailed: (String) -> Unit = {},
    ): BiometricResult = withContext(Dispatchers.Main.immediate) {
        suspendCancellableCoroutine { continuation ->
            val executor = ContextCompat.getMainExecutor(activity)
            var prompt: BiometricPrompt? = null
            val callback = object : BiometricPrompt.AuthenticationCallback() {
                override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) {
                    if (continuation.isActive) continuation.resume(BiometricResult.Success)
                }

                override fun onAuthenticationError(errorCode: Int, errString: CharSequence) {
                    if (continuation.isActive) continuation.resume(mapError(errorCode, errString.toString()))
                }

                override fun onAuthenticationFailed() {
                    onFailed("Fingerprint not recognized. Try again.")
                }
            }
            prompt = BiometricPrompt(activity, executor, callback)
            val builder = BiometricPrompt.PromptInfo.Builder()
                .setTitle(title)
                .setSubtitle(subtitle)
                .setDescription(description)
                .setAllowedAuthenticators(allowedAuthenticators)
            if ((allowedAuthenticators and DEVICE_CREDENTIAL) == 0) {
                builder.setNegativeButtonText(negativeText)
            }
            try {
                val promptInfo = builder.build()
                if (crypto != null) prompt.authenticate(promptInfo, crypto) else prompt.authenticate(promptInfo)
            } catch (e: Exception) {
                if (continuation.isActive) {
                    continuation.resume(BiometricResult.Failed(e.message ?: "Could not start authentication."))
                }
            }
            continuation.invokeOnCancellation {
                runCatching { prompt?.cancelAuthentication() }
            }
        }
    }

    private fun mapError(code: Int, message: String): BiometricResult = when (code) {
        BiometricPrompt.ERROR_NEGATIVE_BUTTON,
        BiometricPrompt.ERROR_USER_CANCELED,
        BiometricPrompt.ERROR_CANCELED -> BiometricResult.Cancelled(message)

        BiometricPrompt.ERROR_LOCKOUT,
        BiometricPrompt.ERROR_LOCKOUT_PERMANENT ->
            BiometricResult.LockedOut("Too many attempts. Wait and try again, or use another sign-in method.")

        BiometricPrompt.ERROR_NO_BIOMETRICS,
        BiometricPrompt.ERROR_HW_NOT_PRESENT,
        BiometricPrompt.ERROR_HW_UNAVAILABLE,
        BiometricPrompt.ERROR_NO_DEVICE_CREDENTIAL,
        BiometricPrompt.ERROR_SECURITY_UPDATE_REQUIRED ->
            BiometricResult.NotAvailable(message)

        else -> BiometricResult.Failed(message.ifBlank { "Authentication failed. Please try again." })
    }

    companion object {
        fun allowedSecureAuthenticators(): Int =
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                BIOMETRIC_STRONG or DEVICE_CREDENTIAL
            } else {
                BIOMETRIC_STRONG
            }

        fun availability(context: Context): BiometricAvailability {
            val manager = BiometricManager.from(context)
            val fpStatus = manager.canAuthenticate(BIOMETRIC_STRONG)
            val fpAvailable = fpStatus == BiometricManager.BIOMETRIC_SUCCESS
            val deviceCredential = manager.canAuthenticate(DEVICE_CREDENTIAL) == BiometricManager.BIOMETRIC_SUCCESS
            val secure = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                manager.canAuthenticate(BIOMETRIC_STRONG or DEVICE_CREDENTIAL) == BiometricManager.BIOMETRIC_SUCCESS
            } else {
                fpAvailable
            }
            val message = when (fpStatus) {
                BiometricManager.BIOMETRIC_SUCCESS ->
                    if (deviceCredential) "Fingerprint is ready. Your device PIN, pattern or password also works as a fallback."
                    else "Fingerprint is ready on this device."
                BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED ->
                    "No fingerprint is enrolled. Add one in device security settings."
                BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE ->
                    "This device has no fingerprint sensor. You can use your device screen lock or account password."
                BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE ->
                    "Fingerprint hardware is unavailable right now. Try again later or use your account password."
                BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED ->
                    "A security update is required before fingerprint can be used."
                else -> "Fingerprint is not available on this device."
            }
            return BiometricAvailability(
                fingerprintAvailable = fpAvailable,
                fingerprintStatus = fpStatus,
                deviceCredentialAvailable = deviceCredential,
                secureUnlockAvailable = secure,
                message = message,
            )
        }
    }
}

/**
 * Coordinates BiometricPrompt, the auth-per-use Keystore key and session state.
 * The plaintext token exists only in memory after a successful prompt.
 */
class BiometricSecurityController(
    private val session: SessionManager,
    private val bioStore: BiometricTokenStore,
    private val auth: BiometricAuth = BiometricAuth(),
) {
    fun availability(context: Context): BiometricAvailability = BiometricAuth.availability(context)

    suspend fun enableFingerprintLogin(
        activity: FragmentActivity,
        onFailed: (String) -> Unit = {},
    ): BiometricResult {
        val token = session.currentToken()
            ?: return BiometricResult.Failed("Your session is not active. Please log in again.")
        val availability = availability(activity)
        if (!availability.fingerprintAvailable) {
            return BiometricResult.NotAvailable(availability.message)
        }
        return try {
            bioStore.resetKey()
            val cipher = bioStore.newEncryptCipher()
            val result = auth.authenticate(
                activity = activity,
                title = "Enable fingerprint login",
                subtitle = "Confirm your fingerprint",
                description = "Your login token will be encrypted with an Android Keystore key that needs your authentication.",
                allowedAuthenticators = BiometricAuth.allowedSecureAuthenticators(),
                crypto = BiometricPrompt.CryptoObject(cipher),
                negativeText = "Cancel",
                onFailed = onFailed,
            )
            if (result is BiometricResult.Success) {
                try {
                    bioStore.storeEncrypted(cipher, token)
                    session.onFingerprintEnabled()
                    BiometricResult.Success
                } catch (e: Exception) {
                    bioStore.clear()
                    BiometricResult.Failed("Could not store the secure token. Please try again.")
                }
            } else {
                result
            }
        } catch (e: KeystoreInvalidatedException) {
            bioStore.clear()
            BiometricResult.Failed("Your fingerprint data changed. Please try again.")
        } catch (e: Exception) {
            bioStore.clear()
            BiometricResult.Failed(e.message ?: "Could not enable fingerprint login.")
        }
    }

    suspend fun unlockAppWithBiometric(
        activity: FragmentActivity,
        onFailed: (String) -> Unit = {},
    ): AppUnlockResult {
        val availability = availability(activity)
        if (!availability.secureUnlockAvailable) {
            return AppUnlockResult.NotAvailable(availability.message)
        }
        return when (val prep = bioStore.prepareDecrypt()) {
            BiometricTokenStore.DecryptPrep.Missing,
            BiometricTokenStore.DecryptPrep.Invalidated -> {
                session.onBiometricInvalidated()
                AppUnlockResult.Invalidated
            }
            is BiometricTokenStore.DecryptPrep.Ready -> {
                val result = auth.authenticate(
                    activity = activity,
                    title = "Unlock Expense Tracker",
                    subtitle = "Confirm your fingerprint",
                    description = "Use your fingerprint or device screen lock to open your saved session.",
                    allowedAuthenticators = BiometricAuth.allowedSecureAuthenticators(),
                    crypto = BiometricPrompt.CryptoObject(prep.cipher),
                    negativeText = "Cancel",
                    onFailed = onFailed,
                )
                when (result) {
                    BiometricResult.Success -> decryptToken(prep.cipher, prep.ciphertext)
                    is BiometricResult.Cancelled -> AppUnlockResult.Cancelled(result.message)
                    is BiometricResult.Failed -> AppUnlockResult.Failed(result.message)
                    is BiometricResult.NotAvailable -> AppUnlockResult.NotAvailable(result.message)
                    is BiometricResult.LockedOut -> AppUnlockResult.LockedOut(result.message)
                }
            }
        }
    }

    private fun decryptToken(cipher: Cipher, ciphertext: ByteArray): AppUnlockResult {
        return try {
            val token = String(cipher.doFinal(ciphertext), Charsets.UTF_8)
            if (token.isBlank()) {
                session.onBiometricInvalidated()
                AppUnlockResult.Invalidated
            } else {
                AppUnlockResult.Success(token)
            }
        } catch (e: KeystoreInvalidatedException) {
            session.onBiometricInvalidated()
            AppUnlockResult.Invalidated
        } catch (e: Exception) {
            // Bad padding/tag means the stored token or key can no longer be trusted.
            session.onBiometricInvalidated()
            AppUnlockResult.Invalidated
        }
    }

    fun disableFingerprintLogin() {
        session.disableFingerprint()
    }

    /** Piggy Bank gate: fingerprint or device credential, no Keystore crypto needed. */
    suspend fun unlockPiggyBank(
        activity: FragmentActivity,
        onFailed: (String) -> Unit = {},
    ): BiometricResult {
        val availability = availability(activity)
        if (!availability.secureUnlockAvailable) {
            return BiometricResult.NotAvailable(
                "Fingerprint and device screen lock are not available. Use your account password to unlock the Piggy Bank.",
            )
        }
        val result = auth.authenticate(
            activity = activity,
            title = "Unlock Piggy Bank",
            subtitle = "Verify it is you",
            description = "Use your fingerprint or device screen lock to view your savings goals.",
            allowedAuthenticators = BiometricAuth.allowedSecureAuthenticators(),
            onFailed = onFailed,
        )
        if (result is BiometricResult.Success) session.unlockPiggy()
        return result
    }

    /** Confirms identity before a sensitive savings operation. */
    suspend fun confirmSensitiveOperation(
        activity: FragmentActivity,
        title: String,
        subtitle: String,
        onFailed: (String) -> Unit = {},
    ): BiometricResult {
        val availability = availability(activity)
        if (!availability.secureUnlockAvailable) {
            return BiometricResult.NotAvailable(
                "Set a fingerprint or device screen lock to use confirmation for financial operations.",
            )
        }
        return auth.authenticate(
            activity = activity,
            title = title,
            subtitle = subtitle,
            description = "Confirm this financial action with your fingerprint or device screen lock.",
            allowedAuthenticators = BiometricAuth.allowedSecureAuthenticators(),
            onFailed = onFailed,
        )
    }
}
