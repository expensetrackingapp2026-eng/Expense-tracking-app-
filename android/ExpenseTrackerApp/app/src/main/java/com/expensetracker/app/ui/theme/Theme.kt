package com.expensetracker.app.ui.theme

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.sp

val Indigo = Color(0xFF4F46E5)
val IndigoDark = Color(0xFF3730A3)
val IndigoLight = Color(0xFFA5B4FC)
val Teal = Color(0xFF0D9488)
val TealLight = Color(0xFF5EEAD4)
val Amber = Color(0xFFD97706)
val Rose = Color(0xFFE11D48)
val Emerald = Color(0xFF059669)
val LightBackground = Color(0xFFF5F6FB)
val LightSurface = Color(0xFFFFFFFF)
val DarkBackground = Color(0xFF0D1020)
val DarkSurface = Color(0xFF171B30)
val DarkSurfaceVariant = Color(0xFF232845)

private val LightColors = lightColorScheme(
    primary = Indigo,
    onPrimary = Color.White,
    primaryContainer = Color(0xFFE0E7FF),
    onPrimaryContainer = Color(0xFF1E1B4B),
    secondary = Teal,
    onSecondary = Color.White,
    secondaryContainer = Color(0xFFCCFBF1),
    onSecondaryContainer = Color(0xFF134E4A),
    tertiary = Amber,
    onTertiary = Color.White,
    tertiaryContainer = Color(0xFFFEF3C7),
    onTertiaryContainer = Color(0xFF78350F),
    error = Rose,
    onError = Color.White,
    background = LightBackground,
    onBackground = Color(0xFF171A2B),
    surface = LightSurface,
    onSurface = Color(0xFF171A2B),
    surfaceVariant = Color(0xFFEDEFF7),
    onSurfaceVariant = Color(0xFF555B75),
    outline = Color(0xFFC7CCE0),
    outlineVariant = Color(0xFFE3E6F1),
)

private val DarkColors = darkColorScheme(
    primary = IndigoLight,
    onPrimary = Color(0xFF1E1B4B),
    primaryContainer = Color(0xFF312E81),
    onPrimaryContainer = Color(0xFFE0E7FF),
    secondary = TealLight,
    onSecondary = Color(0xFF134E4A),
    secondaryContainer = Color(0xFF115E59),
    onSecondaryContainer = Color(0xFFCCFBF1),
    tertiary = Color(0xFFFBBF24),
    onTertiary = Color(0xFF422006),
    tertiaryContainer = Color(0xFF78350F),
    onTertiaryContainer = Color(0xFFFEF3C7),
    error = Color(0xFFFDA4AF),
    onError = Color(0xFF4C0519),
    background = DarkBackground,
    onBackground = Color(0xFFF0F2FA),
    surface = DarkSurface,
    onSurface = Color(0xFFF0F2FA),
    surfaceVariant = DarkSurfaceVariant,
    onSurfaceVariant = Color(0xFFB6BDD8),
    outline = Color(0xFF4A5070),
    outlineVariant = Color(0xFF2C3252),
)

private val AppTypography = Typography(
    headlineLarge = TextStyle(fontSize = 30.sp, fontWeight = FontWeight.Bold, lineHeight = 36.sp),
    headlineMedium = TextStyle(fontSize = 24.sp, fontWeight = FontWeight.Bold, lineHeight = 30.sp),
    titleLarge = TextStyle(fontSize = 20.sp, fontWeight = FontWeight.Bold, lineHeight = 26.sp),
    titleMedium = TextStyle(fontSize = 16.sp, fontWeight = FontWeight.SemiBold, lineHeight = 22.sp),
    titleSmall = TextStyle(fontSize = 14.sp, fontWeight = FontWeight.SemiBold, lineHeight = 20.sp),
    bodyLarge = TextStyle(fontSize = 16.sp, lineHeight = 24.sp),
    bodyMedium = TextStyle(fontSize = 14.sp, lineHeight = 20.sp),
    bodySmall = TextStyle(fontSize = 12.sp, lineHeight = 16.sp),
    labelLarge = TextStyle(fontSize = 14.sp, fontWeight = FontWeight.SemiBold, lineHeight = 20.sp),
    labelMedium = TextStyle(fontSize = 12.sp, fontWeight = FontWeight.Medium, lineHeight = 16.sp),
)

@Composable
fun ExpenseTheme(
    darkTheme: Boolean = isSystemInDarkTheme(),
    content: @Composable () -> Unit,
) {
    MaterialTheme(
        colorScheme = if (darkTheme) DarkColors else LightColors,
        typography = AppTypography,
        content = content,
    )
}
