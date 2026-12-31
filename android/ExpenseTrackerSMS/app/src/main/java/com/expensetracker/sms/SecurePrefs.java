package com.expensetracker.sms;

import android.content.Context;
import android.content.SharedPreferences;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.util.Base64;

import java.nio.charset.StandardCharsets;
import java.security.KeyStore;

import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;

/**
 * Stores the SMS API token encrypted with an Android Keystore AES-256-GCM key.
 * The server URL is kept in normal preferences.
 */
public final class SecurePrefs {
    private static final String PREFS = "ExpenseTrackerSMS";
    private static final String TOKEN_KEY = "api_token_enc";
    private static final String LEGACY_TOKEN_KEY = "api_token";
    private static final String SERVER_KEY = "server_url";
    private static final String KEY_ALIAS = "expense_tracker_sms_token_key";
    private static final String TRANSFORMATION = "AES/GCM/NoPadding";

    private SecurePrefs() {}

    private static SharedPreferences prefs(Context context) {
        return context.getApplicationContext().getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    public static String getServerUrl(Context context) {
        return prefs(context).getString(SERVER_KEY, "");
    }

    public static String getToken(Context context) {
        SharedPreferences p = prefs(context);
        String stored = p.getString(TOKEN_KEY, null);
        if (stored != null && !stored.isEmpty()) {
            try {
                return decrypt(stored);
            } catch (Exception e) {
                p.edit().remove(TOKEN_KEY).apply();
                return "";
            }
        }

        // Migrate an old plaintext token once, then remove the plaintext copy.
        String legacy = p.getString(LEGACY_TOKEN_KEY, null);
        if (legacy != null && !legacy.isEmpty()) {
            try {
                String encrypted = encrypt(legacy);
                p.edit().putString(TOKEN_KEY, encrypted).remove(LEGACY_TOKEN_KEY).apply();
                return legacy;
            } catch (Exception e) {
                p.edit().remove(LEGACY_TOKEN_KEY).apply();
            }
        }
        return "";
    }

    public static boolean saveConfig(Context context, String token, String serverUrl) {
        SharedPreferences.Editor editor = prefs(context).edit();
        editor.putString(SERVER_KEY, serverUrl);
        if (token.isEmpty()) {
            editor.remove(TOKEN_KEY).remove(LEGACY_TOKEN_KEY);
        } else {
            try {
                editor.putString(TOKEN_KEY, encrypt(token)).remove(LEGACY_TOKEN_KEY);
            } catch (Exception e) {
                return false;
            }
        }
        editor.apply();
        return true;
    }

    private static SecretKey getOrCreateKey() throws Exception {
        KeyStore keyStore = KeyStore.getInstance("AndroidKeyStore");
        keyStore.load(null);
        java.security.Key existing = keyStore.getKey(KEY_ALIAS, null);
        if (existing instanceof SecretKey) return (SecretKey) existing;

        KeyGenerator generator = KeyGenerator.getInstance(
                KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore");
        KeyGenParameterSpec spec = new KeyGenParameterSpec.Builder(
                KEY_ALIAS,
                KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setKeySize(256)
                .build();
        generator.init(spec);
        return generator.generateKey();
    }

    private static String encrypt(String plain) throws Exception {
        Cipher cipher = Cipher.getInstance(TRANSFORMATION);
        cipher.init(Cipher.ENCRYPT_MODE, getOrCreateKey());
        byte[] ciphertext = cipher.doFinal(plain.getBytes(StandardCharsets.UTF_8));
        return Base64.encodeToString(cipher.getIV(), Base64.NO_WRAP) + ":" +
                Base64.encodeToString(ciphertext, Base64.NO_WRAP);
    }

    private static String decrypt(String encoded) throws Exception {
        String[] parts = encoded.split(":", 2);
        if (parts.length != 2) throw new IllegalArgumentException("Bad encrypted value");
        byte[] iv = Base64.decode(parts[0], Base64.NO_WRAP);
        byte[] ciphertext = Base64.decode(parts[1], Base64.NO_WRAP);
        Cipher cipher = Cipher.getInstance(TRANSFORMATION);
        cipher.init(Cipher.DECRYPT_MODE, getOrCreateKey(), new GCMParameterSpec(128, iv));
        return new String(cipher.doFinal(ciphertext), StandardCharsets.UTF_8);
    }
}
