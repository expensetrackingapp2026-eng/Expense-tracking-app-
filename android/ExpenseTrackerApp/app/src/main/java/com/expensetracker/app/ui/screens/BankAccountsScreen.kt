package com.expensetracker.app.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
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
import androidx.compose.material.icons.rounded.AccountBalance
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.ArrowBack
import androidx.compose.material.icons.rounded.DeleteOutline
import androidx.compose.material.icons.rounded.Edit
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.expensetracker.app.ExpenseApp
import com.expensetracker.app.data.BankAccountDto
import com.expensetracker.app.data.BankDetailData
import com.expensetracker.app.data.MetaData
import com.expensetracker.app.ui.AppCard
import com.expensetracker.app.ui.AppTextField
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.BankViewModel
import com.expensetracker.app.ui.BannerMessage
import com.expensetracker.app.ui.EmptyView
import com.expensetracker.app.ui.ErrorView
import com.expensetracker.app.ui.LoadingView
import com.expensetracker.app.ui.PrimaryButton
import com.expensetracker.app.ui.SelectorField
import com.expensetracker.app.ui.formatDate
import com.expensetracker.app.ui.formatMoney
import com.expensetracker.app.ui.formatMoneyPlain
import com.expensetracker.app.ui.theme.Emerald
import com.expensetracker.app.ui.theme.Indigo
import com.expensetracker.app.ui.theme.Teal

@Composable
fun BankAccountsScreen(app: ExpenseApp, onBack: () -> Unit) {
    val vm: BankViewModel = viewModel(factory = AppViewModelFactory(app))
    val ui by vm.ui.collectAsStateWithLifecycle()
    val snackbarHostState = remember { SnackbarHostState() }
    var showForm by remember { mutableStateOf(false) }
    var editing by remember { mutableStateOf<BankAccountDto?>(null) }
    var deleteTarget by remember { mutableStateOf<BankAccountDto?>(null) }

    LaunchedEffect(ui.message) {
        ui.message?.let {
            snackbarHostState.showSnackbar(it)
            vm.clearMessage()
        }
    }

    Box(Modifier.fillMaxSize()) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(horizontal = 16.dp, vertical = 10.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            item {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    IconButton(onClick = onBack) { Icon(Icons.Rounded.ArrowBack, contentDescription = "Back") }
                    Column(Modifier.weight(1f)) {
                        Text("Bank accounts", style = MaterialTheme.typography.titleLarge)
                        Text(
                            "Total active balance ${formatMoney(ui.data?.total_balance ?: 0.0)}",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    IconButton(onClick = { vm.load() }) { Icon(Icons.Rounded.Refresh, contentDescription = "Refresh bank accounts") }
                    IconButton(onClick = {
                        vm.clearError()
                        editing = null
                        showForm = true
                    }) { Icon(Icons.Rounded.Add, contentDescription = "Add bank account") }
                }
            }
            if (ui.error != null && ui.data != null) {
                item { BannerMessage(ui.error ?: "", isError = true) }
            }
            val data = ui.data
            when {
                ui.loading && data == null -> item { LoadingView("Loading bank accounts…", Modifier.height(320.dp)) }
                ui.error != null && data == null -> item { ErrorView(ui.error ?: "Could not load bank accounts.", onRetry = { vm.load() }, Modifier.height(320.dp)) }
                data != null && data.accounts.isEmpty() -> item {
                    AppCard(modifier = Modifier.fillMaxWidth()) {
                        EmptyView(
                            title = "No bank accounts yet",
                            subtitle = "Add an account to track balances. Only the last digits are shown after saving.",
                            icon = Icons.Rounded.AccountBalance,
                        )
                        Spacer(Modifier.height(8.dp))
                        PrimaryButton(
                            text = "Add your first bank account",
                            onClick = {
                                vm.clearError()
                                editing = null
                                showForm = true
                            },
                            icon = Icons.Rounded.Add,
                        )
                    }
                }
                data != null -> items(data.accounts, key = { it.id }) { account ->
                    BankAccountCard(
                        account = account,
                        busy = ui.saving,
                        onLedger = { vm.openDetail(account.id) },
                        onEdit = {
                            vm.clearError()
                            editing = account
                            showForm = true
                        },
                        onDefault = { vm.setDefaultBank(account.id) },
                        onToggle = { vm.toggleBank(account.id) },
                        onDelete = { deleteTarget = account },
                    )
                }
            }
            item { Spacer(Modifier.height(20.dp)) }
        }
        SnackbarHost(hostState = snackbarHostState, modifier = Modifier.align(Alignment.BottomCenter).padding(12.dp))
    }

    if (showForm) {
        BankFormDialog(
            editing = editing,
            meta = ui.meta,
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    showForm = false
                    vm.clearError()
                }
            },
            onSave = { fields ->
                vm.saveBank(editing?.id, fields) { success ->
                    if (success) {
                        showForm = false
                        vm.clearError()
                    }
                }
            },
        )
    }

    deleteTarget?.let { account ->
        AlertDialog(
            onDismissRequest = { if (!ui.saving) deleteTarget = null },
            title = { Text("Delete bank account?") },
            text = {
                Column {
                    Text("${account.display_name} · ${account.account_number_masked}")
                    Spacer(Modifier.height(6.dp))
                    Text(
                        if (account.has_linked_transactions) {
                            "This account has ${account.linked_transactions_count} linked transactions. It cannot be deleted while linked; deactivate it instead."
                        } else {
                            "This permanently removes the account and its opening balance."
                        },
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    if (ui.error != null) {
                        Spacer(Modifier.height(8.dp))
                        Text(ui.error ?: "", color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall)
                    }
                }
            },
            confirmButton = {
                Button(
                    onClick = { vm.deleteBank(account.id) { success -> if (success) deleteTarget = null } },
                    enabled = !ui.saving && !account.has_linked_transactions,
                    colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error),
                ) { Text(if (ui.saving) "Deleting…" else "Delete") }
            },
            dismissButton = {
                TextButton(onClick = { deleteTarget = null; vm.clearError() }, enabled = !ui.saving) { Text("Cancel") }
            },
        )
    }

    if (ui.detailLoading) {
        Dialog(onDismissRequest = {}) {
            Surface(shape = RoundedCornerShape(22.dp), color = MaterialTheme.colorScheme.surface) {
                Column(
                    modifier = Modifier.padding(28.dp),
                    horizontalAlignment = Alignment.CenterHorizontally,
                ) {
                    CircularProgressIndicator()
                    Spacer(Modifier.height(12.dp))
                    Text("Loading bank ledger…", style = MaterialTheme.typography.bodyMedium)
                }
            }
        }
    }

    ui.detail?.let { detail ->
        BankDetailDialog(detail = detail, onClose = { vm.closeDetail() })
    }
}

