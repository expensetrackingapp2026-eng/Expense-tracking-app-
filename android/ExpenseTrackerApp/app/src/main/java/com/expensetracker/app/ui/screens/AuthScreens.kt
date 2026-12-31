package com.expensetracker.app.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.systemBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.ArrowBack
import androidx.compose.material.icons.rounded.Email
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.Shield
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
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
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import com.expensetracker.app.data.MetaData
import com.expensetracker.app.data.UserDto
import com.expensetracker.app.ui.AppTextField
import com.expensetracker.app.ui.AuthViewModel
import com.expensetracker.app.ui.BannerMessage
import com.expensetracker.app.ui.FingerprintPhase
import com.expensetracker.app.ui.FingerprintVisual
import com.expensetracker.app.ui.PasswordField
import com.expensetracker.app.ui.PrimaryButton
import com.expensetracker.app.ui.SecondaryButton
import com.expensetracker.app.ui.SelectorField
import com.expensetracker.app.ui.formatMoneyPlain
import com.expensetracker.app.ui.theme.Emerald
import com.expensetracker.app.ui.theme.Indigo
import com.expensetracker.app.ui.theme.IndigoDark
import com.expensetracker.app.ui.theme.Teal
import kotlinx.coroutines.launch

@Composable
fun SplashScreen() {
    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(Brush.linearGradient(listOf(Indigo, IndigoDark))),
        contentAlignment = Alignment.Center,
    ) {
        Column(horizontalAlignment = Alignment.CenterHorizontally) {
            Box(
                modifier = Modifier
                    .size(88.dp)
                    .clip(CircleShape)
                    .background(Color.White.copy(alpha = 0.16f)),
                contentAlignment = Alignment.Center,
            ) {
                Icon(Icons.Rounded.AccountBalanceWallet, contentDescription = null, tint = Color.White, modifier = Modifier.size(46.dp))
            }
            Spacer(Modifier.height(18.dp))
            Text("Expense Tracker", style = MaterialTheme.typography.headlineMedium, color = Color.White)
            Spacer(Modifier.height(20.dp))
            CircularProgressIndicator(color = Color.White, strokeWidth = 3.dp)
        }
    }
}

