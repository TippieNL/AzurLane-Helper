package io.github.tippienl.alcompanion.ui.settings

import android.content.ContentResolver
import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.TextObfuscationMode
import androidx.compose.foundation.text.input.clearText
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedSecureTextField
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.BuildConfig
import io.github.tippienl.alcompanion.data.api.ApiException
import io.github.tippienl.alcompanion.data.api.Health
import io.github.tippienl.alcompanion.data.api.SyncStatus
import io.github.tippienl.alcompanion.data.api.SystemInfo
import io.github.tippienl.alcompanion.data.settings.SettingsStore
import io.github.tippienl.alcompanion.ui.common.BusyRow
import io.github.tippienl.alcompanion.ui.common.ConfirmDialog
import io.github.tippienl.alcompanion.ui.common.ErrorBox
import io.github.tippienl.alcompanion.ui.common.InfoRow
import io.github.tippienl.alcompanion.ui.common.LoadState
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.SwitchRow
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.formatBytes
import io.github.tippienl.alcompanion.ui.common.formatMillis
import io.github.tippienl.alcompanion.ui.common.formatTimestamp
import io.github.tippienl.alcompanion.ui.common.toErrorState
import io.github.tippienl.alcompanion.ui.common.userMessage
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.IOException
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter

/** What the connection test found. */
data class ConnectionReport(
    val health: Health,
    val sync: SyncStatus?,
    /** Message when the token was rejected or lacks the read scope. */
    val authProblem: String?,
)

data class DatabaseStatus(
    val health: Health?,
    /** Only available with an admin token. */
    val info: SystemInfo?,
    val infoNote: String?,
)

data class SettingsState(
    val baseUrl: String = "",
    val token: String = "",
    val tokenSaved: Boolean = false,
    val refreshOnOpen: Boolean = true,
    val lastSyncMillis: Long = 0L,
    val dirty: Boolean = false,
    val busy: String? = null,
    val test: LoadState<ConnectionReport>? = null,
    /** A URL where the API does answer, found after the saved one gave a web server 404. */
    val suggestedUrl: String? = null,
    val database: LoadState<DatabaseStatus>? = null,
    val message: String? = null,
    val error: LoadState.Error? = null,
)

class SettingsViewModel(private val container: AppContainer) : ViewModel() {
    private val _state = MutableStateFlow(SettingsState())
    val state: StateFlow<SettingsState> = _state.asStateFlow()

    init {
        viewModelScope.launch {
            val s = container.settingsStore.current()
            _state.update {
                it.copy(
                    baseUrl = s.baseUrl,
                    // The saved token is never shown again; an empty field keeps it.
                    token = "",
                    tokenSaved = s.apiToken.isNotBlank(),
                    refreshOnOpen = s.refreshOnOpen,
                    lastSyncMillis = s.lastSyncMillis,
                )
            }
        }
    }

    fun setBaseUrl(value: String) = _state.update { it.copy(baseUrl = value.trim(), dirty = true, test = null, suggestedUrl = null) }
    fun setToken(value: String) {
        // The field reports its initial empty value too; that is not an edit.
        if (value.trim() == _state.value.token) return
        _state.update { it.copy(token = value.trim(), dirty = true, test = null) }
    }
    fun messageShown() = _state.update { it.copy(message = null) }

    /** Checks the input before saving; returns an error or null. */
    private fun validate(baseUrl: String, token: String): String? {
        val url = SettingsStore.normalizeBaseUrl(baseUrl)
        val parsed = runCatching { Uri.parse(url) }.getOrNull()
        return when {
            url.isEmpty() -> "Enter the backend URL."
            parsed?.scheme !in setOf("http", "https") || parsed?.host.isNullOrBlank() -> "The URL must look like http://127.0.0.1:8080/azurlane or https://your-host/azurlane."
            token.isNotEmpty() && !TOKEN_PATTERN.matches(token) -> "API tokens look like alc_ followed by 48 hex characters."
            else -> null
        }
    }

