package io.github.tippienl.alcompanion.ui.dashboard

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.background
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.CollectionStats
import io.github.tippienl.alcompanion.data.api.Health
import io.github.tippienl.alcompanion.data.api.SyncStatus
import io.github.tippienl.alcompanion.data.cache.DashboardSnapshot
import io.github.tippienl.alcompanion.ui.common.InfoRow
import io.github.tippienl.alcompanion.ui.common.RarityBadge
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.StatTile
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.formatMillis
import io.github.tippienl.alcompanion.ui.common.formatTimestamp
import io.github.tippienl.alcompanion.ui.common.userMessage
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import io.github.tippienl.alcompanion.ui.theme.RarityColors
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import java.util.Locale

/** Backend reachability as shown on the dashboard. */
sealed interface Connection {
    data object Unknown : Connection
    data object NotConfigured : Connection
    data object Checking : Connection
    data class Online(val health: Health) : Connection
    data class Offline(val message: String) : Connection
}

data class DashboardState(
    val connection: Connection = Connection.Unknown,
    val snapshot: DashboardSnapshot? = null,
    /** True when [snapshot] came from the on-disk cache, not from this session. */
    val fromCache: Boolean = false,
    val lastSyncMillis: Long = 0L,
    val refreshing: Boolean = false,
    val error: String? = null,
)

class DashboardViewModel(private val container: AppContainer) : ViewModel() {
    private val _state = MutableStateFlow(DashboardState())
    val state: StateFlow<DashboardState> = _state.asStateFlow()

    init {
        viewModelScope.launch {
            val cached = container.dashboardCache.load()
            val settings = container.settingsStore.current()
            _state.update { it.copy(snapshot = cached, fromCache = cached != null, lastSyncMillis = settings.lastSyncMillis) }
            when {
                !settings.isConfigured -> _state.update { it.copy(connection = Connection.NotConfigured) }
                settings.refreshOnOpen || cached == null -> refresh()
                else -> checkConnection()
            }
        }
        // Reload after edits and imports made elsewhere in the app.
        viewModelScope.launch {
            container.dataVersion.drop(1).collect { refresh() }
        }
    }

    /** Only checks /api/health (used when refresh-on-open is off). */
    private suspend fun checkConnection() {
        _state.update { it.copy(connection = Connection.Checking) }
        val connection = runCatching { container.api.health() }
            .fold({ Connection.Online(it) }, { Connection.Offline(it.userMessage()) })
        _state.update { it.copy(connection = connection) }
    }

    fun refresh() {
        if (_state.value.refreshing) return
        viewModelScope.launch {
            val settings = container.settingsStore.current()
            if (!settings.isConfigured) {
                _state.update { it.copy(connection = Connection.NotConfigured, refreshing = false) }
                return@launch
            }
            _state.update { it.copy(refreshing = true, error = null, connection = Connection.Checking) }
            try {
                val health = container.api.health()
                _state.update { it.copy(connection = Connection.Online(health)) }
                val (stats, sync) = coroutineScope {
                    val stats = async { container.api.collectionStats() }
                    val sync = async { container.api.syncStatus() }
                    stats.await() to sync.await()
                }
                val now = System.currentTimeMillis()
                val snapshot = DashboardSnapshot(stats, sync, now)
                container.dashboardCache.save(snapshot)
                container.settingsStore.markSynced(now)
                _state.update { it.copy(snapshot = snapshot, fromCache = false, lastSyncMillis = now, refreshing = false) }
            } catch (e: Exception) {
                val message = e.userMessage()
                _state.update {
                    it.copy(
                        refreshing = false,
                        error = message,
                        connection = if (it.connection is Connection.Online) it.connection else Connection.Offline(message),
                    )
                }
            }
        }
    }
}

