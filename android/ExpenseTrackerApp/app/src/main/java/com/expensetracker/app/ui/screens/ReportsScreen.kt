package com.expensetracker.app.ui.screens

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.KeyboardArrowLeft
import androidx.compose.material.icons.rounded.KeyboardArrowRight
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.expensetracker.app.ExpenseApp
import com.expensetracker.app.ui.AppCard
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.ErrorView
import com.expensetracker.app.ui.GradientCard
import com.expensetracker.app.ui.GroupedBarChart
import com.expensetracker.app.ui.LegendDot
import com.expensetracker.app.ui.LoadingView
import com.expensetracker.app.ui.ProgressBar
import com.expensetracker.app.ui.ReportsViewModel
import com.expensetracker.app.ui.SectionHeader
import com.expensetracker.app.ui.formatDate
import com.expensetracker.app.ui.formatMoney
import com.expensetracker.app.ui.monthLabel
import com.expensetracker.app.ui.theme.Emerald
import com.expensetracker.app.ui.theme.Indigo
import com.expensetracker.app.ui.theme.IndigoDark
import com.expensetracker.app.ui.theme.Rose
import com.expensetracker.app.ui.theme.Teal

@Composable
fun ReportsScreen(app: ExpenseApp) {
    val vm: ReportsViewModel = viewModel(factory = AppViewModelFactory(app))
    val ui by vm.ui.collectAsStateWithLifecycle()

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(horizontal = 16.dp, vertical = 14.dp),
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text("Reports", style = MaterialTheme.typography.headlineMedium)
                Text(
                    "Monthly summary and 12-month comparison",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            IconButton(onClick = { vm.load() }) { Icon(Icons.Rounded.Refresh, contentDescription = "Refresh reports") }
        }
        Spacer(Modifier.height(6.dp))
        Row(
            modifier = Modifier.fillMaxWidth(),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.Center,
        ) {
            IconButton(onClick = { vm.previousMonth() }) { Icon(Icons.Rounded.KeyboardArrowLeft, contentDescription = "Previous month") }
            Text(monthLabel(ui.month), style = MaterialTheme.typography.titleMedium, modifier = Modifier.padding(horizontal = 12.dp))
            IconButton(onClick = { vm.nextMonth() }) { Icon(Icons.Rounded.KeyboardArrowRight, contentDescription = "Next month") }
        }
        Spacer(Modifier.height(8.dp))
        val data = ui.data
        when {
            ui.loading && data == null -> LoadingView("Building your report…", Modifier.height(360.dp))
            ui.error != null && data == null -> ErrorView(ui.error ?: "Could not load the report.", onRetry = { vm.load() })
            data != null -> {
                GradientCard(
                    modifier = Modifier.fillMaxWidth(),
                    colors = listOf(Indigo, IndigoDark, Teal),
                ) {
                    Text(data.month_label, style = MaterialTheme.typography.labelLarge, color = Color.White.copy(alpha = 0.85f))
                    Spacer(Modifier.height(6.dp))
                    Text(
                        if (data.summary.net >= 0) "Saved ${formatMoney(data.summary.net)}" else "Overspent ${formatMoney(-data.summary.net)}",
                        style = MaterialTheme.typography.headlineMedium,
                        color = Color.White,
                    )
                    Spacer(Modifier.height(4.dp))
                    Text(
                        "${data.summary.transaction_count} transactions this month",
                        style = MaterialTheme.typography.bodySmall,
                        color = Color.White.copy(alpha = 0.8f),
                    )
                    Spacer(Modifier.height(14.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        ReportTile("Income", formatMoney(data.summary.income), Modifier.weight(1f))
                        ReportTile("Expenses", formatMoney(data.summary.expense), Modifier.weight(1f))
                    }
                }
                Spacer(Modifier.height(14.dp))
                SectionHeader(title = "12-month comparison · ${data.year}")
                AppCard(modifier = Modifier.fillMaxWidth()) {
                    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                        LegendDot(Teal, "Income")
                        LegendDot(Rose, "Expense")
                    }
                    Spacer(Modifier.height(12.dp))
                    GroupedBarChart(
                        labels = data.months.map { it.short_label },
                        first = data.months.map { it.income },
                        second = data.months.map { it.expense },
                        firstColor = Teal,
                        secondColor = Rose,
                    )
                    Spacer(Modifier.height(12.dp))
                    Row {
                        Text("Year income", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.weight(1f))
                        Text(formatMoney(data.year_totals.income), style = MaterialTheme.typography.titleSmall, color = Emerald)
                    }
                    Spacer(Modifier.height(4.dp))
                    Row {
                        Text("Year expenses", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.weight(1f))
                        Text(formatMoney(data.year_totals.expense), style = MaterialTheme.typography.titleSmall, color = Rose)
                    }
                    Spacer(Modifier.height(4.dp))
                    Row {
                        Text("Net saved", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.weight(1f))
                        Text(formatMoney(data.year_totals.net), style = MaterialTheme.typography.titleSmall, color = Teal)
                    }
                }
                Spacer(Modifier.height(14.dp))
                SectionHeader(title = "Where the money went")
                AppCard(modifier = Modifier.fillMaxWidth()) {
                    if (data.categories.isEmpty()) {
                        Text("No expenses in ${data.month_label}.", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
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
                Spacer(Modifier.height(14.dp))
                SectionHeader(title = "Top expenses")
                AppCard(modifier = Modifier.fillMaxWidth(), contentPadding = 10.dp) {
                    if (data.top_expenses.isEmpty()) {
                        Text(
                            "No expenses in ${data.month_label}.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            modifier = Modifier.padding(6.dp),
                        )
                    } else {
                        data.top_expenses.forEachIndexed { index, expense ->
                            Row(
                                modifier = Modifier.fillMaxWidth().padding(horizontal = 6.dp, vertical = 9.dp),
                                verticalAlignment = Alignment.CenterVertically,
                            ) {
                                Text(
                                    "${index + 1}",
                                    modifier = Modifier
                                        .clip(CircleShape)
                                        .then(Modifier)
                                        .padding(horizontal = 4.dp),
                                    style = MaterialTheme.typography.labelLarge,
                                    color = Indigo,
                                )
                                Column(Modifier.weight(1f).padding(start = 8.dp)) {
                                    Text(expense.title, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
                                    Text(
                                        "${expense.category} · ${formatDate(expense.date)}",
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    )
                                }
                                Text(formatMoney(expense.amount), style = MaterialTheme.typography.titleSmall, color = Rose)
                            }
                        }
                    }
                }
            }
        }
        Spacer(Modifier.height(28.dp))
    }
}

@Composable
private fun ReportTile(label: String, value: String, modifier: Modifier = Modifier) {
    Column(
        modifier = modifier
            .clip(RoundedCornerShape(14.dp))
            .background(Color.White.copy(alpha = 0.14f))
            .padding(10.dp),
    ) {
        Text(value, style = MaterialTheme.typography.titleSmall, color = Color.White)
        Text(label, style = MaterialTheme.typography.bodySmall, color = Color.White.copy(alpha = 0.8f))
    }
}
