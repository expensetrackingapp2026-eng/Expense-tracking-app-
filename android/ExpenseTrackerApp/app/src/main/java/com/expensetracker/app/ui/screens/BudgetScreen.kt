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
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.ArrowBack
import androidx.compose.material.icons.rounded.KeyboardArrowLeft
import androidx.compose.material.icons.rounded.KeyboardArrowRight
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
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
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.expensetracker.app.ExpenseApp
import com.expensetracker.app.ui.AppCard
import com.expensetracker.app.ui.AppTextField
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.BannerMessage
import com.expensetracker.app.ui.BudgetViewModel
import com.expensetracker.app.ui.ErrorView
import com.expensetracker.app.ui.GradientCard
import com.expensetracker.app.ui.LoadingView
import com.expensetracker.app.ui.ProgressBar
import com.expensetracker.app.ui.SectionHeader
import com.expensetracker.app.ui.SimpleBarChart
import com.expensetracker.app.ui.formatMoney
import com.expensetracker.app.ui.formatMoneyPlain
import com.expensetracker.app.ui.monthLabel
import com.expensetracker.app.ui.theme.Amber
import com.expensetracker.app.ui.theme.Emerald
import com.expensetracker.app.ui.theme.Indigo
import com.expensetracker.app.ui.theme.IndigoDark
import com.expensetracker.app.ui.theme.Rose
import com.expensetracker.app.ui.theme.Teal