    fun save(andTest: Boolean = true) {
        val s = _state.value
        validate(s.baseUrl, s.token)?.let { problem ->
            _state.update { it.copy(error = LoadState.Error(problem)) }
            return
        }
        viewModelScope.launch {
            val token = s.token.ifEmpty { container.settingsStore.current().apiToken }
            container.settingsStore.saveConnection(s.baseUrl, token)
            container.clearCaches()
            val saved = container.settingsStore.current()
            _state.update {
                it.copy(baseUrl = saved.baseUrl, token = "", tokenSaved = saved.apiToken.isNotBlank(), dirty = false, error = null, message = "Settings saved")
            }
            // Screens reload with the new connection.
            container.notifyDataChanged()
            if (andTest) testConnection()
        }
    }

    fun testConnection() {
        viewModelScope.launch {
            _state.update { it.copy(test = LoadState.Loading, error = null, suggestedUrl = null) }
            var suggestion: String? = null
            val result = try {
                val health = container.api.health()
                var authProblem: String? = null
                val sync = try {
                    container.api.syncStatus()
                } catch (e: ApiException.Http) {
                    authProblem = e.userMessage()
                    null
                } catch (e: ApiException.NotConfigured) {
                    authProblem = e.userMessage()
                    null
                }
                LoadState.Ready(ConnectionReport(health, sync, authProblem))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                if (e is ApiException.Http && e.code == "http_404") suggestion = indexPhpFallback()
                e.toErrorState()
            }
            _state.update { it.copy(test = result, suggestedUrl = suggestion) }
        }
    }

    /**
     * A web server 404 for /api/health usually means the server ignores the
     * backend's .htaccess (no URL rewriting). The front controller still answers
     * at …/index.php/api/…, so offer that URL when it works.
     */
    private suspend fun indexPhpFallback(): String? {
        val base = container.settingsStore.current().baseUrl.trimEnd('/')
        if (base.isEmpty() || base.endsWith("/index.php")) return null
        val candidate = "$base/index.php"
        return candidate.takeIf { container.apiClient.answersAt(it) }
    }

    fun useSuggestedUrl() {
        val url = _state.value.suggestedUrl ?: return
        _state.update { it.copy(baseUrl = url, suggestedUrl = null, dirty = true) }
        save()
    }

    fun setRefreshOnOpen(enabled: Boolean) {
        _state.update { it.copy(refreshOnOpen = enabled) }
        viewModelScope.launch { container.settingsStore.setRefreshOnOpen(enabled) }
    }

    fun clearCache() {
        viewModelScope.launch {
            container.dashboardCache.clear()
            container.clearCaches()
            _state.update { it.copy(message = "Cached data cleared") }
        }
    }

    fun loadDatabaseStatus() {
        viewModelScope.launch {
            _state.update { it.copy(database = LoadState.Loading) }
            val result = try {
                val health = container.api.health()
                val (info, note) = try {
                    container.api.systemInfo() to null
                } catch (e: ApiException.Http) {
                    null to if (e.status == 403) "Table sizes need an admin token; this token can only see the health check." else e.userMessage()
                }
                LoadState.Ready(DatabaseStatus(health, info, note))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                e.toErrorState()
            }
            _state.update { it.copy(database = result) }
        }
    }

    fun syncReference(force: Boolean) = runBusy("Downloading reference data… this can take a minute") {
        val result = container.api.syncReference(force)
        container.clearCaches()
        container.notifyDataChanged()
        when (result.status) {
            "up_to_date" -> "Reference data is already up to date (${result.ships ?: 0} ships)."
            else -> "Reference data: ${result.created} new, ${result.updated} updated, ${result.removed} removed; " +
                "${result.personalShipsLinked} of your ships newly linked."
        }
    }

    fun writeBackup(resolver: ContentResolver, uri: Uri) = runBusy("Creating backup…") {
        val bytes = container.api.backupFile()
        withContext(Dispatchers.IO) {
            val out = resolver.openOutputStream(uri, "wt") ?: throw IOException("Could not open the backup file for writing.")
            out.use { it.write(bytes) }
        }
        "Backup saved (${formatBytes(bytes.size.toLong())})."
    }

    private fun runBusy(label: String, action: suspend () -> String) {
        viewModelScope.launch {
            _state.update { it.copy(busy = label, error = null) }
            try {
                val message = action()
                _state.update { it.copy(busy = null, message = message) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(busy = null, error = e.toErrorState()) }
            }
        }
    }

    companion object {
        private val TOKEN_PATTERN = Regex("^alc_[0-9a-f]{48}$")
    }
}

