package com.expensetracker.app

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.BarChart
import androidx.compose.material.icons.rounded.Home
import androidx.compose.material.icons.rounded.Savings
import androidx.compose.material.icons.rounded.Settings
import androidx.compose.material.icons.rounded.SwapHoriz
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationBarItemDefaults
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.lifecycle.ViewModelStore
import androidx.lifecycle.ViewModelStoreOwner
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.LocalViewModelStoreOwner
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavGraph.Companion.findStartDestination
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import androidx.compose.runtime.CompositionLocalProvider
import com.expensetracker.app.data.SessionState
import com.expensetracker.app.data.UserDto
import com.expensetracker.app.ui.AppViewModelFactory
import com.expensetracker.app.ui.AuthViewModel
import com.expensetracker.app.ui.screens.BankAccountsScreen
import com.expensetracker.app.ui.screens.BiometricLockScreen
import com.expensetracker.app.ui.screens.BudgetScreen
import com.expensetracker.app.ui.screens.DashboardScreen
import com.expensetracker.app.ui.screens.LoginScreen
import com.expensetracker.app.ui.screens.OnboardingScreen
import com.expensetracker.app.ui.screens.OtpScreen
import com.expensetracker.app.ui.screens.PiggyBankScreen
import com.expensetracker.app.ui.screens.RegisterScreen
import com.expensetracker.app.ui.screens.ReportsScreen
import com.expensetracker.app.ui.screens.SettingsScreen
import com.expensetracker.app.ui.screens.SplashScreen
import com.expensetracker.app.ui.screens.TransactionsScreen

object Routes {
    const val DASHBOARD = "dashboard"
    const val TRANSACTIONS = "transactions"
    const val PIGGY = "piggy"
    const val REPORTS = "reports"
    const val SETTINGS = "settings"
    const val BUDGET = "budget"
    const val BANKS = "banks"
}

@Composable
fun AppRoot(app: ExpenseApp) {
    val session = app.container.session
    val state by session.state.collectAsStateWithLifecycle()
    val authVm: AuthViewModel = viewModel(factory = AppViewModelFactory(app))

    LaunchedEffect(Unit) { authVm.restoreSession() }

    when (val current = state) {
        SessionState.Loading -> SplashScreen()
        SessionState.BiometricLocked -> BiometricLockScreen(authVm)
        is SessionState.LoggedOut -> AuthFlow(authVm, notice = current.message)
        is SessionState.NeedsOnboarding -> OnboardingScreen(authVm, current.user)
        is SessionState.LoggedIn -> MainScaffold(app, current.user)
    }
}

@Composable
private fun AuthFlow(authVm: AuthViewModel, notice: String?) {
    val ui by authVm.ui.collectAsStateWithLifecycle()
    var showRegister by remember { mutableStateOf(false) }

    when {
        ui.otpEmail != null -> OtpScreen(
            authVm = authVm,
            email = ui.otpEmail ?: "",
            purpose = ui.otpPurpose,
            onBack = { showRegister = false },
        )
        showRegister -> RegisterScreen(authVm = authVm, onBack = { showRegister = false })
        else -> LoginScreen(
            authVm = authVm,
            notice = notice,
            onRegister = { showRegister = true },
        )
    }
}

/** A ViewModelStore scoped to one signed-in session, cleared on logout. */
private class SessionViewModelStoreOwner : ViewModelStoreOwner {
    override val viewModelStore: ViewModelStore = ViewModelStore()
}

private data class NavItem(val route: String, val label: String, val icon: ImageVector)

private val bottomItems = listOf(
    NavItem(Routes.DASHBOARD, "Home", Icons.Rounded.Home),
    NavItem(Routes.TRANSACTIONS, "Ledger", Icons.Rounded.SwapHoriz),
    NavItem(Routes.PIGGY, "Piggy Bank", Icons.Rounded.Savings),
    NavItem(Routes.REPORTS, "Reports", Icons.Rounded.BarChart),
    NavItem(Routes.SETTINGS, "Settings", Icons.Rounded.Settings),
)

@Composable
private fun MainScaffold(app: ExpenseApp, user: UserDto) {
    val navController = rememberNavController()
    val sessionOwner = remember(user.id) { SessionViewModelStoreOwner() }
    DisposableEffect(sessionOwner) {
        onDispose { sessionOwner.viewModelStore.clear() }
    }
    val backStackEntry by navController.currentBackStackEntryAsState()
    val currentRoute = backStackEntry?.destination?.route ?: Routes.DASHBOARD
    val session = app.container.session

    // Leaving the Piggy Bank module locks it again.
    LaunchedEffect(currentRoute) {
        if (currentRoute != Routes.PIGGY) session.lockPiggy()
    }

    CompositionLocalProvider(LocalViewModelStoreOwner provides sessionOwner) {
        Scaffold(
            containerColor = MaterialTheme.colorScheme.background,
            bottomBar = {
                NavigationBar(containerColor = MaterialTheme.colorScheme.surface) {
                    bottomItems.forEach { item ->
                        val selected = currentRoute == item.route
                        NavigationBarItem(
                            selected = selected,
                            onClick = {
                                navController.navigate(item.route) {
                                    popUpTo(Routes.DASHBOARD) { saveState = true }
                                    launchSingleTop = true
                                    restoreState = true
                                }
                            },
                            icon = { Icon(item.icon, contentDescription = item.label) },
                            label = {
                                Text(
                                    item.label,
                                    style = MaterialTheme.typography.bodySmall,
                                    maxLines = 1,
                                )
                            },
                            colors = NavigationBarItemDefaults.colors(
                                selectedIconColor = MaterialTheme.colorScheme.onPrimaryContainer,
                                selectedTextColor = MaterialTheme.colorScheme.primary,
                                indicatorColor = MaterialTheme.colorScheme.primaryContainer,
                            ),
                        )
                    }
                }
            },
        ) { innerPadding ->
            Box(modifier = Modifier.fillMaxSize().padding(innerPadding)) {
                NavHost(navController = navController, startDestination = Routes.DASHBOARD) {
                    composable(Routes.DASHBOARD) {
                        DashboardScreen(
                            app = app,
                            onNavigate = { route ->
                                navController.navigate(route) { launchSingleTop = true }
                            },
                        )
                    }
                    composable(Routes.TRANSACTIONS) {
                        TransactionsScreen(app)
                    }
                    composable(Routes.PIGGY) {
                        PiggyBankScreen(app)
                    }
                    composable(Routes.REPORTS) {
                        ReportsScreen(app)
                    }
                    composable(Routes.SETTINGS) {
                        SettingsScreen(
                            app = app,
                            onNavigate = { route ->
                                navController.navigate(route) { launchSingleTop = true }
                            },
                        )
                    }
                    composable(Routes.BUDGET) {
                        BudgetScreen(app, onBack = { navController.popBackStack() })
                    }
                    composable(Routes.BANKS) {
                        BankAccountsScreen(app, onBack = { navController.popBackStack() })
                    }
                }
            }
        }
    }
}
