package com.expensetracker.app.data

import android.content.Context
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyPermanentlyInvalidatedException
import android.security.keystore.KeyProperties
import android.util.Base64
import java.security.KeyStore
import java.security.UnrecoverableKeyException
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/**
 * App preferences and the normal session token, encrypted with an AES-256-GCM
 * key held by the Android Keystore. The raw token is never written to disk.
 */
class SecurePrefs(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences("expense_secure_prefs", Context.MODE_PRIVATE)
    private val keyStore = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

    private fun getOrCreateKey(): SecretKey {
        (keyStore.getKey(ALIAS, null) as? SecretKey)?.let { return it }
        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        val spec = KeyGenParameterSpec.Builder(
            ALIAS,
            KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT,
        )
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
            .setKeySize(256)
            .build()
        generator.init(spec)
        return generator.generateKey()
    }

    private fun encrypt(plain: String): String? = runCatching {
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(Cipher.ENCRYPT_MODE, getOrCreateKey())
        val ciphertext = cipher.doFinal(plain.toByteArray(Charsets.UTF_8))
        Base64.encodeToString(cipher.iv, Base64.NO_WRAP) + ":" +
            Base64.encodeToString(ciphertext, Base64.NO_WRAP)
    }.getOrNull()

    private fun decrypt(encoded: String): String? = runCatching {
        val parts = encoded.split(":")
        if (parts.size != 2) return null
        val iv = Base64.decode(parts[0], Base64.NO_WRAP)
        val ciphertext = Base64.decode(parts[1], Base64.NO_WRAP)
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(Cipher.DECRYPT_MODE, getOrCreateKey(), GCMParameterSpec(128, iv))
        String(cipher.doFinal(ciphertext), Charsets.UTF_8)
    }.getOrNull()

    fun saveToken(token: String) {
        val encrypted = encrypt(token)
        if (encrypted != null) prefs.edit().putString(KEY_TOKEN, encrypted).apply()
    }

    fun loadToken(): String? {
        val encrypted = prefs.getString(KEY_TOKEN, null) ?: return null
        val token = decrypt(encrypted)
        if (token == null) prefs.edit().remove(KEY_TOKEN).apply()
        return token
    }

    fun clearToken() {
        prefs.edit().remove(KEY_TOKEN).apply()
    }

    var fingerprintEnabled: Boolean
        get() = prefs.getBoolean(KEY_FP_ENABLED, false)
        set(value) = prefs.edit().putBoolean(KEY_FP_ENABLED, value).apply()

    var piggyLockEnabled: Boolean
        get() = prefs.getBoolean(KEY_PIGGY_LOCK, false)
        set(value) = prefs.edit().putBoolean(KEY_PIGGY_LOCK, value).apply()

    var confirmOpsEnabled: Boolean
        get() = prefs.getBoolean(KEY_CONFIRM_OPS, false)
        set(value) = prefs.edit().putBoolean(KEY_CONFIRM_OPS, value).apply()

    companion object {
        private const val ALIAS = "expense_tracker_session_key"
        private const val TRANSFORMATION = "AES/GCM/NoPadding"
        private const val KEY_TOKEN = "session_token"
        private const val KEY_FP_ENABLED = "fingerprint_login_enabled"
        private const val KEY_PIGGY_LOCK = "piggy_lock_enabled"
        private const val KEY_CONFIRM_OPS = "confirm_ops_enabled"
    }
}

/**
 * Stores the fingerprint-login token behind an auth-per-use Android Keystore
 * key. The key needs a successful BiometricPrompt authentication before the
 * cipher can encrypt or decrypt, and Android invalidates it automatically when
 * the enrolled biometrics change. No fingerprint image or template is ever
 * read or stored by the app.
 */
class BiometricTokenStore(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences("expense_biometric_prefs", Context.MODE_PRIVATE)
    private val keyStore = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

    sealed interface DecryptPrep {
        data class Ready(val cipher: Cipher, val ciphertext: ByteArray) : DecryptPrep
        data object Missing : DecryptPrep
        data object Invalidated : DecryptPrep
    }

    fun hasStoredToken(): Boolean =
        prefs.contains(KEY_IV) && prefs.contains(KEY_CIPHERTEXT)

    fun resetKey() {
        prefs.edit().clear().apply()
        runCatching { keyStore.deleteEntry(ALIAS) }
    }

    fun clear() = resetKey()

    private fun ensureKey(): SecretKey {
        (keyStore.getKey(ALIAS, null) as? SecretKey)?.let { return it }
        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        val builder = KeyGenParameterSpec.Builder(
            ALIAS,
            KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT,
        )
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
            .setKeySize(256)
            .setInvalidatedByBiometricEnrollment(true)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            builder.setUserAuthenticationParameters(
                0,
                KeyProperties.AUTH_BIOMETRIC_STRONG or KeyProperties.AUTH_DEVICE_CREDENTIAL,
            )
        } else {
            builder.setUserAuthenticationValidityDurationSeconds(-1)
        }
        generator.init(builder.build())
        return generator.generateKey()
    }

    fun newEncryptCipher(): Cipher {
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(Cipher.ENCRYPT_MODE, ensureKey())
        return cipher
    }

    fun storeEncrypted(cipher: Cipher, token: String) {
        val ciphertext = cipher.doFinal(token.toByteArray(Charsets.UTF_8))
        prefs.edit()
            .putString(KEY_IV, Base64.encodeToString(cipher.iv, Base64.NO_WRAP))
            .putString(KEY_CIPHERTEXT, Base64.encodeToString(ciphertext, Base64.NO_WRAP))
            .apply()
    }

    fun prepareDecrypt(): DecryptPrep {
        val ivEncoded = prefs.getString(KEY_IV, null)
        val ciphertextEncoded = prefs.getString(KEY_CIPHERTEXT, null)
        if (ivEncoded == null || ciphertextEncoded == null) return DecryptPrep.Missing

        return try {
            val key = (keyStore.getKey(ALIAS, null) as? SecretKey) ?: return DecryptPrep.Invalidated
            val iv = Base64.decode(ivEncoded, Base64.NO_WRAP)
            val ciphertext = Base64.decode(ciphertextEncoded, Base64.NO_WRAP)
            val cipher = Cipher.getInstance(TRANSFORMATION)
            cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, iv))
            DecryptPrep.Ready(cipher, ciphertext)
        } catch (e: KeyPermanentlyInvalidatedException) {
            DecryptPrep.Invalidated
        } catch (e: UnrecoverableKeyException) {
            DecryptPrep.Invalidated
        } catch (e: Exception) {
            DecryptPrep.Missing
        }
    }

    companion object {
        private const val ALIAS = "expense_tracker_biometric_key"
        private const val TRANSFORMATION = "AES/GCM/NoPadding"
        private const val KEY_IV = "bio_token_iv"
        private const val KEY_CIPHERTEXT = "bio_token_ciphertext"
    }
}
