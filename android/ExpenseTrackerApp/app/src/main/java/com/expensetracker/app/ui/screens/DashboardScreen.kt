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
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.AccountBalance
import androidx.compose.material.icons.rounded.AccountBalanceWallet
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.ReceiptLong
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material.icons.rounded.Savings
import androidx.compose.material.icons.rounded.TrendingDown
import androidx.compose.material.icons.rounded.TrendingUp
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.expensetracker.app.ExpenseApp
import com.expensetracker.app.Routes
import com.expensetracker.app.data.DashboardData
import com.expensetracker.app.data.RecentTxn
import com.expensetracker.app.ui.AppCard
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.BannerMessage
import com.expensetracker.app.ui.DashboardViewModel
import com.expensetracker.app.ui.EmptyView
import com.expensetracker.app.ui.ErrorView
import com.expensetracker.app.ui.GradientCard
import com.expensetracker.app.ui.GroupedBarChart
import com.expensetracker.app.ui.LegendDot
import com.expensetracker.app.ui.LoadingView
import com.expensetracker.app.ui.ProgressBar
import com.expensetracker.app.ui.SectionHeader
import com.expensetracker.app.ui.formatDate
import com.expensetracker.app.ui.formatMoney
import com.expensetracker.app.ui.monthLabel
import com.expensetracker.app.ui.theme.Amber
import com.expensetracker.app.ui.theme.Emerald
import com.expensetracker.app.ui.theme.Indigo
import com.expensetracker.app.ui.theme.IndigoDark
import com.expensetracker.app.ui.theme.Rose
import com.expensetracker.app.ui.theme.Teal

