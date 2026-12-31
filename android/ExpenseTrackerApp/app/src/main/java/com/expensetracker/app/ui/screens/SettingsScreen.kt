package com.expensetracker.app.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.AccountBalance
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.ChevronRight
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.Logout
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material.icons.rounded.Shield
import androidx.compose.material.icons.rounded.VerifiedUser
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.expensetracker.app.ExpenseApp
import com.expensetracker.app.Routes
import com.expensetracker.app.data.UserDto
import com.expensetracker.app.security.BiometricAuth
import com.expensetracker.app.security.BiometricResult
import com.expensetracker.app.ui.AppCard
import com.expensetracker.app.ui.AppTextField
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.BannerMessage
import com.expensetracker.app.ui.ErrorView
import com.expensetracker.app.ui.LoadingView
import com.expensetracker.app.ui.PasswordField
import com.expensetracker.app.ui.SettingsViewModel
import com.expensetracker.app.ui.formatMoneyPlain
import com.expensetracker.app.ui.theme.Indigo
import com.expensetracker.app.ui.theme.Teal
import kotlinx.coroutines.launch

private fun securityResultMessage(result: BiometricResult, cancelled: String): String = when (result) {
    is BiometricResult.Cancelled -> result.message ?: cancelled
    is BiometricResult.Failed -> result.message
    is BiometricResult.NotAvailable -> result.message
    is BiometricResult.LockedOut -> result.message
    BiometricResult.Success -> ""
}

