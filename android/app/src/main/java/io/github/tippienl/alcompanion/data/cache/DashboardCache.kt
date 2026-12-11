package io.github.tippienl.alcompanion.data.cache

import android.content.Context
import io.github.tippienl.alcompanion.data.api.ApiClient
import io.github.tippienl.alcompanion.data.api.CollectionStats
import io.github.tippienl.alcompanion.data.api.SyncStatus
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import java.io.File

/** The last dashboard data loaded from the backend. */
@Serializable
data class DashboardSnapshot(
    val stats: CollectionStats,
    val sync: SyncStatus? = null,
    val savedAtMillis: Long,
)

/**
 * Keeps the last successful dashboard load on disk, so the app still shows
 * numbers when the backend is unreachable (KSWEB stopped, phone rebooted).
 * Only aggregate counts are stored; no token or connection data.
 */
class DashboardCache(context: Context) {
    private val file = File(context.applicationContext.filesDir, "dashboard_cache.json")

    suspend fun load(): DashboardSnapshot? = withContext(Dispatchers.IO) {
        if (!file.exists()) return@withContext null
        // A corrupt or outdated file is simply ignored.
        runCatching { ApiClient.JSON.decodeFromString(DashboardSnapshot.serializer(), file.readText()) }.getOrNull()
    }

    suspend fun save(snapshot: DashboardSnapshot) = withContext(Dispatchers.IO) {
        val tmp = File(file.parentFile, file.name + ".tmp")
        tmp.writeText(ApiClient.JSON.encodeToString(DashboardSnapshot.serializer(), snapshot))
        if (!tmp.renameTo(file)) {
            file.delete()
            tmp.renameTo(file)
        }
    }

    suspend fun clear() = withContext(Dispatchers.IO) {
        file.delete()
        Unit
    }
}
