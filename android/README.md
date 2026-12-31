# Expense Tracker Android App

Native Android client for the existing Expense Tracker PHP/MySQL backend.
Kotlin + Jetpack Compose + Material 3 + MVVM + Retrofit + Room, with Android
`BiometricPrompt` fingerprint security.

- Package: `com.expensetracker.app`
- minSdk 26, compile/target SDK 35
- Project: `android/ExpenseTrackerApp`
- Debug APK: `android/ExpenseTrackerApp/app/build/outputs/apk/debug/app-debug.apk`
- Signed release APK: `android/ExpenseTrackerApp/app/build/outputs/apk/release/app-release.apk`

## Features

- Registration, email OTP activation, login, onboarding (profile + optional bank), dashboard, expenses, income, budgets, Piggy Bank goals (deposit, withdraw, auto-save), reports, bank accounts, settings/profile/password.
- Fingerprint login (opt-in in Settings after normal email/password or OTP auth).
- Piggy Bank fingerprint lock with per-open authentication, background relock, and a server-verified password fallback.
- Optional biometric confirmation for sensitive Piggy Bank operations (deposit, withdraw, goal delete).
- Offline Room cache for dashboard, transaction lists, meta and profile. Savings/Piggy data is never written to the cache; cached Piggy values are masked while the lock is active.

## API configuration

Base URL is `BuildConfig.API_BASE_URL` in `app/build.gradle.kts`:

- Debug default: `http://10.0.2.2:8080/ExpenseTracker/api/v1/` (Android emulator host loopback).
- Release default: `https://expensetracker.example.com/api/v1/` — **replace with your real HTTPS API URL**:

```bash
gradle :app:assembleRelease -PAPI_BASE_URL=https://your-domain.example/ExpenseTracker/api/v1/
```

Release builds block cleartext HTTP (`usesCleartextTraffic=false`). Debug builds allow it for local XAMPP testing. Apache must listen on port 8080 and be reachable from the device/emulator.

For a physical device on the same Wi-Fi, build debug with your PC's LAN IP, e.g. `-PAPI_BASE_URL=http://192.168.1.10:8080/ExpenseTracker/api/v1/`.

## Build

```bash
cd android/ExpenseTrackerApp
export JAVA_HOME="C:\Users\<you>\.jdks\jdk-21"
gradle :app:assembleDebug --console=plain
gradle :app:assembleRelease --console=plain
```

Release signing reads `android/ExpenseTrackerApp/keystore.properties` (see `keystore.properties.example`). Keep the real keystore and properties file outside the public repository and out of version control; use your own production keystore before publishing.

## Security design

### Fingerprint login

- Enabled only from Settings while signed in with email/password or OTP. A fresh BiometricPrompt confirmation is required to enroll the current session token.
- The login token is encrypted with an AES-256-GCM key in the Android Keystore that requires authentication for every use (`setUserAuthenticationRequired(true)`, biometric strong or device credential). `setInvalidatedByBiometricEnrollment(true)` invalidates the key when a new fingerprint is enrolled.
- When fingerprint login is enabled, the regular Keystore-encrypted session token is removed from preferences. The token exists only in memory after a successful unlock.
- On lock screen the app shows an animated fingerprint control, auto-prompts BiometricPrompt, and provides retry, cancel and "Use password" (returns to normal login).
- If the Keystore key is invalidated (new fingerprint enrolled / all fingerprints removed), encrypted token data is cleared, fingerprint login is disabled and the user returns to the normal login screen with an explanation. A cancelled/failed prompt never unlocks or reveals data.
- No fingerprint image or template is ever read, stored or transmitted. Android's system BiometricPrompt handles all matching.

### Piggy Bank lock

- Separate opt-in lock from Settings, with "Lock now".
- Unlocks only after BiometricPrompt success (fingerprint or device credential). On failure or cancel the savings state stays unloaded, `SavingsViewModel` drops its data, and the screen shows only the locked placeholder.
- Relocks automatically when the app goes to background (`ProcessLifecycleOwner` `ON_STOP`) and when leaving the Piggy Bank screen.
- Dashboard and cached profile/transactions mask Piggy values while the lock is active.
- Password fallback calls `POST me/verify-password` (server-verified account password, rate-limited, no token issued) and unlocks only after HTTP success.
- Savings data is never cached on disk in Room.

### Sensitive operations

- Optional setting: confirm Piggy Bank deposit, withdrawal and goal delete with BiometricPrompt. No password fallback for this confirmation.
- All server calls still use the Bearer token; biometric unlock is an app-level gate plus Keystore protection, not a replacement for server authentication.

### Token/session storage

- Normal session token: AES-256-GCM Android Keystore key, stored encrypted in `SharedPreferences`.
- Fingerprint-login token: separate auth-per-use Keystore key (`BiometricTokenStore`).
- `401` from an authenticated endpoint clears the session.

## Manual test checklist (device/emulator with enrolled fingerprint)

1. Register or log in with email/password, complete onboarding.
2. Enable Settings → Fingerprint login; confirm BiometricPrompt; accept.
3. Force-stop and relaunch: the biometric lock screen appears. Verify cancel, failed fingerprint, retry, and success unlock.
4. Use "Use password" → normal login; confirm data is intact.
5. Disable and re-enable fingerprint login in Settings.
6. Enroll an additional fingerprint in system settings (or remove all fingerprints): the stored token must be invalidated and the app must return to login with a message.
7. Enable Settings → Piggy Bank lock. Open Piggy Bank: prompt appears, details hidden until success. Cancel/fail: still hidden. Background and return: prompt appears again.
8. Use Piggy Bank password fallback: wrong password rejected, correct password unlocks.
9. Enable "Confirm savings transactions": deposit/withdraw/delete each require BiometricPrompt.
10. Test device credential fallback (PIN/pattern/password) on the BiometricPrompt when fingerprint fails.

## Verification status

- `:app:assembleDebug` and `:app:assembleRelease`: BUILD SUCCESSFUL.
- Release APK verified with `apksigner` (APK Signature Scheme v2).
- Backend API suite: 134 passed, 0 failed.
- The biometric flows above must be exercised on a real device or emulator with an enrolled fingerprint; see the final delivery note for which tests were actually run.
