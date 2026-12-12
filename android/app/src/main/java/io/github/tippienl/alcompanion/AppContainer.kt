package io.github.tippienl.alcompanion

import android.content.Context
import io.github.tippienl.alcompanion.data.api.ApiClient
import io.github.tippienl.alcompanion.data.api.CompanionApi
import io.github.tippienl.alcompanion.data.api.Enums
import io.github.tippienl.alcompanion.data.cache.DashboardCache
import io.github.tippienl.alcompanion.data.settings.SecretCipher
import io.github.tippienl.alcompanion.data.settings.SettingsStore
import io.github.tippienl.alcompanion.data.settings.TokenCipher
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/** Manual dependency container: one instance per process, created by [AlcApplication]. */
class AppContainer(context: Context, cipher: TokenCipher = SecretCipher()) {
    val settingsStore = SettingsStore(context.applicationContext, cipher)

    val apiClient = ApiClient(connection = {
        val settings = settingsStore.current()
        ApiClient.Connection(settings.baseUrl, settings.apiToken)
    })

    val api = CompanionApi(apiClient)

    val dashboardCache = DashboardCache(context.applicationContext)

    private val _dataVersion = MutableStateFlow(0)

    /**
     * Bumped after every successful write (save, delete, import). List screens
     * observe it and reload, so they never show stale data after an edit.
     */
    val dataVersion: StateFlow<Int> = _dataVersion.asStateFlow()

    fun notifyDataChanged() = _dataVersion.update { it + 1 }

    private val enumsLock = Mutex()
    private var enumsCache: Enums? = null

    /**
     * Allowed values (rarities, ship types, factions, limits) come from the
     * backend instead of being hard-coded, so the app follows the API.
     */
    suspend fun enums(forceRefresh: Boolean = false): Enums = enumsLock.withLock {
        if (forceRefresh || enumsCache == null) enumsCache = api.enums()
        enumsCache!!
    }

    fun clearCaches() {
        enumsCache = null
    }
}