@Composable
fun BiometricLockScreen(authVm: AuthViewModel) {
    val ui by authVm.ui.collectAsStateWithLifecycle()
    val activity = LocalContext.current as FragmentActivity
    val scope = rememberCoroutineScope()
    var phase by remember { mutableStateOf(FingerprintPhase.Idle) }
    var promptedOnce by remember { mutableStateOf(false) }

    fun startUnlock() {
        if (ui.loading) return
        phase = FingerprintPhase.Scanning
        authVm.unlockWithBiometric(activity) { phase = FingerprintPhase.Failure }
    }

    LaunchedEffect(ui.loading, ui.error) {
        phase = when {
            ui.loading && ui.error == null -> FingerprintPhase.Scanning
            ui.error != null -> FingerprintPhase.Failure
            else -> FingerprintPhase.Idle
        }
    }

    LaunchedEffect(Unit) {
        if (!promptedOnce) {
            promptedOnce = true
            startUnlock()
        }
    }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(
                Brush.verticalGradient(
                    listOf(
                        MaterialTheme.colorScheme.background,
                        MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.55f),
                    ),
                ),
            ),
    ) {
        Column(
            modifier = Modifier
                .fillMaxSize()
                .systemBarsPadding()
                .padding(horizontal = 28.dp, vertical = 24.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.Center,
        ) {
            Box(
                modifier = Modifier
                    .size(64.dp)
                    .clip(CircleShape)
                    .background(MaterialTheme.colorScheme.primary),
                contentAlignment = Alignment.Center,
            ) {
                Icon(Icons.Rounded.Lock, contentDescription = null, tint = MaterialTheme.colorScheme.onPrimary, modifier = Modifier.size(30.dp))
            }
            Spacer(Modifier.height(16.dp))
            Text("Expense Tracker", style = MaterialTheme.typography.titleMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            Spacer(Modifier.height(6.dp))
            Text(
                "Unlock with fingerprint",
                style = MaterialTheme.typography.headlineMedium,
                textAlign = TextAlign.Center,
            )
            Spacer(Modifier.height(28.dp))
            FingerprintVisual(phase = phase, size = 156.dp)
            Spacer(Modifier.height(24.dp))
            Text(
                text = when {
                    ui.error != null -> ui.error ?: ""
                    ui.loading -> "Touch the fingerprint sensor or use your device screen lock."
                    phase == FingerprintPhase.Success -> "Identity confirmed"
                    else -> "Verify it is you to open your saved session."
                },
                style = MaterialTheme.typography.bodyMedium,
                color = if (ui.error != null) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.onSurfaceVariant,
                textAlign = TextAlign.Center,
                fontWeight = if (ui.error != null) FontWeight.Medium else FontWeight.Normal,
            )
            Spacer(Modifier.height(28.dp))
            if (ui.error != null) {
                PrimaryButton(
                    text = "Retry fingerprint",
                    onClick = { startUnlock() },
                    loading = ui.loading,
                    enabled = !ui.loading,
                    icon = Icons.Rounded.Fingerprint,
                )
                Spacer(Modifier.height(8.dp))
                TextButton(onClick = { authVm.usePasswordInstead() }, enabled = !ui.loading) {
                    Text("Cancel and use password")
                }
            } else {
                PrimaryButton(
                    text = "Unlock with fingerprint",
                    onClick = { startUnlock() },
                    loading = ui.loading,
                    enabled = !ui.loading,
                    icon = Icons.Rounded.Fingerprint,
                )
                Spacer(Modifier.height(8.dp))
                TextButton(onClick = { authVm.usePasswordInstead() }, enabled = !ui.loading) {
                    Text("Use password instead")
                }
            }
            Spacer(Modifier.height(20.dp))
            Row(verticalAlignment = Alignment.CenterVertically) {
                Icon(Icons.Rounded.Shield, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.size(16.dp))
                Spacer(Modifier.width(6.dp))
                Text(
                    "Your fingerprint stays on this device. The app never sees or stores it.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                )
            }
        }
    }
}

@Composable
fun LoginScreen(
    authVm: AuthViewModel,
    notice: String? = null,
    onRegister: () -> Unit,
) {
    val ui by authVm.ui.collectAsStateWithLifecycle()
    var identifier by remember { mutableStateOf("") }
    var password by remember { mutableStateOf("") }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background)
            .verticalScroll(rememberScrollState())
            .systemBarsPadding()
            .imePadding()
            .padding(horizontal = 24.dp, vertical = 20.dp),
    ) {
        Spacer(Modifier.height(18.dp))
        Box(
            modifier = Modifier
                .size(64.dp)
                .clip(RoundedCornerShape(20.dp))
                .background(Brush.linearGradient(listOf(Indigo, Teal))),
            contentAlignment = Alignment.Center,
        ) {
            Icon(Icons.Rounded.AccountBalanceWallet, contentDescription = null, tint = Color.White, modifier = Modifier.size(34.dp))
        }
        Spacer(Modifier.height(20.dp))
        Text("Welcome back", style = MaterialTheme.typography.headlineLarge)
        Spacer(Modifier.height(6.dp))
        Text(
            "Sign in to your Expense Tracker account.",
            style = MaterialTheme.typography.bodyLarge,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Spacer(Modifier.height(28.dp))

        if (notice != null) {
            BannerMessage(notice)
            Spacer(Modifier.height(12.dp))
        }
        if (ui.error != null) {
            BannerMessage(ui.error ?: "", isError = true)
            Spacer(Modifier.height(12.dp))
        }
        if (ui.info != null) {
            BannerMessage(ui.info ?: "")
            Spacer(Modifier.height(12.dp))
        }

        AppTextField(
            value = identifier,
            onValueChange = { identifier = it },
            label = "Email or mobile number",
            keyboardType = KeyboardType.Email,
            leadingIcon = Icons.Rounded.Email,
        )
        Spacer(Modifier.height(12.dp))
        PasswordField(value = password, onValueChange = { password = it }, label = "Password")
        Spacer(Modifier.height(20.dp))
        PrimaryButton(
            text = "Sign in",
            onClick = { authVm.login(identifier, password) },
            loading = ui.loading,
            enabled = !ui.loading,
            icon = Icons.Rounded.Lock,
        )
        Spacer(Modifier.height(10.dp))
        SecondaryButton(
            text = "Login with OTP instead",
            onClick = { authVm.requestOtp(identifier) },
            enabled = !ui.loading,
        )
        Spacer(Modifier.height(14.dp))
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.Center,
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Text("New here?", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            TextButton(onClick = { authVm.clearMessages(); onRegister() }) { Text("Create an account") }
        }
        Spacer(Modifier.height(16.dp))
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .clip(RoundedCornerShape(16.dp))
                .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.6f))
                .padding(14.dp),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Icon(Icons.Rounded.Fingerprint, contentDescription = null, tint = MaterialTheme.colorScheme.primary)
            Spacer(Modifier.width(10.dp))
            Text(
                "After signing in, enable fingerprint login in Settings to unlock the app next time with your fingerprint.",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        Spacer(Modifier.height(24.dp))
    }
}

