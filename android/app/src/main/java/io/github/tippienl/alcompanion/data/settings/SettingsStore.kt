package io.github.tippienl.alcompanion.data.settings

import android.content.Context
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.longPreferencesKey
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.datastore.preferences.preferencesDataStore
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map

private val Context.dataStore by preferencesDataStore(name = "settings")

/** User settings. The API token is stored encrypted (see [SecretCipher]). */
data class AppSettings(
    val baseUrl: String = DEFAULT_BASE_URL,
    val apiToken: String = "",
    /** Reload dashboard data every time the app is opened. */
    val refreshOnOpen: Boolean = true,
    /** Epoch millis of the last successful data load from the backend. */
    val lastSyncMillis: Long = 0L,
) {
    val isConfigured: Boolean get() = baseUrl.isNotBlank() && apiToken.isNotBlank()

    companion object {
        /** KSWEB's default port with the backend in the "azurlane" folder. */
        const val DEFAULT_BASE_URL = "http://127.0.0.1:8080/azurlane"
    }
}

class SettingsStore(private val context: Context, private val cipher: TokenCipher = SecretCipher()) {

    val settings: Flow<AppSettings> = context.dataStore.data.map { it.toSettings() }

    suspend fun current(): AppSettings = settings.first()

    suspend fun saveConnection(baseUrl: String, apiToken: String) {
        val encrypted = if (apiToken.isBlank()) "" else cipher.encrypt(apiToken.trim())
        context.dataStore.edit {
            it[KEY_BASE_URL] = normalizeBaseUrl(baseUrl)
            it[KEY_TOKEN] = encrypted
        }
    }

    suspend fun setRefreshOnOpen(enabled: Boolean) {
        context.dataStore.edit { it[KEY_REFRESH_ON_OPEN] = enabled }
    }

    suspend fun markSynced(millis: Long = System.currentTimeMillis()) {
        context.dataStore.edit { it[KEY_LAST_SYNC] = millis }
    }

    private fun Preferences.toSettings() = AppSettings(
        baseUrl = this[KEY_BASE_URL] ?: AppSettings.DEFAULT_BASE_URL,
        apiToken = this[KEY_TOKEN]?.takeIf { it.isNotEmpty() }?.let { cipher.decrypt(it) }.orEmpty(),
        refreshOnOpen = this[KEY_REFRESH_ON_OPEN] ?: true,
        lastSyncMillis = this[KEY_LAST_SYNC] ?: 0L,
    )

    companion object {
        private val KEY_BASE_URL = stringPreferencesKey("base_url")
        private val KEY_TOKEN = stringPreferencesKey("api_token_encrypted")
        private val KEY_REFRESH_ON_OPEN = booleanPreferencesKey("refresh_on_open")
        private val KEY_LAST_SYNC = longPreferencesKey("last_sync_millis")

        /** Trims whitespace and trailing slashes; adds http:// when no scheme was typed. */
        fun normalizeBaseUrl(input: String): String {
            var url = input.trim().trimEnd('/')
            if (url.isNotEmpty() && !url.contains("://")) url = "http://$url"
            return url
        }
    }
}
