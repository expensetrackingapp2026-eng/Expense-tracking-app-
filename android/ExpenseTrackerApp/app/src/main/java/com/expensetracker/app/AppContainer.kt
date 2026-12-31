package com.expensetracker.app

import android.content.Context
import com.expensetracker.app.data.ApiClient
import com.expensetracker.app.data.ApiExecutor
import com.expensetracker.app.data.AppDatabase
import com.expensetracker.app.data.AppRepository
import com.expensetracker.app.data.BiometricTokenStore
import com.expensetracker.app.data.SecurePrefs
import com.expensetracker.app.data.SessionManager
import com.expensetracker.app.security.BiometricSecurityController

class AppContainer(context: Context) {
    val prefs = SecurePrefs(context)
    val biometricTokenStore = BiometricTokenStore(context)
    val session = SessionManager(prefs, biometricTokenStore)
    val database = AppDatabase.getInstance(context)
    val api = ApiClient.create(session)
    val repository = AppRepository(ApiExecutor(api), database)
    val security = BiometricSecurityController(session, biometricTokenStore)
}