@Composable
fun DashboardScreen(app: ExpenseApp, onNavigate: (String) -> Unit) {
    val vm: DashboardViewModel = viewModel(factory = AppViewModelFactory(app))
    val ui by vm.ui.collectAsStateWithLifecycle()
    val piggyLockEnabled by app.container.session.piggyLockEnabled.collectAsStateWithLifecycle()
    val piggyUnlocked by app.container.session.piggyUnlocked.collectAsStateWithLifecycle()
    val piggyMasked = piggyLockEnabled && !piggyUnlocked

    LaunchedEffect(Unit) { vm.refresh() }

    when {
        ui.loading && ui.data == null -> LoadingView("Loading your dashboard…")
        ui.error != null && ui.data == null -> ErrorView(ui.error ?: "Could not load the dashboard.", onRetry = { vm.refresh() })
        else -> {
            val data = ui.data ?: DashboardData()
            Column(
                modifier = Modifier
                    .fillMaxSize()
                    .verticalScroll(rememberScrollState())
                    .padding(horizontal = 16.dp, vertical = 14.dp),
            ) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Box(
                        modifier = Modifier
                            .size(46.dp)
                            .clip(CircleShape)
                            .background(Brush.linearGradient(listOf(Indigo, Teal))),
                        contentAlignment = Alignment.Center,
                    ) {
                        Text(
                            data.user.name.take(1).uppercase().ifBlank { "E" },
                            color = Color.White,
                            style = MaterialTheme.typography.titleLarge,
                        )
                    }
                    Spacer(Modifier.width(12.dp))
                    Column(Modifier.weight(1f)) {
                        Text("Hello, ${data.user.name.ifBlank { "there" }}", style = MaterialTheme.typography.titleLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
                        Text(monthLabel(data.month), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    IconButton(onClick = { vm.refresh() }) {
                        Icon(Icons.Rounded.Refresh, contentDescription = "Refresh dashboard")
                    }
                }

                if (ui.fromCache) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage("Offline mode: showing data saved from your last sync.")
                }
                if (ui.error != null) {
                    Spacer(Modifier.height(8.dp))
                    BannerMessage(ui.error ?: "", isError = true)
                }

                Spacer(Modifier.height(14.dp))
                GradientCard(
                    modifier = Modifier.fillMaxWidth(),
                    colors = listOf(Indigo, IndigoDark, Teal),
                ) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text(
                            "Available balance",
                            style = MaterialTheme.typography.labelLarge,
                            color = Color.White.copy(alpha = 0.85f),
                            modifier = Modifier.weight(1f),
                        )
                        Icon(Icons.Rounded.AccountBalanceWallet, contentDescription = null, tint = Color.White.copy(alpha = 0.9f))
                    }
                    Spacer(Modifier.height(6.dp))
                    Text(
                        formatMoney(data.available_balance),
                        style = MaterialTheme.typography.headlineLarge,
                        color = Color.White,
                    )
                    Spacer(Modifier.height(4.dp))
                    Text(
                        "Income minus expenses and money saved in Piggy Bank",
                        style = MaterialTheme.typography.bodySmall,
                        color = Color.White.copy(alpha = 0.8f),
                    )
                    Spacer(Modifier.height(16.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        MiniStat(
                            label = "Income this month",
                            value = formatMoney(data.income_month),
                            icon = Icons.Rounded.TrendingUp,
                            modifier = Modifier.weight(1f),
                        )
                        MiniStat(
                            label = "Spent this month",
                            value = formatMoney(data.expense_month),
                            icon = Icons.Rounded.TrendingDown,
                            modifier = Modifier.weight(1f),
                        )
                    }
                    Spacer(Modifier.height(10.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        MiniStat(
                            label = "Account balance",
                            value = formatMoney(data.balance),
                            icon = Icons.Rounded.AccountBalance,
                            modifier = Modifier.weight(1f),
                        )
                        MiniStat(
                            label = "Bank balance",
                            value = formatMoney(data.bank.total_balance),
                            icon = Icons.Rounded.AccountBalance,
                            modifier = Modifier.weight(1f),
                        )
                    }
                }

                Spacer(Modifier.height(16.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp), modifier = Modifier.fillMaxWidth()) {
                    QuickAction("Expense", Icons.Rounded.TrendingDown, Rose, Modifier.weight(1f)) { onNavigate(Routes.TRANSACTIONS) }
                    QuickAction("Income", Icons.Rounded.TrendingUp, Emerald, Modifier.weight(1f)) { onNavigate(Routes.TRANSACTIONS) }
                    QuickAction("Budget", Icons.Rounded.AccountBalanceWallet, Amber, Modifier.weight(1f)) { onNavigate(Routes.BUDGET) }
                    QuickAction("Banks", Icons.Rounded.AccountBalance, Indigo, Modifier.weight(1f)) { onNavigate(Routes.BANKS) }
                }

                Spacer(Modifier.height(18.dp))
                AppCard(modifier = Modifier.fillMaxWidth(), onClick = { onNavigate(Routes.BUDGET) }) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text("Monthly budget", style = MaterialTheme.typography.titleMedium, modifier = Modifier.weight(1f))
                        Text(
                            if (data.budget.monthly_budget > 0) "${data.budget.percent}%" else "Set budget",
                            style = MaterialTheme.typography.labelLarge,
                            color = if (data.budget.over_budget) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.primary,
                        )
                    }
                    if (data.budget.monthly_budget > 0) {
                        Spacer(Modifier.height(10.dp))
                        ProgressBar(
                            progress = (data.budget.percent / 100.0).toFloat(),
                            color = if (data.budget.over_budget) Rose else Indigo,
                        )
                        Spacer(Modifier.height(10.dp))
                        Row {
                            Text("Spent ${formatMoney(data.budget.spent)}", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.weight(1f))
                            Text(
                                if (data.budget.over_budget) "Over by ${formatMoney(-data.budget.remaining)}" else "Left ${formatMoney(data.budget.remaining)}",
                                style = MaterialTheme.typography.bodySmall,
                                color = if (data.budget.over_budget) MaterialTheme.colorScheme.error else Emerald,
                                fontWeight = FontWeight.SemiBold,
                            )
                        }
                    } else {
                        Spacer(Modifier.height(6.dp))
                        Text(
                            "Set a monthly limit to see spending pace and category pressure.",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }

                Spacer(Modifier.height(14.dp))
                AppCard(modifier = Modifier.fillMaxWidth(), onClick = { onNavigate(Routes.PIGGY) }) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Box(
                            modifier = Modifier
                                .size(44.dp)
                                .clip(RoundedCornerShape(14.dp))
                                .background(MaterialTheme.colorScheme.secondaryContainer),
                            contentAlignment = Alignment.Center,
                        ) {
                            Icon(Icons.Rounded.Savings, contentDescription = null, tint = MaterialTheme.colorScheme.onSecondaryContainer)
                        }
                        Spacer(Modifier.width(12.dp))
                        Column(Modifier.weight(1f)) {
                            Text("Piggy Bank", style = MaterialTheme.typography.titleMedium)
                            Text(
                                if (piggyMasked) "Locked · verify to view details"
                                else "${data.piggy.active} active · ${data.piggy.completed} completed goals",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                        }
                        if (piggyMasked) {
                            Icon(Icons.Rounded.Lock, contentDescription = "Piggy Bank is locked", tint = MaterialTheme.colorScheme.primary)
                        }
                    }
                    Spacer(Modifier.height(12.dp))
                    Row(verticalAlignment = Alignment.Bottom) {
                        Column(Modifier.weight(1f)) {
                            Text(
                                if (piggyMasked) "••••••" else formatMoney(data.piggy.total_saved),
                                style = MaterialTheme.typography.titleLarge,
                                color = if (piggyMasked) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
                            )
                            Text(
                                if (piggyMasked) "Savings hidden" else "Total saved",
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                            )
                        }
                        if (!piggyMasked) {
                            Column(horizontalAlignment = Alignment.End) {
                                Text("${data.piggy.progress}%", style = MaterialTheme.typography.titleMedium, color = Teal)
                                Text("of target", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                            }
                        }
                    }
                    if (!piggyMasked) {
                        Spacer(Modifier.height(10.dp))
                        ProgressBar(progress = (data.piggy.progress / 100.0).toFloat(), color = Teal)
                    }
                }

                Spacer(Modifier.height(18.dp))
                SectionHeader(title = "This week")
                AppCard(modifier = Modifier.fillMaxWidth()) {
                    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                        LegendDot(Teal, "Income")
                        LegendDot(Rose, "Expense")
                    }
                    Spacer(Modifier.height(14.dp))
                    if (data.week.labels.isEmpty()) {
                        Text("No activity this week yet.", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    } else {
                        GroupedBarChart(
                            labels = data.week.labels,
                            first = data.week.income,
                            second = data.week.expense,
                            firstColor = Teal,
                            secondColor = Rose,
                        )
                    }
                }

                Spacer(Modifier.height(18.dp))
                SectionHeader(title = "Spending by category")
                AppCard(modifier = Modifier.fillMaxWidth()) {
                    if (data.categories.isEmpty()) {
                        Text("No expenses this month yet.", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    } else {
                        data.categories.forEachIndexed { index, category ->
                            if (index > 0) Spacer(Modifier.height(14.dp))
                            Row(verticalAlignment = Alignment.CenterVertically) {
                                Text(category.category, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.weight(1f))
                                Text(
                                    "${formatMoney(category.total)} · ${category.percent}%",
                                    style = MaterialTheme.typography.bodySmall,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }
                            Spacer(Modifier.height(6.dp))
                            ProgressBar(progress = (category.percent / 100.0).toFloat(), color = Indigo)
                        }
                    }
                }

                Spacer(Modifier.height(18.dp))
                SectionHeader(title = "Recent activity", actionLabel = "View all", onAction = { onNavigate(Routes.TRANSACTIONS) })
                AppCard(modifier = Modifier.fillMaxWidth(), contentPadding = 8.dp) {
                    if (data.recent.isEmpty()) {
                        EmptyView(
                            title = "No transactions yet",
                            subtitle = "Add your first expense or income to see it here.",
                            icon = Icons.Rounded.ReceiptLong,
                            modifier = Modifier.padding(12.dp),
                        )
                    } else {
                        data.recent.forEach { txn ->
                            RecentRow(txn)
                        }
                    }
                }
                Spacer(Modifier.height(28.dp))
            }
        }
    }
}

@Composable
private fun MiniStat(
    label: String,
    value: String,
    icon: androidx.compose.ui.graphics.vector.ImageVector,
    modifier: Modifier = Modifier,
) {
    Column(
        modifier = modifier
            .clip(RoundedCornerShape(16.dp))
            .background(Color.White.copy(alpha = 0.14f))
            .padding(12.dp),
    ) {
        Icon(icon, contentDescription = null, tint = Color.White.copy(alpha = 0.9f), modifier = Modifier.size(18.dp))
        Spacer(Modifier.height(6.dp))
        Text(value, style = MaterialTheme.typography.titleSmall, color = Color.White, maxLines = 1, overflow = TextOverflow.Ellipsis)
        Text(label, style = MaterialTheme.typography.bodySmall, color = Color.White.copy(alpha = 0.78f), maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
}

@Composable
private fun QuickAction(
    label: String,
    icon: androidx.compose.ui.graphics.vector.ImageVector,
    color: Color,
    modifier: Modifier = Modifier,
    onClick: () -> Unit,
) {
    AppCard(modifier = modifier, onClick = onClick, contentPadding = 10.dp) {
        Column(
            modifier = Modifier.fillMaxWidth(),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            Box(
                modifier = Modifier
                    .size(38.dp)
                    .clip(CircleShape)
                    .background(color.copy(alpha = 0.14f)),
                contentAlignment = Alignment.Center,
            ) {
                Icon(icon, contentDescription = null, tint = color, modifier = Modifier.size(20.dp))
            }
            Spacer(Modifier.height(6.dp))
            Text(label, style = MaterialTheme.typography.bodySmall, fontWeight = FontWeight.Medium, maxLines = 1)
        }
    }
}

@Composable
private fun RecentRow(txn: RecentTxn) {
    val isIncome = txn.kind == "income"
    val color = if (isIncome) Emerald else Rose
    Row(
        modifier = Modifier.fillMaxWidth().padding(horizontal = 8.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Box(
            modifier = Modifier
                .size(38.dp)
                .clip(CircleShape)
                .background(color.copy(alpha = 0.14f)),
            contentAlignment = Alignment.Center,
        ) {
            Icon(
                if (isIncome) Icons.Rounded.TrendingUp else Icons.Rounded.TrendingDown,
                contentDescription = null,
                tint = color,
                modifier = Modifier.size(20.dp),
            )
        }
        Spacer(Modifier.width(10.dp))
        Column(Modifier.weight(1f)) {
            Text(txn.title, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
            Text(
                "${txn.category} · ${formatDate(txn.date)}",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                maxLines = 1,
            )
        }
        Text(
            (if (isIncome) "+" else "-") + formatMoney(txn.amount),
            style = MaterialTheme.typography.titleSmall,
            color = color,
            maxLines = 1,
        )
    }
}