@Composable
fun BudgetScreen(app: ExpenseApp, onBack: () -> Unit) {
    val vm: BudgetViewModel = viewModel(factory = AppViewModelFactory(app))
    val ui by vm.ui.collectAsStateWithLifecycle()
    val snackbarHostState = remember { SnackbarHostState() }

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
                .verticalScroll(rememberScrollState())
                .imePadding()
                .padding(horizontal = 16.dp, vertical = 10.dp),
        ) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                IconButton(onClick = onBack) { Icon(Icons.Rounded.ArrowBack, contentDescription = "Back") }
                Column(Modifier.weight(1f)) {
                    Text("Monthly budget", style = MaterialTheme.typography.titleLarge)
                    Text("Plan spending and track category pressure", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                IconButton(onClick = { vm.load() }) { Icon(Icons.Rounded.Refresh, contentDescription = "Refresh budget") }
            }
            Spacer(Modifier.height(8.dp))
            Row(
                modifier = Modifier.fillMaxWidth(),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.Center,
            ) {
                IconButton(onClick = { vm.previousMonth() }) { Icon(Icons.Rounded.KeyboardArrowLeft, contentDescription = "Previous month") }
                Text(monthLabel(ui.month), style = MaterialTheme.typography.titleMedium, modifier = Modifier.padding(horizontal = 12.dp))
                IconButton(onClick = { vm.nextMonth() }) { Icon(Icons.Rounded.KeyboardArrowRight, contentDescription = "Next month") }
            }
            Spacer(Modifier.height(10.dp))
            val data = ui.data
            when {
                ui.loading && data == null -> LoadingView("Loading budget…", Modifier.height(360.dp))
                ui.error != null && data == null -> ErrorView(ui.error ?: "Could not load the budget.", onRetry = { vm.load() })
                data != null -> {
                    if (ui.error != null) {
                        BannerMessage(ui.error ?: "", isError = true)
                        Spacer(Modifier.height(10.dp))
                    }
                    var budgetInput by remember(data.month, data.monthly_budget) {
                        mutableStateOf(if (data.monthly_budget > 0) formatMoneyPlain(data.monthly_budget) else "")
                    }
                    GradientCard(
                        modifier = Modifier.fillMaxWidth(),
                        colors = if (data.over_budget) listOf(Rose, IndigoDark) else listOf(Indigo, IndigoDark, Teal),
                    ) {
                        Text("Budget for ${data.month_label}", style = MaterialTheme.typography.labelLarge, color = Color.White.copy(alpha = 0.85f))
                        Spacer(Modifier.height(4.dp))
                        Text(
                            if (data.monthly_budget > 0) formatMoney(data.monthly_budget) else "No budget set",
                            style = MaterialTheme.typography.headlineLarge,
                            color = Color.White,
                        )
                        Spacer(Modifier.height(12.dp))
                        Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                            BudgetTile("Spent", formatMoney(data.spent), Modifier.weight(1f))
                            BudgetTile(
                                if (data.over_budget) "Over budget" else "Remaining",
                                formatMoney(if (data.over_budget) -data.remaining else data.remaining),
                                Modifier.weight(1f),
                            )
                        }
                        if (data.monthly_budget > 0) {
                            Spacer(Modifier.height(14.dp))
                            ProgressBar(
                                progress = (data.percent_clamped / 100.0).toFloat(),
                                color = Color.White,
                                trackColor = Color.White.copy(alpha = 0.25f),
                            )
                            Spacer(Modifier.height(6.dp))
                            Text(
                                "${data.percent}% used · ${data.transaction_count} transactions",
                                style = MaterialTheme.typography.bodySmall,
                                color = Color.White.copy(alpha = 0.85f),
                            )
                        }
                    }
                    Spacer(Modifier.height(14.dp))
                    AppCard(modifier = Modifier.fillMaxWidth()) {
                        Text(
                            if (data.monthly_budget > 0) "Update monthly budget" else "Set your monthly budget",
                            style = MaterialTheme.typography.titleMedium,
                        )
                        Spacer(Modifier.height(10.dp))
                        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                            AppTextField(
                                value = budgetInput,
                                onValueChange = { budgetInput = it.filter { ch -> ch.isDigit() || ch == '.' } },
                                label = "Budget amount (₹)",
                                keyboardType = KeyboardType.Decimal,
                                modifier = Modifier.weight(1f),
                            )
                            Button(
                                onClick = {
                                    vm.saveBudget(budgetInput) { }
                                },
                                enabled = !ui.saving && budgetInput.isNotBlank(),
                                shape = RoundedCornerShape(14.dp),
                            ) { Text(if (ui.saving) "Saving…" else "Save") }
                        }
                        Spacer(Modifier.height(6.dp))
                        Text(
                            "The budget is stored in your account and shared with the website.",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    Spacer(Modifier.height(14.dp))
                    SectionHeader(title = "Budget pace")
                    AppCard(modifier = Modifier.fillMaxWidth()) {
                        Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                            PaceTile("Daily average", formatMoney(data.daily_average), Indigo, Modifier.weight(1f))
                            PaceTile("Projected month end", formatMoney(data.projected), if (data.over_budget) Rose else Amber, Modifier.weight(1f))
                        }
                        Spacer(Modifier.height(10.dp))
                        Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                            PaceTile("Safe to spend per day", formatMoney(data.per_day_left), Teal, Modifier.weight(1f))
                            PaceTile("Day of month", "${data.day_of_month} of ${data.days_in_month}", Emerald, Modifier.weight(1f))
                        }
                    }
                    Spacer(Modifier.height(14.dp))
                    SectionHeader(title = "Spending by week")
                    AppCard(modifier = Modifier.fillMaxWidth()) {
                        val weeks = data.daily.chunked(7)
                        if (weeks.isEmpty() || data.spent <= 0.0) {
                            Text("No expenses recorded in this month.", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                        } else {
                            SimpleBarChart(
                                labels = weeks.mapIndexed { index, list ->
                                    val first = list.firstOrNull()?.day ?: (index * 7 + 1)
                                    val last = list.lastOrNull()?.day ?: first
                                    "$first–$last"
                                },
                                values = weeks.map { week -> week.sumOf { it.amount } },
                                color = Indigo,
                                highlightLast = false,
                            )
                        }
                    }
                    Spacer(Modifier.height(14.dp))
                    SectionHeader(title = "Category pressure")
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
                }
            }
            Spacer(Modifier.height(28.dp))
        }
        SnackbarHost(hostState = snackbarHostState, modifier = Modifier.align(Alignment.BottomCenter).padding(12.dp))
    }
}

@Composable
private fun BudgetTile(label: String, value: String, modifier: Modifier = Modifier) {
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

@Composable
private fun PaceTile(label: String, value: String, accent: Color, modifier: Modifier = Modifier) {
    Column(
        modifier = modifier
            .clip(RoundedCornerShape(14.dp))
            .background(MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.65f))
            .padding(12.dp),
    ) {
        Text(label, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        Spacer(Modifier.height(4.dp))
        Text(value, style = MaterialTheme.typography.titleMedium, color = accent)
    }
}
