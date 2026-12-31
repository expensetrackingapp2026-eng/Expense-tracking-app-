package com.expensetracker.app.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.DeleteOutline
import androidx.compose.material.icons.rounded.Edit
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.LockOpen
import androidx.compose.material.icons.rounded.Savings
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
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
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.expensetracker.app.ExpenseApp
import com.expensetracker.app.data.GoalDto
import com.expensetracker.app.data.IconOption
import com.expensetracker.app.data.SavingsData
import com.expensetracker.app.data.SavingsTxnDto
import com.expensetracker.app.security.BiometricAuth
import com.expensetracker.app.security.BiometricResult
import com.expensetracker.app.ui.AppCard
import com.expensetracker.app.ui.AppTextField
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.BannerMessage
import com.expensetracker.app.ui.DateSelectorField
import com.expensetracker.app.ui.EmptyView
import com.expensetracker.app.ui.ErrorView
import com.expensetracker.app.ui.FingerprintPhase
import com.expensetracker.app.ui.FingerprintVisual
import com.expensetracker.app.ui.GradientCard
import com.expensetracker.app.ui.LoadingView
import com.expensetracker.app.ui.PasswordConfirmDialog
import com.expensetracker.app.ui.PrimaryButton
import com.expensetracker.app.ui.ProgressBar
import com.expensetracker.app.ui.SecondaryButton
import com.expensetracker.app.ui.SectionHeader
import com.expensetracker.app.ui.SelectorField
import com.expensetracker.app.ui.SavingsViewModel
import com.expensetracker.app.ui.formatDate
import com.expensetracker.app.ui.formatMoney
import com.expensetracker.app.ui.todayIso
import com.expensetracker.app.ui.theme.Emerald
import com.expensetracker.app.ui.theme.Indigo
import com.expensetracker.app.ui.theme.IndigoDark
import com.expensetracker.app.ui.theme.Rose
import com.expensetracker.app.ui.theme.Teal
import kotlinx.coroutines.launch