@Composable
private fun BankAccountCard(
    account: BankAccountDto,
    busy: Boolean,
    onLedger: () -> Unit,
    onEdit: () -> Unit,
    onDefault: () -> Unit,
    onToggle: () -> Unit,
    onDelete: () -> Unit,
) {
    AppCard(modifier = Modifier.fillMaxWidth(), contentPadding = 14.dp) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Box(
                modifier = Modifier
                    .size(46.dp)
                    .clip(CircleShape)
                    .background(Brush.linearGradient(listOf(Indigo, Teal))),
                contentAlignment = Alignment.Center,
            ) {
                Text(
                    account.bank_code.take(4),
                    style = MaterialTheme.typography.labelMedium,
                    color = Color.White,
                    fontWeight = FontWeight.Bold,
                )
            }
            Spacer(Modifier.width(12.dp))
            Column(Modifier.weight(1f)) {
                Text(account.display_name, style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                Text(
                    "${account.bank_name} · ${account.account_type}",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                )
                Text(
                    "${account.account_number_masked} · ${account.ifsc_code}",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            Column(horizontalAlignment = Alignment.End) {
                Text(formatMoney(account.current_balance), style = MaterialTheme.typography.titleMedium)
                Text(
                    when {
                        !account.is_active -> "Inactive"
                        account.is_default -> "Default"
                        else -> "Active"
                    },
                    style = MaterialTheme.typography.bodySmall,
                    color = when {
                        !account.is_active -> MaterialTheme.colorScheme.error
                        account.is_default -> Emerald
                        else -> MaterialTheme.colorScheme.onSurfaceVariant
                    },
                )
            }
        }
        if (account.nickname.isNotBlank()) {
            Spacer(Modifier.height(6.dp))
            Text(
                "${account.branch_name} · ${account.account_holder_name}",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        Spacer(Modifier.height(8.dp))
        Row(
            modifier = Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            TextButton(onClick = onLedger) { Text("Ledger") }
            TextButton(onClick = onEdit, enabled = !busy) { Text("Edit") }
            if (account.is_active && !account.is_default) {
                TextButton(onClick = onDefault, enabled = !busy) { Text("Set default") }
            }
            TextButton(onClick = onToggle, enabled = !busy) { Text(if (account.is_active) "Deactivate" else "Activate") }
            TextButton(onClick = onDelete, enabled = !busy) {
                Icon(Icons.Rounded.DeleteOutline, contentDescription = null, tint = MaterialTheme.colorScheme.error, modifier = Modifier.size(18.dp))
                Spacer(Modifier.width(4.dp))
                Text("Delete", color = MaterialTheme.colorScheme.error)
            }
        }
    }
}

@Composable
private fun BankFormDialog(
    editing: BankAccountDto?,
    meta: MetaData?,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (Map<String, Any?>) -> Unit,
) {
    val bankNames = (meta?.banks?.map { it.name } ?: emptyList()) + "Other bank"
    val knownBank = editing?.bank_name?.takeIf { it in bankNames }
    var bankChoice by remember { mutableStateOf(knownBank ?: if (editing == null) "" else "Other bank") }
    var customBank by remember { mutableStateOf(if (editing != null && knownBank == null) editing.bank_name else "") }
    var holder by remember { mutableStateOf(editing?.account_holder_name ?: "") }
    var accountNumber by remember { mutableStateOf("") }
    var confirmNumber by remember { mutableStateOf("") }
    var ifsc by remember { mutableStateOf(editing?.ifsc_code ?: "") }
    var accountType by remember { mutableStateOf(editing?.account_type ?: "") }
    var branch by remember { mutableStateOf(editing?.branch_name ?: "") }
    var openingBalance by remember {
        mutableStateOf(
            editing?.opening_balance?.let { if (it == it.toLong().toDouble()) it.toLong().toString() else it.toString() } ?: "0",
        )
    }
    var nickname by remember { mutableStateOf(editing?.nickname ?: "") }
    var isDefault by remember { mutableStateOf(editing?.is_default ?: false) }
    var localError by remember { mutableStateOf<String?>(null) }

    Dialog(
        onDismissRequest = onDismiss,
        properties = DialogProperties(usePlatformDefaultWidth = false),
    ) {
        Box(
            modifier = Modifier.fillMaxSize().imePadding().padding(14.dp),
            contentAlignment = Alignment.Center,
        ) {
            Surface(
                shape = RoundedCornerShape(26.dp),
                color = MaterialTheme.colorScheme.surface,
                modifier = Modifier.fillMaxWidth().heightIn(max = 740.dp),
            ) {
                Column(Modifier.padding(20.dp).verticalScroll(rememberScrollState())) {
                    Text(if (editing == null) "Add bank account" else "Edit bank account", style = MaterialTheme.typography.titleLarge)
                    Spacer(Modifier.height(6.dp))
                    Text(
                        if (editing == null) "The full account number is saved securely on the server and never returned to the app."
                        else "Saved number: ${editing.account_number_masked}. Leave the number fields blank to keep it.",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    Spacer(Modifier.height(14.dp))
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
                        label = if (editing == null) "Account number" else "New account number (optional)",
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
                        label = "IFSC code",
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
                        label = "Opening balance (₹)",
                        keyboardType = KeyboardType.Decimal,
                    )
                    Spacer(Modifier.height(10.dp))
                    AppTextField(value = nickname, onValueChange = { nickname = it }, label = "Nickname (optional)")
                    Spacer(Modifier.height(8.dp))
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text("Set as default account", style = MaterialTheme.typography.bodyMedium, modifier = Modifier.weight(1f))
                        Switch(checked = isDefault, onCheckedChange = { isDefault = it })
                    }
                    if (localError != null) {
                        Spacer(Modifier.height(10.dp))
                        BannerMessage(localError ?: "", isError = true)
                    }
                    if (error != null) {
                        Spacer(Modifier.height(10.dp))
                        BannerMessage(error, isError = true)
                    }
                    Spacer(Modifier.height(16.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        TextButton(onClick = onDismiss, enabled = !saving, modifier = Modifier.weight(1f)) { Text("Cancel") }
                        Button(
                            onClick = {
                                val bankName = if (bankChoice == "Other bank") customBank.trim() else bankChoice.trim()
                                val opening = openingBalance.toDoubleOrNull()
                                val numberChanged = accountNumber.isNotEmpty() || confirmNumber.isNotEmpty()
                                localError = when {
                                    bankName.length < 2 -> "Select or enter a valid bank name."
                                    holder.trim().length < 2 -> "Enter the account holder name."
                                    editing == null && accountNumber.length !in 8..18 -> "Account number must be 8 to 18 digits."
                                    editing != null && numberChanged && accountNumber.length !in 8..18 -> "New account number must be 8 to 18 digits."
                                    numberChanged && accountNumber != confirmNumber -> "Account numbers do not match."
                                    ifsc.length != 11 -> "Enter a valid 11-character IFSC code."
                                    accountType.isBlank() -> "Select the account type."
                                    branch.trim().length < 2 -> "Enter the branch name."
                                    opening == null || opening < 0.0 -> "Enter a valid opening balance."
                                    else -> null
                                }
                                if (localError == null && opening != null) {
                                    val fields = mapOf<String, Any?>(
                                        "bank_name" to bankName,
                                        "account_holder_name" to holder.trim(),
                                        "account_number" to accountNumber,
                                        "confirm_account_number" to confirmNumber,
                                        "ifsc_code" to ifsc,
                                        "account_type" to accountType,
                                        "branch_name" to branch.trim(),
                                        "opening_balance" to openingBalance.trim(),
                                        "nickname" to nickname.trim(),
                                        "is_default" to isDefault,
                                    )
                                    onSave(fields)
                                }
                            },
                            enabled = !saving,
                            modifier = Modifier.weight(1f),
                            shape = RoundedCornerShape(14.dp),
                        ) { Text(if (saving) "Saving…" else "Save account") }
                    }
                }
            }
        }
    }
}

@Composable
private fun BankDetailDialog(detail: BankDetailData, onClose: () -> Unit) {
    val account = detail.account
    Dialog(
        onDismissRequest = onClose,
        properties = DialogProperties(usePlatformDefaultWidth = false),
    ) {
        Box(Modifier.fillMaxSize().padding(16.dp), contentAlignment = Alignment.Center) {
            Surface(
                shape = RoundedCornerShape(26.dp),
                color = MaterialTheme.colorScheme.surface,
                modifier = Modifier.fillMaxWidth().heightIn(max = 680.dp),
            ) {
                Column(Modifier.padding(18.dp).verticalScroll(rememberScrollState())) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Column(Modifier.weight(1f)) {
                            Text(account.display_name, style = MaterialTheme.typography.titleLarge)
                            Text(
                                "${account.bank_name} · ${account.account_number_masked} · ${account.account_type}",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                        }
                        TextButton(onClick = onClose) { Text("Close") }
                    }
                    Spacer(Modifier.height(10.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        BankFact("Current balance", formatMoney(account.current_balance), Modifier.weight(1f))
                        BankFact("Opening balance", formatMoney(account.opening_balance), Modifier.weight(1f))
                    }
                    Spacer(Modifier.height(14.dp))
                    Text("Bank ledger", style = MaterialTheme.typography.titleMedium)
                    Spacer(Modifier.height(6.dp))
                    if (detail.transactions.isEmpty()) {
                        Text("No bank transactions recorded yet.", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    } else {
                        detail.transactions.forEach { txn ->
                            Row(
                                modifier = Modifier.fillMaxWidth().padding(vertical = 8.dp),
                                verticalAlignment = Alignment.CenterVertically,
                            ) {
                                Column(Modifier.weight(1f)) {
                                    Text(
                                        txn.description.ifBlank { "${txn.transaction_type} · ${txn.source_type}" },
                                        style = MaterialTheme.typography.bodyMedium,
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis,
                                    )
                                    Text(
                                        "${formatDate(txn.transaction_date)} · Balance ${formatMoney(txn.balance_after)}",
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    )
                                }
                                Text(formatMoney(txn.amount), style = MaterialTheme.typography.titleSmall)
                            }
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun BankFact(label: String, value: String, modifier: Modifier = Modifier) {
    Column(
        modifier = modifier
            .clip(RoundedCornerShape(14.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.65f))
            .padding(12.dp),
    ) {
        Text(label, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        Spacer(Modifier.height(4.dp))
        Text(value, style = MaterialTheme.typography.titleSmall)
    }
}