@Composable
fun DashboardScreen(onOpenSettings: () -> Unit, onOpenImport: () -> Unit) {
    val vm = appViewModel { DashboardViewModel(it) }
    val state by vm.state.collectAsStateWithLifecycle()

    AppScaffold(
        title = "Azur Lane Companion",
        actions = {
            IconButton(onClick = vm::refresh, enabled = !state.refreshing) {
                Icon(Icons.Filled.Refresh, contentDescription = "Refresh")
            }
        },
    ) { modifier ->
        Column(
            modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            if (state.refreshing) LinearProgressIndicator(Modifier.fillMaxWidth())
            ConnectionCard(state, onOpenSettings)

            val snapshot = state.snapshot
            if (snapshot == null) {
                if (state.connection is Connection.Online && !state.refreshing && state.error == null) {
                    Text("No data loaded yet. Tap refresh or import your collection.")
                }
                if (state.connection !is Connection.NotConfigured) {
                    OutlinedButton(onClick = onOpenImport) { Text("Import data") }
                }
            } else {
                if (state.fromCache) {
                    Text(
                        "Showing saved data from ${formatMillis(snapshot.savedAtMillis)}.",
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
                Totals(snapshot.stats)
                CompletionCard(snapshot.stats)
                RarityCard(snapshot.stats)
                SyncCard(snapshot.sync, snapshot.stats, state.lastSyncMillis)
            }
        }
    }
}

@Composable
private fun ConnectionCard(state: DashboardState, onOpenSettings: () -> Unit) {
    val (color, title, detail) = when (val c = state.connection) {
        Connection.Unknown, Connection.Checking -> Triple(MaterialTheme.colorScheme.onSurfaceVariant, "Checking backend…", null)
        Connection.NotConfigured -> Triple(MaterialTheme.colorScheme.tertiary, "Backend not configured", "Enter the backend URL and API token in Settings.")
        is Connection.Online -> {
            val db = c.health.database
            val ok = c.health.status == "ok" && db?.status == "ok"
            Triple(
                if (ok) Color(0xFF4CD08A) else MaterialTheme.colorScheme.tertiary,
                if (ok) "Backend online" else "Backend degraded (${c.health.status})",
                listOfNotNull(
                    c.health.version?.let { "API $it" },
                    db?.latencyMs?.let { "database ${db.status}, $it ms" },
                ).joinToString(" · "),
            )
        }
        is Connection.Offline -> Triple(MaterialTheme.colorScheme.error, "Backend unreachable", c.message)
    }
    SectionCard(title = "Backend connection") {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Spacer(Modifier.size(12.dp).background(color, CircleShape))
            Text(title, fontWeight = FontWeight.SemiBold, modifier = Modifier.padding(start = 10.dp))
        }
        if (!detail.isNullOrBlank()) {
            Text(detail, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        val errorOnly = state.error
        if (errorOnly != null && state.connection is Connection.Online) {
            Text(errorOnly, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error)
        }
        if (state.connection is Connection.NotConfigured || state.connection is Connection.Offline) {
            Button(onClick = onOpenSettings) { Text("Open settings") }
        }
    }
}

@Composable
private fun Totals(stats: CollectionStats) {
    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        StatTile(
            "Ships owned", stats.ships.owned.toString(), Modifier.weight(1f),
            sub = stats.ships.averageLevel?.let { "avg. level ${"%.0f".format(Locale.getDefault(), it)}" },
        )
        StatTile(
            "Equipment", stats.equipment.total.toString(), Modifier.weight(1f),
            sub = "${stats.equipment.stacks} stacks · ${stats.equipment.equipped} equipped",
        )
    }
    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        StatTile("Fleets", stats.fleets.count.toString(), Modifier.weight(1f))
        StatTile(
            "Completion",
            stats.collection.completionPercent?.let { "%.1f%%".format(Locale.getDefault(), it) } ?: "–",
            Modifier.weight(1f),
            sub = "${stats.collection.ownedReferenceShips} / ${stats.collection.referenceShips}",
        )
    }
}

@Composable
private fun CompletionCard(stats: CollectionStats) {
    val completion = stats.collection
    SectionCard(title = "Collection") {
        val percent = completion.completionPercent
        if (percent == null) {
            Text(
                completion.note ?: "Download the reference catalogue in Settings to see completion.",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        } else {
            LinearProgressIndicator(
                progress = { (percent / 100.0).toFloat().coerceIn(0f, 1f) },
                modifier = Modifier.fillMaxWidth().height(8.dp),
            )
            Text("${completion.missingShips} ships missing", style = MaterialTheme.typography.bodySmall)
            completion.byFaction.sortedByDescending { it.total }.forEach { faction ->
                Column {
                    Row {
                        Text(faction.faction, Modifier.weight(1f), style = MaterialTheme.typography.bodyMedium)
                        Text("${faction.owned}/${faction.total}", style = MaterialTheme.typography.bodyMedium)
                    }
                    LinearProgressIndicator(
                        progress = { (faction.percent / 100.0).toFloat().coerceIn(0f, 1f) },
                        modifier = Modifier.fillMaxWidth().padding(top = 2.dp),
                        color = MaterialTheme.colorScheme.secondary,
                    )
                }
            }
        }
        InfoRow("Level 120+", stats.ships.level120Plus.toString())
        InfoRow("Max limit break", stats.ships.maxLimitBreak.toString())
        InfoRow("Retrofitted", stats.ships.retrofitted.toString())
        InfoRow("Oathed", stats.ships.oathed.toString())
        if (stats.ships.unidentified > 0) {
            InfoRow("Not in reference data", stats.ships.unidentified.toString(), MaterialTheme.colorScheme.tertiary)
        }
    }
}

@Composable
private fun RarityCard(stats: CollectionStats) {
    if (stats.ships.byRarity.isEmpty()) return
    SectionCard(title = "Ships by rarity") {
        stats.ships.byRarity.entries.sortedByDescending { it.value }.forEach { (rarity, count) ->
            Row(verticalAlignment = Alignment.CenterVertically) {
                RarityBadge(rarity, Modifier.weight(1f, fill = false))
                Spacer(Modifier.weight(1f))
                Text(count.toString(), color = RarityColors.of(rarity), fontWeight = FontWeight.Bold)
            }
        }
    }
}

@Composable
private fun SyncCard(sync: SyncStatus?, stats: CollectionStats, lastSyncMillis: Long) {
    SectionCard(title = "Synchronisation") {
        InfoRow("Last loaded by this app", formatMillis(lastSyncMillis))
        InfoRow("Last data change", formatTimestamp(sync?.lastDataChange ?: stats.lastUpdated))
        sync?.lastImport?.let { InfoRow("Last import", "${formatTimestamp(it.createdAt)} (${it.status})") }
        sync?.reference?.let { ref ->
            InfoRow("Reference ships", ref.ships.toString())
            InfoRow("Reference updated", formatTimestamp(ref.lastSyncedAt))
        }
    }
}