@Composable
fun RegisterScreen(
    authVm: AuthViewModel,
    onBack: () -> Unit,
) {
    val ui by authVm.ui.collectAsStateWithLifecycle()
    var name by remember { mutableStateOf("") }
    var email by remember { mutableStateOf("") }
    var mobile by remember { mutableStateOf("") }
    var password by remember { mutableStateOf("") }
    var confirm by remember { mutableStateOf("") }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background)
            .verticalScroll(rememberScrollState())
            .systemBarsPadding()
            .imePadding()
            .padding(horizontal = 24.dp, vertical = 12.dp),
    ) {
        IconButton(onClick = { authVm.clearMessages(); onBack() }) {
            Icon(Icons.Rounded.ArrowBack, contentDescription = "Back")
        }
        Text("Create your account", style = MaterialTheme.typography.headlineMedium)
        Spacer(Modifier.height(6.dp))
        Text(
            "We will email a 6-digit code to verify your address.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Spacer(Modifier.height(20.dp))
        if (ui.error != null) {
            BannerMessage(ui.error ?: "", isError = true)
            Spacer(Modifier.height(12.dp))
        }
        AppTextField(value = name, onValueChange = { name = it }, label = "Full name")
        Spacer(Modifier.height(12.dp))
        AppTextField(value = email, onValueChange = { email = it }, label = "Email address", keyboardType = KeyboardType.Email)
        Spacer(Modifier.height(12.dp))
        AppTextField(value = mobile, onValueChange = { mobile = it }, label = "Mobile number (optional)", keyboardType = KeyboardType.Phone)
        Spacer(Modifier.height(12.dp))
        PasswordField(value = password, onValueChange = { password = it }, label = "Password")
        Spacer(Modifier.height(12.dp))
        PasswordField(value = confirm, onValueChange = { confirm = it }, label = "Confirm password")
        Spacer(Modifier.height(20.dp))
        PrimaryButton(
            text = "Create account",
            onClick = { authVm.register(name, email, mobile, password, confirm) },
            loading = ui.loading,
            enabled = !ui.loading,
        )
        Spacer(Modifier.height(8.dp))
        TextButton(onClick = { authVm.clearMessages(); onBack() }, modifier = Modifier.fillMaxWidth()) {
            Text("Already have an account? Sign in")
        }
        Spacer(Modifier.height(24.dp))
    }
}

@Composable
fun OtpScreen(
    authVm: AuthViewModel,
    email: String,
    purpose: String,
    onBack: () -> Unit,
) {
    val ui by authVm.ui.collectAsStateWithLifecycle()
    var otp by remember { mutableStateOf("") }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background)
            .verticalScroll(rememberScrollState())
            .systemBarsPadding()
            .imePadding()
            .padding(horizontal = 24.dp, vertical = 12.dp),
    ) {
        IconButton(onClick = { authVm.clearOtp(); onBack() }) {
            Icon(Icons.Rounded.ArrowBack, contentDescription = "Back")
        }
        Box(
            modifier = Modifier
                .size(64.dp)
                .clip(RoundedCornerShape(20.dp))
                .background(MaterialTheme.colorScheme.primaryContainer),
            contentAlignment = Alignment.Center,
        ) {
            Icon(Icons.Rounded.Email, contentDescription = null, tint = MaterialTheme.colorScheme.onPrimaryContainer, modifier = Modifier.size(32.dp))
        }
        Spacer(Modifier.height(18.dp))
        Text(
            if (purpose == "register") "Verify your email" else "Sign in with OTP",
            style = MaterialTheme.typography.headlineMedium,
        )
        Spacer(Modifier.height(6.dp))
        Text(
            "Enter the 6-digit code sent to $email. It expires in 5 minutes.",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Spacer(Modifier.height(20.dp))
        if (ui.info != null) {
            BannerMessage(ui.info ?: "")
            Spacer(Modifier.height(12.dp))
        }
        if (ui.error != null) {
            BannerMessage(ui.error ?: "", isError = true)
            Spacer(Modifier.height(12.dp))
        }
        AppTextField(
            value = otp,
            onValueChange = { value ->
                val digits = value.filter { it.isDigit() }.take(6)
                otp = digits
            },
            label = "6-digit code",
            keyboardType = KeyboardType.NumberPassword,
        )
        Spacer(Modifier.height(20.dp))
        PrimaryButton(
            text = "Verify and continue",
            onClick = { authVm.verifyOtp(email, otp) },
            loading = ui.loading,
            enabled = !ui.loading && otp.length == 6,
        )
        Spacer(Modifier.height(8.dp))
        TextButton(
            onClick = { authVm.resendOtp(email) },
            enabled = !ui.loading,
            modifier = Modifier.fillMaxWidth(),
        ) {
            Text("Resend code")
        }
        TextButton(
            onClick = { authVm.clearOtp(); onBack() },
            enabled = !ui.loading,
            modifier = Modifier.fillMaxWidth(),
        ) {
            Text("Use a different email or password")
        }
    }
}

