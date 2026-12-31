package com.expensetracker.app.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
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
import androidx.compose.material.icons.rounded.DeleteOutline
import androidx.compose.material.icons.rounded.Edit
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material.icons.rounded.TrendingDown
import androidx.compose.material.icons.rounded.TrendingUp
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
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
import com.expensetracker.app.data.TransactionDto
import com.expensetracker.app.ui.AppCard
import com.expensetracker.app.ui.AppTextField
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.BannerMessage
import com.expensetracker.app.ui.ChoiceChip
import com.expensetracker.app.ui.DateSelectorField
import com.expensetracker.app.ui.EmptyView
import com.expensetracker.app.ui.ErrorView
import com.expensetracker.app.ui.LoadingView
import com.expensetracker.app.ui.SelectorField
import com.expensetracker.app.ui.TransactionsViewModel
import com.expensetracker.app.ui.currentMonth
import com.expensetracker.app.ui.formatDate
import com.expensetracker.app.ui.formatMoney
import com.expensetracker.app.ui.monthLabel
import com.expensetracker.app.ui.shiftMonth
import com.expensetracker.app.ui.theme.Emerald
import com.expensetracker.app.ui.theme.Rose
import com.expensetracker.app.ui.theme.Teal

private fun bankLabel(account: BankAccountDto): String {
    val name = account.nickname.ifBlank { account.bank_name }
    return "$name · ${account.account_number_masked}"
}

@Composable
fun TransactionsScreen(app: ExpenseApp) {
    val vm: TransactionsViewModel = viewModel(factory = AppViewModelFactory(app))
    val ui by vm.ui.collectAsStateWithLifecycle()
    val snackbarHostState = remember { SnackbarHostState() }
    var showDialog by remember { mutableStateOf(false) }
    var editing by remember { mutableStateOf<TransactionDto?>(null) }
    var deleteTarget by remember { mutableStateOf<TransactionDto?>(null) }

    LaunchedEffect(ui.message) {
        ui.message?.let {
            snackbarHostState.showSnackbar(it)
            vm.clearMessage()
        }
    }

    Box(Modifier.fillMaxSize()) {
        Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(horizontal = 16.dp, vertical = 14.dp),
        ) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) {
                    Text("Ledger", style = MaterialTheme.typography.headlineMedium)
                    Text(
                        "Expenses and income, shared with your website account",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
                IconButton(onClick = { vm.refresh() }) {
                    Icon(Icons.Rounded.Refresh, contentDescription = "Refresh transactions")
                }
            }
            Spacer(Modifier.height(10.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                ChoiceChip(
                    text = "Expenses",
                    selected = ui.type == "expense",
                    onClick = { vm.setType("expense") },
                )
                ChoiceChip(
                    text = "Income",
                    selected = ui.type == "income",
                    onClick = { vm.setType("income") },
                )
            }
            Spacer(Modifier.height(10.dp))
            Row(
                modifier = Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()),
                horizontalArrangement = Arrangement.spacedBy(8.dp),
            ) {
                ChoiceChip(text = "All months", selected = ui.month.isBlank(), onClick = { vm.selectMonth("") })
                (0..7).forEach { offset ->
                    val ym = shiftMonth(currentMonth(), -offset.toLong())
                    ChoiceChip(
                        text = monthLabel(ym),
                        selected = ui.month == ym,
                        onClick = { vm.selectMonth(ym) },
                    )
                }
            }
            Spacer(Modifier.height(10.dp))
            OutlinedTextField(
                value = ui.query,
                onValueChange = { vm.setQuery(it) },
                placeholder = { Text("Search title or description") },
                modifier = Modifier.fillMaxWidth(),
                singleLine = true,
                shape = RoundedCornerShape(14.dp),
                trailingIcon = {
                    IconButton(onClick = { vm.search() }) {
                        Icon(Icons.Rounded.Search, contentDescription = "Search")
                    }
                },
            )
            if (ui.categories.isNotEmpty()) {
                Spacer(Modifier.height(8.dp))
                Row(
                    modifier = Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()),
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                ) {
                    ChoiceChip(text = "All categories", selected = ui.category.isBlank(), onClick = { vm.selectCategory("") })
                    ui.categories.forEach { category ->
                        ChoiceChip(
                            text = category,
                            selected = ui.category == category,
                            onClick = { vm.selectCategory(category) },
                        )
                    }
                }
            }
            Spacer(Modifier.height(8.dp))
            val data = ui.data
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(
                    "Total ${formatMoney(data?.total ?: 0.0)} · ${data?.total_count ?: 0} items",
                    style = MaterialTheme.typography.labelLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.weight(1f),
                )
                if (ui.fromCache) {
                    Text("Offline cache", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.tertiary)
                }
            }
            if (ui.error != null && data != null) {
                Spacer(Modifier.height(8.dp))
                BannerMessage(ui.error ?: "", isError = true)
            }
            Spacer(Modifier.height(8.dp))
            Box(Modifier.weight(1f).fillMaxWidth()) {
                when {
                    ui.loading && data == null -> LoadingView("Loading transactions…")
                    ui.error != null && data == null -> ErrorView(ui.error ?: "Could not load transactions.", onRetry = { vm.refresh() })
                    data == null || data.items.isEmpty() -> EmptyView(
                        title = if (ui.type == "income") "No income found" else "No expenses found",
                        subtitle = "Try another month or filter, or add a new entry.",
                        icon = if (ui.type == "income") Icons.Rounded.TrendingUp else Icons.Rounded.TrendingDown,
                    )
                    else -> LazyColumn(
                        modifier = Modifier.fillMaxSize(),
                        verticalArrangement = Arrangement.spacedBy(10.dp),
                        contentPadding = androidx.compose.foundation.layout.PaddingValues(bottom = 96.dp),
                    ) {
                        items(data.items, key = { it.id }) { txn ->
                            TransactionRow(
                                txn = txn,
                                onEdit = {
                                    vm.clearError()
                                    editing = txn
                                    showDialog = true
                                },
                                onDelete = { deleteTarget = txn },
                            )
                        }
                    }
                }
            }
        }

        FloatingActionButton(
            onClick = {
                vm.clearError()
                editing = null
                showDialog = true
            },
            containerColor = MaterialTheme.colorScheme.primary,
            contentColor = MaterialTheme.colorScheme.onPrimary,
            modifier = Modifier.align(Alignment.BottomEnd).padding(18.dp),
        ) {
            Icon(Icons.Rounded.Add, contentDescription = "Add transaction")
        }
        SnackbarHost(
            hostState = snackbarHostState,
            modifier = Modifier.align(Alignment.BottomCenter).padding(12.dp),
        )
    }

    if (showDialog) {
        TransactionDialog(
            type = ui.type,
            editing = editing,
            categories = ui.categories,
            banks = ui.banks,
            saving = ui.saving,
            error = ui.error,
            onDismiss = {
                if (!ui.saving) {
                    showDialog = false
                    vm.clearError()
                }
            },
            onSave = { title, amount, category, date, description, bankId ->
                vm.saveTransaction(editing?.id, title, amount, category, date, description, bankId) { success ->
                    if (success) {
                        showDialog = false
                        vm.clearError()
                    }
                }
            },
        )
    }

    deleteTarget?.let { target ->
        AlertDialog(
            onDismissRequest = { if (!ui.saving) deleteTarget = null },
            title = { Text("Delete ${target.type}?") },
            text = {
                Column {
                    Text("${target.title} · ${formatMoney(target.amount)} will be permanently deleted.")
                    if (target.bank_account_id != null) {
                        Spacer(Modifier.height(6.dp))
                        Text(
                            "The linked bank balance will be adjusted.",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    if (ui.error != null) {
                        Spacer(Modifier.height(8.dp))
                        Text(ui.error ?: "", color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall)
                    }
                }
            },
            confirmButton = {
                Button(
                    onClick = {
                        vm.deleteTransaction(target.id) { success -> if (success) deleteTarget = null }
                    },
                    enabled = !ui.saving,
                    colors = ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error),
                ) { Text(if (ui.saving) "Deleting…" else "Delete") }
            },
            dismissButton = {
                TextButton(onClick = { deleteTarget = null; vm.clearError() }, enabled = !ui.saving) { Text("Cancel") }
            },
        )
    }
}