@Composable
fun PiggyBankScreen(app: ExpenseApp) {
    val vm: SavingsViewModel = viewModel(factory = AppViewModelFactory(app))
    val ui by vm.ui.collectAsStateWithLifecycle()
    val session = app.container.session
    val security = app.container.security
    val piggyLockEnabled by session.piggyLockEnabled.collectAsStateWithLifecycle()
    val activity = LocalContext.current as FragmentActivity
    val scope = rememberCoroutineScope()
    val snackbarHostState = remember { SnackbarHostState() }
    val lifecycleOwner = LocalLifecycleOwner.current

    var passwordDialog by remember { mutableStateOf(false) }
    var phase by remember { mutableStateOf(FingerprintPhase.Idle) }
    var promptMessage by remember { mutableStateOf<String?>(null) }
    var promptActive by remember { mutableStateOf(false) }
    var availability by remember { mutableStateOf(BiometricAuth.availability(activity)) }
    var resumeTick by remember { mutableIntStateOf(0) }

    var goalDialog by remember { mutableStateOf<GoalDto?>(null) }
    var showNewGoal by remember { mutableStateOf(false) }
    var depositGoal by remember { mutableStateOf<GoalDto?>(null) }
    var withdrawGoal by remember { mutableStateOf<GoalDto?>(null) }
    var deleteGoalTarget by remember { mutableStateOf<GoalDto?>(null) }
    var showAutoSave by remember { mutableStateOf(false) }

    LaunchedEffect(ui.message) {
        ui.message?.let {
            snackbarHostState.showSnackbar(it)
            vm.clearMessage()
        }
    }

    DisposableEffect(lifecycleOwner) {
        val observer = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_RESUME) resumeTick++
        }
        lifecycleOwner.lifecycle.addObserver(observer)
        onDispose { lifecycleOwner.lifecycle.removeObserver(observer) }
    }

    fun promptBiometric() {
        if (promptActive || !ui.locked) return
        val fresh = BiometricAuth.availability(activity)
        availability = fresh
        if (!fresh.secureUnlockAvailable) {
            phase = FingerprintPhase.Idle
            promptMessage = "Fingerprint and device screen lock are not available. Use your account password to unlock the Piggy Bank."
            return
        }
        promptActive = true
        phase = FingerprintPhase.Scanning
        promptMessage = null
        scope.launch {
            val result = security.unlockPiggyBank(activity) { message ->
                phase = FingerprintPhase.Failure
                promptMessage = message
            }
            promptActive = false
            when (result) {
                is BiometricResult.Success -> {
                    phase = FingerprintPhase.Success
                    promptMessage = "Verified. Opening your Piggy Bank…"
                }
                is BiometricResult.Cancelled -> {
                    phase = FingerprintPhase.Idle
                    promptMessage = result.message ?: "Authentication cancelled. Tap retry to unlock the Piggy Bank."
                }
                is BiometricResult.Failed -> {
                    phase = FingerprintPhase.Failure
                    promptMessage = result.message
                }
                is BiometricResult.NotAvailable -> {
                    phase = FingerprintPhase.Idle
                    promptMessage = result.message
                }
                is BiometricResult.LockedOut -> {
                    phase = FingerprintPhase.Failure
                    promptMessage = result.message
                }
            }
        }
    }

    // Ask for authentication whenever a locked Piggy Bank is opened or the app returns.
    LaunchedEffect(ui.locked, resumeTick) {
        if (ui.locked) {
            availability = BiometricAuth.availability(activity)
            phase = FingerprintPhase.Idle
            promptMessage = null
            if (availability.secureUnlockAvailable) {
                promptBiometric()
            } else {
                promptMessage = "Fingerprint and device screen lock are not available. Use your account password to unlock the Piggy Bank."
            }
        }
    }

    fun runSensitive(title: String, subtitle: String, action: () -> Unit) {
        if (!session.confirmOpsEnabled.value) {
            action()
            return
        }
        scope.launch {
            val result = security.confirmSensitiveOperation(activity, title, subtitle)
            when (result) {
                is BiometricResult.Success -> action()
                is BiometricResult.Cancelled ->
                    snackbarHostState.showSnackbar(result.message ?: "Confirmation cancelled. Nothing was changed.")
                is BiometricResult.Failed -> snackbarHostState.showSnackbar(result.message)
                is BiometricResult.NotAvailable -> snackbarHostState.showSnackbar(result.message)
                is BiometricResult.LockedOut -> snackbarHostState.showSnackbar(result.message)
            }
        }
    }

    Box(Modifier.fillMaxSize()) {
        if (ui.locked) {
            Column(
                modifier = Modifier
                    .fillMaxSize()
                    .background(
                        Brush.verticalGradient(
                            listOf(
                                MaterialTheme.colorScheme.background,
                                MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.45f),
                            ),
                        ),
                    )
                    .verticalScroll(rememberScrollState())
                    .padding(horizontal = 26.dp, vertical = 22.dp),
                horizontalAlignment = Alignment.CenterHorizontally,
                verticalArrangement = Arrangement.Center,
            ) {
                Box(
                    modifier = Modifier
                        .size(54.dp)
                        .clip(CircleShape)
                        .background(MaterialTheme.colorScheme.secondary.copy(alpha = 0.16f)),
                    contentAlignment = Alignment.Center,
                ) {
                    Icon(Icons.Rounded.Lock, contentDescription = null, tint = Teal, modifier = Modifier.size(28.dp))
                }
                Spacer(Modifier.height(12.dp))
                Text("Private savings", style = MaterialTheme.typography.labelLarge, color = Teal)
                Spacer(Modifier.height(4.dp))
                Text("Piggy Bank is locked", style = MaterialTheme.typography.headlineMedium, textAlign = TextAlign.Center)
                Spacer(Modifier.height(6.dp))
                Text(
                    "Verify your identity to see savings goals, balances and history.",
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                )
                Spacer(Modifier.height(26.dp))
                FingerprintVisual(phase = phase, size = 154.dp)
                Spacer(Modifier.height(22.dp))
                Text(
                    text = promptMessage ?: when (phase) {
                        FingerprintPhase.Scanning -> "Waiting for your fingerprint…"
                        else -> "Use your fingerprint, device screen lock, or account password."
                    },
                    style = MaterialTheme.typography.bodyMedium,
                    color = if (phase == FingerprintPhase.Failure && promptMessage != null) MaterialTheme.colorScheme.error
                    else MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                    fontWeight = if (promptMessage != null) FontWeight.Medium else FontWeight.Normal,
                )
                Spacer(Modifier.height(24.dp))
                if (availability.secureUnlockAvailable) {
                    PrimaryButton(
                        text = if (promptMessage != null) "Retry fingerprint" else "Unlock Piggy Bank",
                        onClick = { promptBiometric() },
                        loading = promptActive,
                        enabled = !promptActive,
                        icon = Icons.Rounded.Fingerprint,
                    )
                    Spacer(Modifier.height(8.dp))
                }
                SecondaryButton(
                    text = "Use account password",
                    onClick = {
                        vm.clearPasswordError()
                        passwordDialog = true
                    },
                    enabled = !promptActive,
                    icon = Icons.Rounded.LockOpen,
                )
                if (promptMessage != null && !promptActive) {
                    TextButton(onClick = {
                        promptMessage = null
                        phase = FingerprintPhase.Idle
                    }) { Text("Cancel") }
                }
                Spacer(Modifier.height(18.dp))
                Text(
                    "Piggy Bank locks again automatically when you leave the screen or the app goes to background.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textAlign = TextAlign.Center,
                )
            }
        } else {
            when {
                ui.loading && ui.data == null -> LoadingView("Opening your Piggy Bank…")
                ui.error != null && ui.data == null -> ErrorView(ui.error ?: "Could not load the Piggy Bank.", onRetry = { vm.refresh() })
                ui.data != null -> PiggyContent(
                    data = ui.data!!,
                    saving = ui.saving,
                    error = ui.error,
                    lockedNow = piggyLockEnabled,
                    onLockNow = { session.lockPiggy() },
                    onAddGoal = {
                        vm.clearMessage()
                        showNewGoal = true
                    },
                    onEditGoal = {
                        vm.clearMessage()
                        goalDialog = it
                    },
                    onDeleteGoal = { deleteGoalTarget = it },
                    onDeposit = { depositGoal = it },
                    onWithdraw = { withdrawGoal = it },
                    onAutoSave = { showAutoSave = true },
                    onRefresh = { vm.refresh() },
                )
                else -> LoadingView("Opening your Piggy Bank…")
            }
        }
        SnackbarHost(
            hostState = snackbarHostState,
            modifier = Modifier.align(Alignment.BottomCenter).padding(12.dp),
        )
    }

    if (passwordDialog) {
        PasswordConfirmDialog(
            title = "Unlock Piggy Bank",
            subtitle = "Enter your account password. The server verifies it and it is never stored on this device.",
            loading = ui.passwordVerifying,
            error = ui.passwordError,
            onDismiss = {
                if (!ui.passwordVerifying) {
                    passwordDialog = false
                    vm.clearPasswordError()
                }
            },
            onConfirm = { password ->
                vm.unlockWithPassword(password) { success ->
                    if (success) {
                        passwordDialog = false
                        promptMessage = null
                        phase = FingerprintPhase.Idle
                    }
                }
            },
        )
    }

    if (showNewGoal) {
        GoalDialog(
            editing = null,
            data = ui.data,
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    showNewGoal = false
                    vm.clearError()
                }
            },
            onSave = { fields ->
                vm.createGoal(fields) { success ->
                    if (success) {
                        showNewGoal = false
                        vm.clearError()
                    }
                }
            },
        )
    }

    goalDialog?.let { goal ->
        GoalDialog(
            editing = goal,
            data = ui.data,
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    goalDialog = null
                    vm.clearError()
                }
            },
            onSave = { fields ->
                vm.updateGoal(goal.id, fields) { success ->
                    if (success) {
                        goalDialog = null
                        vm.clearError()
                    }
                }
            },
        )
    }

    depositGoal?.let { goal ->
        MoneyDialog(
            title = "Add money to ${goal.goal_name}",
            confirmText = "Deposit",
            helper = "Available balance: ${formatMoney(ui.data?.available_balance ?: 0.0)} · Remaining to target: ${formatMoney(goal.remaining)}",
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    depositGoal = null
                    vm.clearError()
                }
            },
            onConfirm = { amount, note ->
                runSensitive("Confirm deposit", "Deposit ${formatMoney(amount.toDoubleOrNull() ?: 0.0)} into ${goal.goal_name}") {
                    vm.deposit(goal.id, amount, note) { success ->
                        if (success) {
                            depositGoal = null
                            vm.clearError()
                        }
                    }
                }
            },
        )
    }

    withdrawGoal?.let { goal ->
        MoneyDialog(
            title = "Withdraw from ${goal.goal_name}",
            confirmText = "Withdraw",
            helper = "Saved in this goal: ${formatMoney(goal.saved_amount)} · Withdrawals are unlocked because this goal is completed.",
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    withdrawGoal = null
                    vm.clearError()
                }
            },
            onConfirm = { amount, note ->
                runSensitive("Confirm withdrawal", "Withdraw ${formatMoney(amount.toDoubleOrNull() ?: 0.0)} from ${goal.goal_name}") {
                    vm.withdraw(goal.id, amount, note) { success ->
                        if (success) {
                            withdrawGoal = null
                            vm.clearError()
                        }
                    }
                }
            },
        )
    }

    deleteGoalTarget?.let { goal ->
        AlertDialog(
            onDismissRequest = { if (!ui.saving) deleteGoalTarget = null },
            title = { Text("Delete savings goal?") },
            text = { Text("${goal.goal_name} will be permanently deleted. This is only possible when no money is saved in it.") },
            confirmButton = {
                Button(
                    onClick = {
                        runSensitive("Confirm goal deletion", "Delete ${goal.goal_name}") {
                            vm.deleteGoal(goal.id) { success -> if (success) deleteGoalTarget = null }
                        }
                    },
                    enabled = !ui.saving,
                    colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error),
                ) { Text(if (ui.saving) "Deleting…" else "Delete") }
            },
            dismissButton = {
                TextButton(onClick = { deleteGoalTarget = null }, enabled = !ui.saving) { Text("Cancel") }
            },
        )
    }

    if (showAutoSave) {
        AutoSaveDialog(
            data = ui.data,
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    showAutoSave = false
                    vm.clearError()
                }
            },
            onSave = { enabled, amount, frequency ->
                vm.saveAutoSave(enabled, amount, frequency) { success ->
                    if (success) {
                        showAutoSave = false
                        vm.clearError()
                    }
                }
            },
        )
    }
}