@Composable
fun OnboardingScreen(authVm: AuthViewModel, user: UserDto) {
    val ui by authVm.ui.collectAsStateWithLifecycle()
    var step by remember { mutableStateOf(0) }
    var name by remember { mutableStateOf(user.name) }
    var mobile by remember { mutableStateOf(user.mobile_number.orEmpty()) }
    var budget by remember {
        mutableStateOf(if (user.monthly_budget > 0) formatMoneyPlain(user.monthly_budget) else "")
    }

    var bankChoice by remember { mutableStateOf("") }
    var customBank by remember { mutableStateOf("") }
    var holder by remember { mutableStateOf(user.name) }
    var accountNumber by remember { mutableStateOf("") }
    var confirmNumber by remember { mutableStateOf("") }
    var ifsc by remember { mutableStateOf("") }
    var accountType by remember { mutableStateOf("") }
    var branch by remember { mutableStateOf("") }
    var openingBalance by remember { mutableStateOf("0") }
    var nickname by remember { mutableStateOf("") }
    var localError by remember { mutableStateOf<String?>(null) }

    LaunchedEffect(Unit) { authVm.loadMeta() }
    val meta: MetaData? = ui.meta

    Column(
        modifier = Modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background)
            .verticalScroll(rememberScrollState())
            .systemBarsPadding()
            .imePadding()
            .padding(horizontal = 24.dp, vertical = 20.dp),
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Box(
                modifier = Modifier
                    .size(44.dp)
                    .clip(RoundedCornerShape(14.dp))
                    .background(Brush.linearGradient(listOf(Indigo, Teal))),
                contentAlignment = Alignment.Center,
            ) {
                Icon(Icons.Rounded.AccountBalanceWallet, contentDescription = null, tint = Color.White, modifier = Modifier.size(24.dp))
            }
            Spacer(Modifier.width(12.dp))
            Column {
                Text("Set up your account", style = MaterialTheme.typography.titleLarge)
                Text(
                    if (step == 0) "Step 1 of 2 · Your profile" else "Step 2 of 2 · Bank account (optional)",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
        Spacer(Modifier.height(18.dp))
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            Box(
                Modifier
                    .weight(1f)
                    .height(6.dp)
                    .clip(RoundedCornerShape(99.dp))
                    .background(MaterialTheme.colorScheme.primary),
            )
            Box(
                Modifier
                    .weight(1f)
                    .height(6.dp)
                    .clip(RoundedCornerShape(99.dp))
                    .background(if (step >= 1) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.surfaceVariant),
            )
        }
        Spacer(Modifier.height(22.dp))
        if (localError != null) {
            BannerMessage(localError ?: "", isError = true)
            Spacer(Modifier.height(12.dp))
        }
        if (ui.error != null) {
            BannerMessage(ui.error ?: "", isError = true)
            Spacer(Modifier.height(12.dp))
        }

        if (step == 0) {
            Text(
                "Tell us a little about you. You can change these details later in Settings.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            Spacer(Modifier.height(16.dp))
            AppTextField(value = name, onValueChange = { name = it }, label = "Full name")
            Spacer(Modifier.height(12.dp))
            AppTextField(value = mobile, onValueChange = { mobile = it }, label = "Mobile number (optional)", keyboardType = KeyboardType.Phone)
            Spacer(Modifier.height(12.dp))
            AppTextField(
                value = budget,
                onValueChange = { budget = it.filter { ch -> ch.isDigit() || ch == '.' } },
                label = "Monthly budget (optional)",
                keyboardType = KeyboardType.Decimal,
            )
            Spacer(Modifier.height(22.dp))
            PrimaryButton(
                text = "Continue",
                onClick = {
                    localError = if (name.trim().length < 2) "Enter your full name." else null
                    if (localError == null) {
                        authVm.submitOnboardingProfile(name, mobile, budget) { success ->
                            if (success) step = 1
                        }
                    }
                },
                loading = ui.loading,
                enabled = !ui.loading,
            )
        } else {
            Text(
                "Add your bank account to track balances, or skip and add one later from Settings. Full account numbers are never shown again after saving.",
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            Spacer(Modifier.height(16.dp))
            val bankNames = (meta?.banks?.map { it.name } ?: emptyList()) + "Other bank"
            SelectorField(
                label = "Bank name",
                options = bankNames,
                selected = bankChoice,
                onSelect = { bankChoice = it },
                placeholder = "Select your bank",
            )
            if (bankChoice == "Other bank") {
                Spacer(Modifier.height(10.dp))
                AppTextField(value = customBank, onValueChange = { customBank = it }, label = "Enter bank name")
            }
            Spacer(Modifier.height(10.dp))
            AppTextField(value = holder, onValueChange = { holder = it }, label = "Account holder name")
            Spacer(Modifier.height(10.dp))
            AppTextField(
                value = accountNumber,
                onValueChange = { accountNumber = it.filter { ch -> ch.isDigit() }.take(18) },
                label = "Account number",
                keyboardType = KeyboardType.NumberPassword,
            )
            Spacer(Modifier.height(10.dp))
            AppTextField(
                value = confirmNumber,
                onValueChange = { confirmNumber = it.filter { ch -> ch.isDigit() }.take(18) },
                label = "Confirm account number",
                keyboardType = KeyboardType.NumberPassword,
            )
            Spacer(Modifier.height(10.dp))
            AppTextField(
                value = ifsc,
                onValueChange = { ifsc = it.uppercase().filter { ch -> ch.isLetterOrDigit() }.take(11) },
                label = "IFSC code (e.g. HDFC0001234)",
            )
            Spacer(Modifier.height(10.dp))
            SelectorField(
                label = "Account type",
                options = meta?.account_types ?: listOf("Savings", "Current", "Salary", "Other"),
                selected = accountType,
                onSelect = { accountType = it },
                placeholder = "Select account type",
            )
            Spacer(Modifier.height(10.dp))
            AppTextField(value = branch, onValueChange = { branch = it }, label = "Branch name")
            Spacer(Modifier.height(10.dp))
            AppTextField(
                value = openingBalance,
                onValueChange = { openingBalance = it.filter { ch -> ch.isDigit() || ch == '.' } },
                label = "Opening balance",
                keyboardType = KeyboardType.Decimal,
            )
            Spacer(Modifier.height(10.dp))
            AppTextField(value = nickname, onValueChange = { nickname = it }, label = "Nickname (optional)")
            Spacer(Modifier.height(20.dp))
            PrimaryButton(
                text = "Add bank and finish",
                onClick = {
                    val bankName = if (bankChoice == "Other bank") customBank.trim() else bankChoice.trim()
                    localError = when {
                        bankName.length < 2 -> "Select or enter a valid bank name."
                        holder.trim().length < 2 -> "Enter the account holder name."
                        accountNumber.length !in 8..18 -> "Account number must be 8 to 18 digits."
                        accountNumber != confirmNumber -> "Account numbers do not match."
                        ifsc.length != 11 -> "Enter a valid 11-character IFSC code."
                        accountType.isBlank() -> "Select the account type."
                        branch.trim().length < 2 -> "Enter the branch name."
                        else -> null
                    }
                    if (localError == null) {
                        val fields = mapOf<String, Any?>(
                            "bank_name" to bankName,
                            "account_holder_name" to holder.trim(),
                            "account_number" to accountNumber,
                            "confirm_account_number" to confirmNumber,
                            "ifsc_code" to ifsc,
                            "account_type" to accountType,
                            "branch_name" to branch.trim(),
                            "opening_balance" to openingBalance.trim().ifBlank { "0" },
                            "nickname" to nickname.trim(),
                        )
                        authVm.submitOnboardingBank(fields) { }
                    }
                },
                loading = ui.loading,
                enabled = !ui.loading,
            )
            Spacer(Modifier.height(8.dp))
            SecondaryButton(
                text = "Skip for now",
                onClick = { authVm.skipOnboarding() },
                enabled = !ui.loading,
            )
        }
        Spacer(Modifier.height(24.dp))
    }
}