@Composable
fun SettingsScreen(app: ExpenseApp, onNavigate: (String) -> Unit) {
    val vm: SettingsViewModel = viewModel(factory = AppViewModelFactory(app))
    val ui by vm.ui.collectAsStateWithLifecycle()
    val session = app.container.session
    val security = app.container.security
    val fingerprintEnabled by session.fingerprintEnabled.collectAsStateWithLifecycle()
    val piggyLockEnabled by session.piggyLockEnabled.collectAsStateWithLifecycle()
    val confirmOpsEnabled by session.confirmOpsEnabled.collectAsStateWithLifecycle()
    val activity = LocalContext.current as FragmentActivity
    val scope = rememberCoroutineScope()
    val snackbarHostState = remember { SnackbarHostState() }
    val lifecycleOwner = LocalLifecycleOwner.current

    var availability by remember { mutableStateOf(BiometricAuth.availability(activity)) }
    var biometricBusy by remember { mutableStateOf(false) }
    var showProfileDialog by remember { mutableStateOf(false) }
    var showPasswordDialog by remember { mutableStateOf(false) }

    LaunchedEffect(ui.message) {
        ui.message?.let {
            snackbarHostState.showSnackbar(it)
            vm.clearMessage()
        }
    }

    DisposableEffect(lifecycleOwner) {
        val observer = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_RESUME) {
                availability = BiometricAuth.availability(activity)
            }
        }
        lifecycleOwner.lifecycle.addObserver(observer)
        onDispose { lifecycleOwner.lifecycle.removeObserver(observer) }
    }

    fun notify(message: String) {
        if (message.isNotBlank()) {
            scope.launch { snackbarHostState.showSnackbar(message) }
        }
    }

    fun toggleFingerprint(want: Boolean) {
        if (biometricBusy) return
        if (!want) {
            security.disableFingerprintLogin()
            notify("Fingerprint login disabled. You can still use your current session.")
            return
        }
        val current = BiometricAuth.availability(activity)
        availability = current
        if (!current.fingerprintAvailable) {
            notify(current.message)
            return
        }
        biometricBusy = true
        scope.launch {
            val result = security.enableFingerprintLogin(activity)
            biometricBusy = false
            notify(
                if (result is BiometricResult.Success) {
                    "Fingerprint login enabled. Your token is now protected by an Android Keystore key."
                } else {
                    securityResultMessage(result, "Fingerprint setup cancelled. Nothing was changed.")
                },
            )
        }
    }

    fun togglePiggyLock(want: Boolean) {
        if (biometricBusy) return
        if (!want) {
            session.setPiggyLock(false)
            notify("Piggy Bank lock disabled.")
            return
        }
        val current = BiometricAuth.availability(activity)
        availability = current
        if (!current.secureUnlockAvailable) {
            session.setPiggyLock(true)
            notify("Piggy Bank lock enabled. No screen lock is set, so use your account password to unlock it.")
            return
        }
        biometricBusy = true
        scope.launch {
            val result = security.confirmSensitiveOperation(
                activity,
                "Enable Piggy Bank lock",
                "Confirm it is you to protect your savings goals",
            )
            biometricBusy = false
            if (result is BiometricResult.Success) {
                session.setPiggyLock(true)
                notify("Piggy Bank lock enabled. It locks again when you leave the screen or the app goes to background.")
            } else {
                notify(securityResultMessage(result, "Setup cancelled. Piggy Bank lock is still off."))
            }
        }
    }

    fun toggleConfirmOps(want: Boolean) {
        if (biometricBusy) return
        if (!want) {
            session.setConfirmOps(false)
            notify("Confirmation for savings transactions disabled.")
            return
        }
        val current = BiometricAuth.availability(activity)
        availability = current
        if (!current.secureUnlockAvailable) {
            notify("Set a fingerprint or device screen lock on this device first.")
            return
        }
        biometricBusy = true
        scope.launch {
            val result = security.confirmSensitiveOperation(
                activity,
                "Enable transaction confirmation",
                "Confirm it is you to turn on this protection",
            )
            biometricBusy = false
            if (result is BiometricResult.Success) {
                session.setConfirmOps(true)
                notify("Deposits, withdrawals and goal deletion will now ask for confirmation.")
            } else {
                notify(securityResultMessage(result, "Setup cancelled. Confirmation is still off."))
            }
        }
    }

    Box(Modifier.fillMaxSize()) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(horizontal = 16.dp, vertical = 14.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            item {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text("Settings", style = MaterialTheme.typography.headlineMedium)
                        Text("Profile, security and account preferences", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    IconButton(onClick = { vm.load() }) { Icon(Icons.Rounded.Refresh, contentDescription = "Refresh settings") }
                }
            }
            val user = ui.user
            when {
                ui.loading && user == null -> item { LoadingView("Loading your profile…", Modifier.height(380.dp)) }
                ui.error != null && user == null -> item { ErrorView(ui.error ?: "Could not load settings.", onRetry = { vm.load() }, Modifier.height(380.dp)) }
                user != null -> {
                    item {
                        AppCard(modifier = Modifier.fillMaxWidth()) {
                            Row(verticalAlignment = Alignment.CenterVertically) {
                                Box(
                                    modifier = Modifier
                                        .size(56.dp)
                                        .clip(CircleShape)
                                        .background(Brush.linearGradient(listOf(Indigo, Teal))),
                                    contentAlignment = Alignment.Center,
                                ) {
                                    Text(
                                        user.name.take(1).uppercase().ifBlank { "E" },
                                        color = Color.White,
                                        style = MaterialTheme.typography.titleLarge,
                                    )
                                }
                                Spacer(Modifier.width(14.dp))
                                Column(Modifier.weight(1f)) {
                                    Text(user.name, style = MaterialTheme.typography.titleLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
                                    Text(user.email, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
                                    if (user.mobile_number?.isNotBlank() == true) {
                                        Text(user.mobile_number ?: "", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                                    }
                                }
                            }
                            Spacer(Modifier.height(14.dp))
                            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                CountTile("Expenses", ui.counts?.expenses ?: 0, Modifier.weight(1f))
                                CountTile("Income", ui.counts?.incomes ?: 0, Modifier.weight(1f))
                                CountTile("Banks", ui.counts?.bank_accounts ?: 0, Modifier.weight(1f))
                                CountTile("Goals", ui.counts?.savings_goals ?: 0, Modifier.weight(1f))
                            }
                            Spacer(Modifier.height(8.dp))
                            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                TextButton(
                                    onClick = {
                                        vm.clearMessage()
                                        showProfileDialog = true
                                    },
                                    modifier = Modifier.weight(1f),
                                ) { Text("Edit profile") }
                                TextButton(
                                    onClick = {
                                        vm.clearMessage()
                                        showPasswordDialog = true
                                    },
                                    modifier = Modifier.weight(1f),
                                ) { Text("Change password") }
                            }
                        }
                    }

                    item {
                        AppCard(modifier = Modifier.fillMaxWidth()) {
                            Row(verticalAlignment = Alignment.CenterVertically) {
                                Icon(Icons.Rounded.Shield, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
                                Spacer(Modifier.width(8.dp))
                                Text("Security & privacy", style = MaterialTheme.typography.titleMedium)
                            }
                            Spacer(Modifier.height(4.dp))
                            Text(
                                "Protected by Android BiometricPrompt and Android Keystore. The app never sees or stores fingerprint images or templates.",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                            Spacer(Modifier.height(12.dp))

                            SecurityToggleRow(
                                icon = Icons.Rounded.Fingerprint,
                                title = "Fingerprint login",
                                subtitle = when {
                                    fingerprintEnabled -> "On · The app asks for your fingerprint or device screen lock when opened again."
                                    availability.fingerprintAvailable -> "Off · Confirm your fingerprint to protect your saved login token."
                                    else -> availability.message
                                },
                                checked = fingerprintEnabled,
                                enabled = !biometricBusy && (fingerprintEnabled || availability.fingerprintAvailable),
                                onCheckedChange = { toggleFingerprint(it) },
                            )
                            if (fingerprintEnabled) {
                                Spacer(Modifier.height(6.dp))
                                Text(
                                    "Your login token is encrypted with an Android Keystore key that needs authentication. If you add or remove fingerprints, Android invalidates the key and asks you to log in with your password.",
                                    style = MaterialTheme.typography.bodySmall,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }

                            HorizontalDivider(Modifier.padding(vertical = 12.dp), color = MaterialTheme.colorScheme.outlineVariant)

                            SecurityToggleRow(
                                icon = Icons.Rounded.Lock,
                                title = "Lock Piggy Bank",
                                subtitle = if (piggyLockEnabled) {
                                    "On · Asks every time Piggy Bank opens and locks again when you leave it or the app goes to background."
                                } else {
                                    "Off · Require fingerprint, device screen lock or account password before showing savings."
                                },
                                checked = piggyLockEnabled,
                                enabled = !biometricBusy,
                                onCheckedChange = { togglePiggyLock(it) },
                            )
                            if (piggyLockEnabled) {
                                Spacer(Modifier.height(4.dp))
                                TextButton(
                                    onClick = {
                                        session.lockPiggy()
                                        notify("Piggy Bank locked. Open the Piggy Bank tab to verify again.")
                                    },
                                ) { Text("Lock Piggy Bank now") }
                                Text(
                                    "If biometrics are unavailable, use your device screen lock or your account password (verified by the server).",
                                    style = MaterialTheme.typography.bodySmall,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }

                            HorizontalDivider(Modifier.padding(vertical = 12.dp), color = MaterialTheme.colorScheme.outlineVariant)

                            SecurityToggleRow(
                                icon = Icons.Rounded.VerifiedUser,
                                title = "Confirm savings transactions",
                                subtitle = if (confirmOpsEnabled) {
                                    "On · Deposits, withdrawals and goal deletion ask for confirmation first."
                                } else {
                                    "Off · Optionally confirm sensitive financial operations with fingerprint or device screen lock."
                                },
                                checked = confirmOpsEnabled,
                                enabled = !biometricBusy,
                                onCheckedChange = { toggleConfirmOps(it) },
                            )

                            if (biometricBusy) {
                                Spacer(Modifier.height(12.dp))
                                Row(verticalAlignment = Alignment.CenterVertically) {
                                    CircularProgressIndicator(Modifier.size(16.dp), strokeWidth = 2.dp)
                                    Spacer(Modifier.width(8.dp))
                                    Text("Waiting for Android authentication…", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                                }
                            }
                        }
                    }

                    item {
                        AppCard(modifier = Modifier.fillMaxWidth(), contentPadding = 6.dp) {
                            ShortcutRow(
                                icon = Icons.Rounded.AccountBalanceWallet,
                                title = "Monthly budget",
                                subtitle = "Set a limit and track spending pace",
                                onClick = { onNavigate(Routes.BUDGET) },
                            )
                            HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant)
                            ShortcutRow(
                                icon = Icons.Rounded.AccountBalance,
                                title = "Bank accounts",
                                subtitle = "Manage accounts, default account and ledger",
                                onClick = { onNavigate(Routes.BANKS) },
                            )
                        }
                    }

                    item {
                        AppCard(modifier = Modifier.fillMaxWidth()) {
                            Row(verticalAlignment = Alignment.CenterVertically) {
                                Icon(Icons.Rounded.Shield, contentDescription = null, tint = Teal, modifier = Modifier.size(20.dp))
                                Spacer(Modifier.width(8.dp))
                                Text("How your data is protected", style = MaterialTheme.typography.titleSmall)
                            }
                            Spacer(Modifier.height(8.dp))
                            PrivacyLine("Fingerprints are verified by Android on this device. The app never receives fingerprint images or templates.")
                            PrivacyLine("Passwords are sent only to your server for verification and are never stored on this device.")
                            PrivacyLine("Session tokens are encrypted with Android Keystore. Fingerprint login uses an authentication-bound key.")
                            PrivacyLine("Piggy Bank details are not cached on disk and are cleared from memory when the module locks.")
                            PrivacyLine("Bank account numbers stay on the server. Only the masked form is shown in the app.")
                        }
                    }

                    item {
                        OutlinedButton(
                            onClick = { vm.logout() },
                            modifier = Modifier.fillMaxWidth().height(52.dp),
                            shape = RoundedCornerShape(16.dp),
                            colors = ButtonDefaults.outlinedButtonColors(contentColor = MaterialTheme.colorScheme.error),
                        ) {
                            Icon(Icons.Rounded.Logout, contentDescription = null, modifier = Modifier.size(20.dp))
                            Spacer(Modifier.width(8.dp))
                            Text("Log out")
                        }
                        Spacer(Modifier.height(6.dp))
                        Text(
                            "Logging out revokes the session token on the server and disables fingerprint login on this device.",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }

                    item {
                        Text(
                            "Expense Tracker 2.0.0 · Native Android app",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            modifier = Modifier.fillMaxWidth().padding(vertical = 10.dp),
                        )
                    }
                }
            }
            item { Spacer(Modifier.height(20.dp)) }
        }
        SnackbarHost(hostState = snackbarHostState, modifier = Modifier.align(Alignment.BottomCenter).padding(12.dp))
    }

    if (showProfileDialog && ui.user != null) {
        ProfileDialog(
            user = ui.user!!,
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    showProfileDialog = false
                    vm.clearMessage()
                }
            },
            onSave = { name, email, mobile, budget ->
                vm.updateProfile(name, email, mobile, budget) { success ->
                    if (success) {
                        showProfileDialog = false
                        vm.clearMessage()
                    }
                }
            },
        )
    }

    if (showPasswordDialog) {
        ChangePasswordDialog(
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    showPasswordDialog = false
                    vm.clearMessage()
                }
            },
            onSave = { current, new, confirm ->
                vm.changePassword(current, new, confirm) { success ->
                    if (success) {
                        showPasswordDialog = false
                        vm.clearMessage()
                    }
                }
            },
        )
    }
}