@Composable
private fun PiggyContent(
    data: SavingsData,
    saving: Boolean,
    error: String?,
    lockedNow: Boolean,
    onLockNow: () -> Unit,
    onAddGoal: () -> Unit,
    onEditGoal: (GoalDto) -> Unit,
    onDeleteGoal: (GoalDto) -> Unit,
    onDeposit: (GoalDto) -> Unit,
    onWithdraw: (GoalDto) -> Unit,
    onAutoSave: () -> Unit,
    onRefresh: () -> Unit,
) {
    LazyColumn(
        modifier = Modifier.fillMaxSize(),
        contentPadding = PaddingValues(horizontal = 16.dp, vertical = 14.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        item {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Box(
                    modifier = Modifier
                        .size(44.dp)
                        .clip(RoundedCornerShape(14.dp))
                        .background(Brush.linearGradient(listOf(Teal, Indigo))),
                    contentAlignment = Alignment.Center,
                ) {
                    Icon(Icons.Rounded.Savings, contentDescription = null, tint = Color.White)
                }
                Spacer(Modifier.width(12.dp))
                Column(Modifier.weight(1f)) {
                    Text("Piggy Bank", style = MaterialTheme.typography.headlineMedium)
                    Text("Locked savings goals, shared with your website account", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                if (lockedNow) {
                    IconButton(onClick = onLockNow) {
                        Icon(Icons.Rounded.Lock, contentDescription = "Lock Piggy Bank now", tint = Teal)
                    }
                }
                IconButton(onClick = onRefresh) {
                    Icon(Icons.Rounded.LockOpen, contentDescription = "Refresh Piggy Bank", tint = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
        if (error != null) {
            item { BannerMessage(error, isError = true) }
        }
        item {
            GradientCard(modifier = Modifier.fillMaxWidth(), colors = listOf(Teal, Indigo, IndigoDark)) {
                Text("Total saved", style = MaterialTheme.typography.labelLarge, color = Color.White.copy(alpha = 0.85f))
                Spacer(Modifier.height(4.dp))
                Text(formatMoney(data.summary.total_saved), style = MaterialTheme.typography.headlineLarge, color = Color.White)
                Spacer(Modifier.height(12.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                    SummaryTile("Locked", formatMoney(data.summary.locked), Modifier.weight(1f))
                    SummaryTile("Free to move", formatMoney(data.summary.free_to_move), Modifier.weight(1f))
                }
                Spacer(Modifier.height(10.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                    SummaryTile("Available balance", formatMoney(data.available_balance), Modifier.weight(1f))
                    SummaryTile("Goals", "${data.summary.active} active · ${data.summary.completed} done", Modifier.weight(1f))
                }
                Spacer(Modifier.height(14.dp))
                Row {
                    Text("Progress toward targets", style = MaterialTheme.typography.bodySmall, color = Color.White.copy(alpha = 0.85f), modifier = Modifier.weight(1f))
                    Text("${data.summary.progress}%", style = MaterialTheme.typography.titleSmall, color = Color.White)
                }
                Spacer(Modifier.height(6.dp))
                ProgressBar(
                    progress = (data.summary.progress / 100.0).toFloat(),
                    color = Color.White,
                    trackColor = Color.White.copy(alpha = 0.25f),
                )
            }
        }
        item {
            AppCard(modifier = Modifier.fillMaxWidth(), onClick = onAutoSave) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text("Auto-save preference", style = MaterialTheme.typography.titleMedium)
                        Text(
                            if (data.settings.auto_save_enabled) {
                                "${formatMoney(data.settings.auto_save_amount)} · ${data.settings.auto_save_frequency}"
                            } else {
                                "Off · tap to set a reminder preference"
                            },
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    Icon(Icons.Rounded.Edit, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
        item {
            SectionHeader(
                title = "Savings goals",
                actionLabel = "Add goal",
                onAction = onAddGoal,
            )
        }
        if (data.goals.isEmpty()) {
            item {
                AppCard(modifier = Modifier.fillMaxWidth()) {
                    EmptyView(
                        title = "No savings goals yet",
                        subtitle = "Create a goal, add money whenever you can, and withdraw once the goal is complete.",
                        icon = Icons.Rounded.Savings,
                        modifier = Modifier.padding(4.dp),
                    )
                }
            }
        } else {
            items(data.goals, key = { "goal-${it.id}" }) { goal ->
                GoalCard(
                    goal = goal,
                    saving = saving,
                    onEdit = { onEditGoal(goal) },
                    onDelete = { onDeleteGoal(goal) },
                    onDeposit = { onDeposit(goal) },
                    onWithdraw = { onWithdraw(goal) },
                )
            }
        }
        item {
            SectionHeader(title = "Savings history")
        }
        if (data.transactions.isEmpty()) {
            item {
                AppCard(modifier = Modifier.fillMaxWidth()) {
                    Text(
                        "No deposits or withdrawals yet.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            }
        } else {
            items(data.transactions, key = { "txn-${it.id}" }) { txn ->
                SavingsTxnRow(txn)
            }
        }
        item { Spacer(Modifier.height(18.dp)) }
    }
}

@Composable
private fun SummaryTile(label: String, value: String, modifier: Modifier = Modifier) {
    Column(
        modifier = modifier
            .clip(RoundedCornerShape(14.dp))
            .background(Color.White.copy(alpha = 0.14f))
            .padding(10.dp),
    ) {
        Text(value, style = MaterialTheme.typography.titleSmall, color = Color.White, maxLines = 1, overflow = TextOverflow.Ellipsis)
        Text(label, style = MaterialTheme.typography.bodySmall, color = Color.White.copy(alpha = 0.8f), maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
}

@Composable
private fun GoalCard(
    goal: GoalDto,
    saving: Boolean,
    onEdit: () -> Unit,
    onDelete: () -> Unit,
    onDeposit: () -> Unit,
    onWithdraw: () -> Unit,
) {
    val completed = goal.status == "completed"
    AppCard(modifier = Modifier.fillMaxWidth(), contentPadding = 16.dp) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Box(
                modifier = Modifier
                    .size(46.dp)
                    .clip(CircleShape)
                    .background(MaterialTheme.colorScheme.secondaryContainer),
                contentAlignment = Alignment.Center,
            ) {
                Text(goal.icon_emoji.ifBlank { "🐷" }, style = MaterialTheme.typography.titleLarge)
            }
            Spacer(Modifier.width(12.dp))
            Column(Modifier.weight(1f)) {
                Text(goal.goal_name, style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                Text(
                    "${goal.category} · ${if (completed) "Completed" else "Active"}",
                    style = MaterialTheme.typography.bodySmall,
                    color = if (completed) Emerald else Teal,
                    fontWeight = FontWeight.Medium,
                )
            }
            IconButton(onClick = onEdit, enabled = !saving, modifier = Modifier.size(36.dp)) {
                Icon(Icons.Rounded.Edit, contentDescription = "Edit goal", modifier = Modifier.size(18.dp))
            }
            if (goal.saved_amount <= 0.0) {
                IconButton(onClick = onDelete, enabled = !saving, modifier = Modifier.size(36.dp)) {
                    Icon(Icons.Rounded.DeleteOutline, contentDescription = "Delete goal", tint = MaterialTheme.colorScheme.error, modifier = Modifier.size(18.dp))
                }
            }
        }
        if (goal.description.isNotBlank()) {
            Spacer(Modifier.height(8.dp))
            Text(goal.description, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 3, overflow = TextOverflow.Ellipsis)
        }
        Spacer(Modifier.height(12.dp))
        Row(verticalAlignment = Alignment.Bottom) {
            Column(Modifier.weight(1f)) {
                Text(formatMoney(goal.saved_amount), style = MaterialTheme.typography.titleLarge)
                Text("of ${formatMoney(goal.target_amount)}", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            Text("${goal.percent}%", style = MaterialTheme.typography.titleMedium, color = if (completed) Emerald else Teal)
        }
        Spacer(Modifier.height(8.dp))
        ProgressBar(progress = (goal.percent / 100.0).toFloat(), color = if (completed) Emerald else Teal)
        Spacer(Modifier.height(8.dp))
        Row {
            Text(
                if (completed) "Completed ${formatDate(goal.completed_at)}" else "Remaining ${formatMoney(goal.remaining)}",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.weight(1f),
            )
            Text(
                "Target ${formatDate(goal.target_date)}",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        Spacer(Modifier.height(10.dp))
        if (completed) {
            OutlinedButton(
                onClick = onWithdraw,
                enabled = !saving,
                modifier = Modifier.fillMaxWidth(),
                shape = RoundedCornerShape(14.dp),
            ) {
                Text("Withdraw")
            }
        } else {
            Button(
                onClick = onDeposit,
                enabled = !saving,
                modifier = Modifier.fillMaxWidth(),
                shape = RoundedCornerShape(14.dp),
            ) {
                Icon(Icons.Rounded.Add, contentDescription = null, modifier = Modifier.size(18.dp))
                Spacer(Modifier.width(6.dp))
                Text("Add money")
            }
            Spacer(Modifier.height(4.dp))
            Text(
                "Withdrawals unlock when this goal reaches its target.",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                textAlign = TextAlign.Center,
                modifier = Modifier.fillMaxWidth(),
            )
        }
    }
}

@Composable
private fun SavingsTxnRow(txn: SavingsTxnDto) {
    val deposit = txn.transaction_type == "deposit"
    val color = if (deposit) Emerald else Rose
    AppCard(modifier = Modifier.fillMaxWidth(), contentPadding = 12.dp) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Box(
                modifier = Modifier
                    .size(40.dp)
                    .clip(CircleShape)
                    .background(color.copy(alpha = 0.14f)),
                contentAlignment = Alignment.Center,
            ) {
                Text(txn.icon_emoji.ifBlank { "🐷" }, style = MaterialTheme.typography.titleMedium)
            }
            Spacer(Modifier.width(10.dp))
            Column(Modifier.weight(1f)) {
                Text(
                    "${if (deposit) "Deposit" else "Withdrawal"} · ${txn.goal_name}",
                    style = MaterialTheme.typography.titleSmall,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                )
                Text(
                    "${formatDate(txn.transaction_date)} · Balance ${formatMoney(txn.balance_after)}",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                )
                if (txn.description.isNotBlank()) {
                    Text(txn.description, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 2)
                }
            }
            Text(
                (if (deposit) "+" else "-") + formatMoney(txn.amount),
                style = MaterialTheme.typography.titleSmall,
                color = color,
            )
        }
    }
}

@Composable
private fun GoalDialog(
    editing: GoalDto?,
    data: SavingsData?,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (Map<String, Any?>) -> Unit,
) {
    var name by remember { mutableStateOf(editing?.goal_name ?: "") }
    var description by remember { mutableStateOf(editing?.description ?: "") }
    var target by remember {
        mutableStateOf(
            editing?.target_amount?.let { if (it == it.toLong().toDouble()) it.toLong().toString() else it.toString() } ?: "",
        )
    }
    val categories = data?.meta?.categories?.ifEmpty { null }
        ?: listOf("Emergency", "Travel", "Education", "Home", "Gadget", "Other")
    var category by remember { mutableStateOf(editing?.category ?: "") }
    var targetDate by remember {
        mutableStateOf(editing?.target_date?.take(10) ?: java.time.LocalDate.now().plusMonths(1).toString())
    }
    val icons: List<IconOption> = data?.meta?.icons?.ifEmpty { null }
        ?: listOf(
            IconOption("piggy", "🐷"), IconOption("home", "🏠"), IconOption("car", "🚗"),
            IconOption("travel", "✈️"), IconOption("education", "🎓"), IconOption("gift", "🎁"),
        )
    val iconLabels = icons.map { "${it.emoji} ${it.key.replaceFirstChar { ch -> ch.uppercase() }}" }
    var iconLabel by remember {
        mutableStateOf(
            icons.firstOrNull { it.key == editing?.icon }?.let { "${it.emoji} ${it.key.replaceFirstChar { ch -> ch.uppercase() }}" }
                ?: iconLabels.first(),
        )
    }
    var localError by remember { mutableStateOf<String?>(null) }

    Dialog(
        onDismissRequest = onDismiss,
        properties = DialogProperties(usePlatformDefaultWidth = false),
    ) {
        Box(
            modifier = Modifier.fillMaxSize().imePadding().padding(14.dp),
            contentAlignment = Alignment.Center,
        ) {
            Surface(shape = RoundedCornerShape(26.dp), color = MaterialTheme.colorScheme.surface, modifier = Modifier.fillMaxWidth().heightIn(max = 720.dp)) {
                Column(Modifier.padding(20.dp).verticalScroll(rememberScrollState())) {
                    Text(if (editing == null) "New savings goal" else "Edit savings goal", style = MaterialTheme.typography.titleLarge)
                    Spacer(Modifier.height(14.dp))
                    AppTextField(value = name, onValueChange = { name = it }, label = "Goal name")
                    Spacer(Modifier.height(10.dp))
                    AppTextField(value = description, onValueChange = { description = it }, label = "Description (optional)", singleLine = false)
                    Spacer(Modifier.height(10.dp))
                    AppTextField(
                        value = target,
                        onValueChange = { target = it.filter { ch -> ch.isDigit() || ch == '.' } },
                        label = "Target amount (₹)",
                        keyboardType = KeyboardType.Decimal,
                    )
                    Spacer(Modifier.height(10.dp))
                    DateSelectorField(label = "Target date", value = targetDate, onSelect = { targetDate = it })
                    Spacer(Modifier.height(10.dp))
                    SelectorField(label = "Category", options = categories, selected = category, onSelect = { category = it }, placeholder = "Select category")
                    Spacer(Modifier.height(10.dp))
                    SelectorField(label = "Icon", options = iconLabels, selected = iconLabel, onSelect = { iconLabel = it })
                    if (localError != null) {
                        Spacer(Modifier.height(10.dp))
                        BannerMessage(localError ?: "", isError = true)
                    }
                    if (error != null) {
                        Spacer(Modifier.height(10.dp))
                        BannerMessage(error, isError = true)
                    }
                    Spacer(Modifier.height(18.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        TextButton(onClick = onDismiss, enabled = !saving, modifier = Modifier.weight(1f)) { Text("Cancel") }
                        Button(
                            onClick = {
                                val value = target.toDoubleOrNull()
                                localError = when {
                                    name.trim().length < 2 -> "Goal name must be at least 2 characters."
                                    value == null || value < 1.0 -> "Enter a target amount of at least ₹1."
                                    category.isBlank() -> "Choose a category."
                                    targetDate.isBlank() -> "Choose a target date."
                                    else -> null
                                }
                                if (localError == null) {
                                    val iconKey = icons.firstOrNull {
                                        "${it.emoji} ${it.key.replaceFirstChar { ch -> ch.uppercase() }}" == iconLabel
                                    }?.key ?: "piggy"
                                    onSave(
                                        mapOf(
                                            "goal_name" to name.trim(),
                                            "description" to description.trim(),
                                            "target_amount" to target.trim(),
                                            "category" to category,
                                            "icon" to iconKey,
                                            "target_date" to targetDate,
                                        ),
                                    )
                                }
                            },
                            enabled = !saving,
                            modifier = Modifier.weight(1f),
                            shape = RoundedCornerShape(14.dp),
                        ) { Text(if (saving) "Saving…" else "Save goal") }
                    }
                }
            }
        }
    }
}

@Composable
private fun MoneyDialog(
    title: String,
    confirmText: String,
    helper: String,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onConfirm: (String, String) -> Unit,
) {
    var amount by remember { mutableStateOf("") }
    var note by remember { mutableStateOf("") }
    var localError by remember { mutableStateOf<String?>(null) }

    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        title = { Text(title) },
        text = {
            Column {
                Text(helper, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                Spacer(Modifier.height(10.dp))
                AppTextField(
                    value = amount,
                    onValueChange = { amount = it.filter { ch -> ch.isDigit() || ch == '.' } },
                    label = "Amount (₹)",
                    keyboardType = KeyboardType.Decimal,
                )
                Spacer(Modifier.height(10.dp))
                AppTextField(value = note, onValueChange = { note = it }, label = "Note (optional)")
                if (localError != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(localError ?: "", isError = true)
                }
                if (error != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(error, isError = true)
                }
            }
        },
        confirmButton = {
            Button(
                onClick = {
                    val value = amount.toDoubleOrNull()
                    localError = if (value == null || value < 1.0) "Enter an amount of at least ₹1." else null
                    if (localError == null) onConfirm(amount.trim(), note.trim())
                },
                enabled = !saving,
                shape = RoundedCornerShape(12.dp),
            ) { Text(if (saving) "Working…" else confirmText) }
        },
        dismissButton = {
            TextButton(onClick = onDismiss, enabled = !saving) { Text("Cancel") }
        },
    )
}

@Composable
private fun AutoSaveDialog(
    data: SavingsData?,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (Boolean, String, String) -> Unit,
) {
    var enabled by remember { mutableStateOf(data?.settings?.auto_save_enabled ?: false) }
    var amount by remember {
        mutableStateOf(
            data?.settings?.auto_save_amount?.let { if (it > 0) (if (it == it.toLong().toDouble()) it.toLong().toString() else it.toString()) else "" } ?: "",
        )
    }
    val frequencies = data?.meta?.frequencies?.ifEmpty { null } ?: listOf("daily", "weekly", "monthly", "custom")
    var frequency by remember { mutableStateOf(data?.settings?.auto_save_frequency ?: "monthly") }
    var localError by remember { mutableStateOf<String?>(null) }

    AlertDialog(
        onDismissRequest = { if (!saving) onDismiss() },
        title = { Text("Auto-save preference") },
        text = {
            Column {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text("Enable auto-save preference", style = MaterialTheme.typography.bodyMedium, modifier = Modifier.weight(1f))
                    Switch(checked = enabled, onCheckedChange = { enabled = it })
                }
                Spacer(Modifier.height(8.dp))
                AppTextField(
                    value = amount,
                    onValueChange = { amount = it.filter { ch -> ch.isDigit() || ch == '.' } },
                    label = "Auto-save amount (₹)",
                    keyboardType = KeyboardType.Decimal,
                )
                Spacer(Modifier.height(10.dp))
                SelectorField(label = "Frequency", options = frequencies, selected = frequency, onSelect = { frequency = it })
                if (localError != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(localError ?: "", isError = true)
                }
                if (error != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(error, isError = true)
                }
            }
        },
        confirmButton = {
            Button(
                onClick = {
                    val value = amount.toDoubleOrNull()
                    localError = if (enabled && (value == null || value <= 0.0)) "Enter an auto-save amount greater than zero." else null
                    if (localError == null) onSave(enabled, amount.trim(), frequency)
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