@Composable
fun SettingsScreen() {
    val vm = appViewModel { SettingsViewModel(it) }
    val state by vm.state.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val resolver = LocalContext.current.contentResolver
    var showToken by remember { mutableStateOf(false) }
    val tokenField = rememberTextFieldState()

    // Field -> ViewModel; and the ViewModel empties the field after a save.
    LaunchedEffect(tokenField) { snapshotFlow { tokenField.text.toString() }.collect(vm::setToken) }
    LaunchedEffect(state.token) { if (state.token.isEmpty() && tokenField.text.isNotEmpty()) tokenField.clearText() }
    var confirmSync by remember { mutableStateOf(false) }

    val backupLauncher = rememberLauncherForActivityResult(ActivityResultContracts.CreateDocument("application/json")) { uri ->
        if (uri != null) vm.writeBackup(resolver, uri)
    }

    LaunchedEffect(state.message) {
        state.message?.let {
            snackbar.showSnackbar(it)
            vm.messageShown()
        }
    }

    AppScaffold(title = "Settings", snackbar = snackbar) { modifier ->
        Column(
            modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            SectionCard(title = "Backend connection") {
                OutlinedTextField(
                    value = state.baseUrl,
                    onValueChange = vm::setBaseUrl,
                    label = { Text("Backend URL") },
                    placeholder = { Text("http://127.0.0.1:8080/azurlane") },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
                    supportingText = { Text("Plain http only works for 127.0.0.1/localhost (KSWEB on this phone). Use https for anything else.") },
                    modifier = Modifier.fillMaxWidth(),
                )
                OutlinedSecureTextField(
                    state = tokenField,
                    label = { Text("API token") },
                    placeholder = { Text(if (state.tokenSaved) "Saved — leave empty to keep it" else "alc_…") },
                    textObfuscationMode = if (showToken) TextObfuscationMode.Visible else TextObfuscationMode.RevealLastTyped,
                    trailingIcon = { TextButton(onClick = { showToken = !showToken }) { Text(if (showToken) "Hide" else "Show") } },
                    supportingText = { Text("Stored encrypted with the Android Keystore. A write token is needed for edits and imports.") },
                    modifier = Modifier.fillMaxWidth(),
                )
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(onClick = { vm.save() }, enabled = state.busy == null) { Text(if (state.dirty) "Save & test" else "Save") }
                    OutlinedButton(onClick = vm::testConnection, enabled = state.busy == null && !state.dirty) { Text("Test connection") }
                }
                ConnectionTestResult(state.test)
                state.suggestedUrl?.let { url ->
                    IndexPhpSuggestion(url, enabled = state.busy == null, onUse = vm::useSuggestedUrl)
                }
            }

            SectionCard(title = "Synchronisation") {
                SwitchRow(
                    "Refresh on open",
                    state.refreshOnOpen,
                    vm::setRefreshOnOpen,
                    "Reload the dashboard from the backend every time the app starts. Off: show the saved numbers until you tap refresh.",
                )
                InfoRow("Last successful load", formatMillis(state.lastSyncMillis))
                TextButton(onClick = vm::clearCache) { Text("Clear cached dashboard data") }
            }

            SectionCard(title = "Reference data") {
                Text(
                    "Ship names, stats, skills and portraits come from the community Lycoris-AzurAPI data set (GPL-3.0), " +
                        "downloaded by the backend. It is not official game data. Requires an admin token.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedButton(onClick = { vm.syncReference(force = false) }, enabled = state.busy == null) { Text("Update") }
                    TextButton(onClick = { confirmSync = true }, enabled = state.busy == null) { Text("Force full download") }
                }
            }

            SectionCard(title = "Backup") {
                Text(
                    "Saves the whole collection (ships, equipment, loadouts, fleets) as JSON. Restore it with Data import → mode Replace.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                OutlinedButton(
                    onClick = {
                        val stamp = LocalDateTime.now().format(DateTimeFormatter.ofPattern("yyyyMMdd-HHmmss"))
                        backupLauncher.launch("azurlane-companion-$stamp.json")
                    },
                    enabled = state.busy == null,
                ) { Text("Create backup") }
            }

            SectionCard(title = "Database status", trailing = {
                TextButton(onClick = vm::loadDatabaseStatus, enabled = state.busy == null) { Text("Check") }
            }) {
                DatabaseStatusContent(state.database)
            }

            state.busy?.let { BusyRow(it) }
            state.error?.let { ErrorBox(it.message, it.details) }

            SectionCard(title = "About") {
                InfoRow("App version", "${BuildConfig.VERSION_NAME} (${BuildConfig.VERSION_CODE})")
                Text(
                    "Azur Lane Companion is an unofficial fan tool. It never reads or changes the game itself; all data is what you enter or import.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
    }

    if (confirmSync) {
        ConfirmDialog(
            title = "Force full download?",
            text = "Re-downloads the complete reference catalogue even if it has not changed (several MB on the backend).",
            confirmLabel = "Download",
            onConfirm = { confirmSync = false; vm.syncReference(force = true) },
            onDismiss = { confirmSync = false },
        )
    }
}

@Composable
private fun IndexPhpSuggestion(url: String, enabled: Boolean, onUse: () -> Unit) {
    Surface(color = MaterialTheme.colorScheme.secondaryContainer, shape = MaterialTheme.shapes.medium) {
        Column(Modifier.fillMaxWidth().padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text("The API does answer at", style = MaterialTheme.typography.labelMedium)
            Text(url, style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.SemiBold)
            Text(
                "The web server ignores the backend's .htaccess file, so short /api/… addresses don't work. " +
                    "This URL works without it. The .htaccess protection rules are off too: before making the " +
                    "server reachable from other devices, enable mod_rewrite and AllowOverride All in KSWEB's " +
                    "Apache settings (docs/installation-ksweb.md, step 3).",
                style = MaterialTheme.typography.bodySmall,
            )
            Button(onClick = onUse, enabled = enabled) { Text("Use this URL") }
        }
    }
}

@Composable
private fun ConnectionTestResult(test: LoadState<ConnectionReport>?) {
    when (test) {
        null -> Unit
        LoadState.Loading -> BusyRow("Testing…")
        is LoadState.Error -> ErrorBox(test.message, test.details)
        is LoadState.Ready -> {
            val report = test.value
            val good = Color(0xFF4CD08A)
            InfoRow("Backend", "${report.health.service ?: "online"} ${report.health.version.orEmpty()}".trim(), good)
            InfoRow(
                "Database",
                report.health.database?.let { "${it.status}${it.latencyMs?.let { ms -> ", $ms ms" } ?: ""}" } ?: "unknown",
                if (report.health.database?.status == "ok") good else MaterialTheme.colorScheme.error,
            )
            if (report.authProblem != null) {
                ErrorBox("Token problem", listOf(report.authProblem))
            } else {
                InfoRow("Token", "accepted", good)
                report.sync?.counts?.forEach { (name, count) -> InfoRow(name.replaceFirstChar { it.uppercase() }, count.toString()) }
            }
        }
    }
}

@Composable
private fun DatabaseStatusContent(state: LoadState<DatabaseStatus>?) {
    when (state) {
        null -> Text("Tap Check to query the backend.", color = MaterialTheme.colorScheme.onSurfaceVariant)
        LoadState.Loading -> BusyRow("Checking…")
        is LoadState.Error -> ErrorBox(state.message, state.details)
        is LoadState.Ready -> {
            val status = state.value
            status.health?.database?.let { db ->
                InfoRow("Connection", db.status, if (db.status == "ok") Color(0xFF4CD08A) else MaterialTheme.colorScheme.error)
                db.latencyMs?.let { InfoRow("Latency", "$it ms") }
                db.schemaVersion?.let { InfoRow("Schema version", it.toString()) }
            }
            status.info?.let { info ->
                info.database?.let { db ->
                    db.serverVersion?.let { InfoRow("Server", it) }
                    db.name?.let { InfoRow("Database", it) }
                    InfoRow("Size", formatBytes(db.sizeBytes))
                    db.tables.forEach { (table, rows) -> InfoRow(table, "$rows rows") }
                    if (db.missingTables.isNotEmpty()) {
                        ErrorBox("Missing tables — run the installer again", db.missingTables)
                    }
                }
                info.php?.version?.let { InfoRow("PHP", it) }
                info.app?.version?.let { InfoRow("Backend version", it) }
            }
            status.infoNote?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
            status.health?.time?.let { InfoRow("Server time", formatTimestamp(it)) }
        }
    }
}