@Composable
private fun TransactionRow(txn: TransactionDto, onEdit: () -> Unit, onDelete: () -> Unit) {
    val isIncome = txn.type == "income"
    val color = if (isIncome) Emerald else Rose
    AppCard(modifier = Modifier.fillMaxWidth(), onClick = onEdit, contentPadding = 14.dp) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Box(
                modifier = Modifier
                    .size(42.dp)
                    .clip(CircleShape)
                    .background(color.copy(alpha = 0.14f)),
                contentAlignment = Alignment.Center,
            ) {
                Icon(
                    if (isIncome) Icons.Rounded.TrendingUp else Icons.Rounded.TrendingDown,
                    contentDescription = null,
                    tint = color,
                    modifier = Modifier.size(22.dp),
                )
            }
            Spacer(Modifier.width(12.dp))
            Column(Modifier.weight(1f)) {
                Text(txn.title, style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                Text(
                    "${txn.category} · ${formatDate(txn.date)}",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                if (txn.description.isNotBlank()) {
                    Text(
                        txn.description,
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        maxLines = 2,
                        overflow = TextOverflow.Ellipsis,
                    )
                }
                val bankName = txn.bank_nickname?.takeIf { it.isNotBlank() } ?: txn.bank_name
                if (!bankName.isNullOrBlank()) {
                    Text(
                        "Bank: $bankName",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.secondary,
                    )
                }
            }
            Column(horizontalAlignment = Alignment.End) {
                Text(
                    (if (isIncome) "+" else "-") + formatMoney(txn.amount),
                    style = MaterialTheme.typography.titleMedium,
                    color = color,
                    fontWeight = FontWeight.Bold,
                )
                Row {
                    IconButton(onClick = onEdit, modifier = Modifier.size(36.dp)) {
                        Icon(Icons.Rounded.Edit, contentDescription = "Edit", modifier = Modifier.size(18.dp))
                    }
                    IconButton(onClick = onDelete, modifier = Modifier.size(36.dp)) {
                        Icon(Icons.Rounded.DeleteOutline, contentDescription = "Delete", tint = MaterialTheme.colorScheme.error, modifier = Modifier.size(18.dp))
                    }
                }
            }
        }
    }
}