@Composable
private fun CountTile(label: String, count: Int, modifier: Modifier = Modifier) {
    Column(
        modifier = modifier
            .clip(RoundedCornerShape(12.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.65f))
            .padding(vertical = 8.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        Text(count.toString(), style = MaterialTheme.typography.titleMedium)
        Text(label, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

@Composable
private fun SecurityToggleRow(
    icon: ImageVector,
    title: String,
    subtitle: String,
    checked: Boolean,
    enabled: Boolean,
    onCheckedChange: (Boolean) -> Unit,
) {
    Row(verticalAlignment = Alignment.CenterVertically) {
        Box(
            modifier = Modifier
                .size(40.dp)
                .clip(CircleShape)
                .background(MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.7f)),
            contentAlignment = Alignment.Center,
        ) {
            Icon(icon, contentDescription = null, tint = MaterialTheme.colorScheme.primary, modifier = Modifier.size(22.dp))
        }
        Spacer(Modifier.width(12.dp))
        Column(Modifier.weight(1f)) {
            Text(title, style = MaterialTheme.typography.titleSmall)
            Text(subtitle, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Spacer(Modifier.width(8.dp))
        Switch(checked = checked, onCheckedChange = onCheckedChange, enabled = enabled)
    }
}

@Composable
private fun ShortcutRow(icon: ImageVector, title: String, subtitle: String, onClick: () -> Unit) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(14.dp))
            .clickable(onClick = onClick)
            .padding(horizontal = 10.dp, vertical = 12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Icon(icon, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
        Spacer(Modifier.width(12.dp))
        Column(Modifier.weight(1f)) {
            Text(title, style = MaterialTheme.typography.titleSmall)
            Text(subtitle, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        Icon(Icons.Rounded.ChevronRight, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

@Composable
private fun PrivacyLine(text: String) {
    Row(modifier = Modifier.padding(vertical = 3.dp)) {
        Text("•", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.primary)
        Spacer(Modifier.width(6.dp))
        Text(text, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

@Composable
private fun ProfileDialog(
    user: UserDto,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (String, String, String, String) -> Unit,
) {
    var name by remember { mutableStateOf(user.name) }
    var email by remember { mutableStateOf(user.email) }
    var mobile by remember { mutableStateOf(user.mobile_number.orEmpty()) }
    var budget by remember {
        mutableStateOf(if (user.monthly_budget > 0) formatMoneyPlain(user.monthly_budget) else "")
    }
    var localError by remember { mutableStateOf<String?>(null) }

    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        title = { Text("Edit profile") },
        text = {
            Column {
                AppTextField(value = name, onValueChange = { name = it }, label = "Full name")
                Spacer(Modifier.height(10.dp))
                AppTextField(value = email, onValueChange = { email = it }, label = "Email address", keyboardType = KeyboardType.Email)
                Spacer(Modifier.height(10.dp))
                AppTextField(value = mobile, onValueChange = { mobile = it }, label = "Mobile number (optional)", keyboardType = KeyboardType.Phone)
                Spacer(Modifier.height(10.dp))
                AppTextField(
                    value = budget,
                    onValueChange = { budget = it.filter { ch -> ch.isDigit() || ch == '.' } },
                    label = "Monthly budget (₹, optional)",
                    keyboardType = KeyboardType.Decimal,
                )
                if (localError != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(localError ?: "", isError = true)
                }
                if (error != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(error, isError = true)
                }
                Spacer(Modifier.height(6.dp))
                Text(
                    "Changing your email does not change your password. The profile is shared with the website.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        },
        confirmButton = {
            Button(
                onClick = {
                    val parsedBudget = budget.toDoubleOrNull()
                    localError = when {
                        name.trim().length < 2 -> "Enter your full name."
                        !email.contains("@") || !email.contains(".") -> "Enter a valid email address."
                        budget.isNotBlank() && (parsedBudget == null || parsedBudget < 0) -> "Enter a valid monthly budget."
                        else -> null
                    }
                    if (localError == null) onSave(name.trim(), email.trim(), mobile.trim(), budget.trim())
                },
                enabled = !saving,
                shape = RoundedCornerShape(12.dp),
            ) { Text(if (saving) "Saving…" else "Save") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") }
        },
    )
}

@Composable
private fun ChangePasswordDialog(
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (String, String, String) -> Unit,
) {
    var current by remember { mutableStateOf("") }
    var new by remember { mutableStateOf("") }
    var confirm by remember { mutableStateOf("") }
    var localError by remember { mutableStateOf<String?>(null) }

    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        title = { Text("Change password") },
        text = {
            Column {
                PasswordField(value = current, onValueChange = { current = it }, label = "Current password")
                Spacer(Modifier.height(10.dp))
                PasswordField(value = new, onValueChange = { new = it }, label = "New password")
                Spacer(Modifier.height(10.dp))
                PasswordField(value = confirm, onValueChange = { confirm = it }, label = "Confirm new password")
                if (localError != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(localError ?: "", isError = true)
                }
                if (error != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(error, isError = true)
                }
                Spacer(Modifier.height(6.dp))
                Text(
                    "All signed-in devices are signed out after a password change, including this app.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        },
        confirmButton = {
            Button(
                onClick = {
                    localError = when {
                        current.isBlank() -> "Enter your current password."
                        new.isBlank() -> "Enter a new password."
                        new != confirm -> "New passwords do not match."
                        else -> null
                    }
                    if (localError == null) onSave(current, new, confirm)
                },
                enabled = !saving,
                shape = RoundedCornerShape(12.dp),
            ) { Text(if (saving) "Saving…" else "Change password") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") }
        },
    )
}
