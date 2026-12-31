package com.expensetracker.app.ui

import java.text.NumberFormat
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.util.Locale

fun formatMoney(value: Double, symbol: String = "₹"): String {
    val formatter = NumberFormat.getNumberInstance(Locale("en", "IN")).apply {
        minimumFractionDigits = 2
        maximumFractionDigits = 2
        isGroupingUsed = true
    }
    val sign = if (value < 0) "-" else ""
    return "$sign$symbol${formatter.format(kotlin.math.abs(value))}"
}

fun formatMoneyPlain(value: Double): String {
    return if (value == value.toLong().toDouble()) value.toLong().toString() else value.toString()
}

fun formatDate(iso: String?): String {
    if (iso.isNullOrBlank()) return "—"
    return runCatching {
        val clean = if (iso.length >= 10) iso.substring(0, 10) else iso
        LocalDate.parse(clean).format(DateTimeFormatter.ofPattern("dd MMM yyyy", Locale.ENGLISH))
    }.getOrDefault(iso)
}

fun currentMonth(): String = YearMonth.now().toString()

fun shiftMonth(ym: String, delta: Long): String {
    return runCatching { YearMonth.parse(ym).plusMonths(delta).toString() }.getOrDefault(currentMonth())
}

fun monthLabel(ym: String): String {
    if (ym.isBlank()) return "All months"
    return runCatching {
        YearMonth.parse(ym).format(DateTimeFormatter.ofPattern("MMMM yyyy", Locale.ENGLISH))
    }.getOrDefault(ym)
}

fun todayIso(): String = LocalDate.now().toString()