@Composable
private fun TransactionDialog(
    type: String,
    editing: TransactionDto?,
    categories: List<String>,
    banks: List<BankAccountDto>,
    saving: Boolean,
    error: String?,
    onDismiss: () -> Unit,
    onSave: (String, String, String, String, String, Int?) -> Unit,
) {
    var title by remember { mutableStateOf(editing?.title ?: "") }
    var amount by remember { mutableStateOf(editing?.amount?.let { if (it == it.toLong().toDouble()) it.toLong().toString() else it.toString() } ?: "") }
    var category by remember { mutableStateOf(editing?.category ?: "") }
    var date by remember { mutableStateOf(editing?.date?.take(10) ?: com.expensetracker.app.ui.todayIso()) }
    var description by remember { mutableStateOf(editing?.description ?: "") }
    val bankLabels = remember(banks) { listOf("No bank account") + banks.map { bankLabel(it) } }
    var bankSelection by remember {
        mutableStateOf(
            banks.firstOrNull { it.id == editing?.bank_account_id }?.let { bankLabel(it) } ?: "No bank account",
        )
    }
    var localError by remember { mutableStateOf<String?>(null) }
    val isIncome = type == "income"

    Dialog(
        onDismissRequest = onDismiss,
        properties = DialogProperties(usePlatformDefaultWidth = false),
    ) {
        Box(
            modifier = Modifier
                .fillMaxSize()
                .imePadding()
                .padding(14.dp),
            contentAlignment = Alignment.Center,
        ) {
            Surface(
                shape = RoundedCornerShape(26.dp),
                color = MaterialTheme.colorScheme.surface,
                modifier = Modifier.fillMaxWidth().heightIn(max = 720.dp),
            ) {
                Column(
                    modifier = Modifier
                        .padding(20.dp)
                        .verticalScroll(rememberScrollState()),
                ) {
                    Text(
                        if (editing == null) "Add ${if (isIncome) "income" else "expense"}" else "Edit ${if (isIncome) "income" else "expense"}",
                        style = MaterialTheme.typography.titleLarge,
                    )
                    Spacer(Modifier.height(14.dp))
                    AppTextField(value = title, onValueChange = { title = it }, label = "Title")
                    Spacer(Modifier.height(10.dp))
                    AppTextField(
                        value = amount,
                        onValueChange = { amount = it.filter { ch -> ch.isDigit() || ch == '.' } },
                        label = "Amount (₹)",
                        keyboardType = KeyboardType.Decimal,
                    )
                    Spacer(Modifier.height(10.dp))
                    SelectorField(
                        label = "Category",
                        options = categories,
                        selected = category,
                        onSelect = { category = it },
                        placeholder = "Select category",
                    )
                    Spacer(Modifier.height(10.dp))
                    DateSelectorField(label = "Date", value = date, onSelect = { date = it })
                    Spacer(Modifier.height(10.dp))
                    AppTextField(
                        value = description,
                        onValueChange = { description = it },
                        label = "Description (optional)",
                        singleLine = false,
                    )
                    Spacer(Modifier.height(10.dp))
                    SelectorField(
                        label = "Bank account (optional)",
                        options = bankLabels,
                        selected = bankSelection,
                        onSelect = { bankSelection = it },
                    )
                    Spacer(Modifier.height(6.dp))
                    Text(
                        if (isIncome) "Linking a bank account increases its balance." else "Linking a bank account decreases its balance.",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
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
                                val parsed = amount.toDoubleOrNull()
                                localError = when {
                                    title.trim().isEmpty() -> "Enter a title."
                                    parsed == null || parsed <= 0.0 -> "Enter an amount greater than zero."
                                    category.isBlank() -> "Choose a category."
                                    date.isBlank() -> "Choose a date."
                                    else -> null
                                }
                                if (localError == null && parsed != null) {
                                    val bankId = banks.firstOrNull { bankLabel(it) == bankSelection }?.id
                                    onSave(title.trim(), amount.trim(), category, date, description.trim(), bankId)
                                }
                            },
                            enabled = !saving,
                            modifier = Modifier.weight(1f),
                            shape = RoundedCornerShape(14.dp),
                        ) { Text(if (saving) "Saving…" else "Save") }
                    }
                }
            }
        }
    }
}
