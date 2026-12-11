package io.github.tippienl.alcompanion.ui.importer

import android.content.ContentResolver
import android.net.Uri
import android.provider.OpenableColumns
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.ImportHistoryEntry
import io.github.tippienl.alcompanion.data.api.ImportOptions
import io.github.tippienl.alcompanion.data.api.ImportResult
import io.github.tippienl.alcompanion.data.api.ImportRow
import io.github.tippienl.alcompanion.ui.common.BusyRow
import io.github.tippienl.alcompanion.ui.common.ConfirmDialog
import io.github.tippienl.alcompanion.ui.common.ErrorBox
import io.github.tippienl.alcompanion.ui.common.InfoRow
import io.github.tippienl.alcompanion.ui.common.LoadState
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.SingleChoiceChips
import io.github.tippienl.alcompanion.ui.common.SwitchRow
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.formatBytes
import io.github.tippienl.alcompanion.ui.common.formatTimestamp
import io.github.tippienl.alcompanion.ui.common.humanize
import io.github.tippienl.alcompanion.ui.common.toErrorState
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import io.github.tippienl.alcompanion.ui.ships.displayText
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.ByteArrayOutputStream
import java.io.IOException

/** The backend's default import limit (security.max_import_bytes). */
private const val MAX_IMPORT_BYTES = 10L * 1024 * 1024

data class PickedFile(val name: String, val bytes: ByteArray, val isCsv: Boolean) {
    override fun equals(other: Any?) = other is PickedFile && other.name == name && other.bytes.contentEquals(bytes)
    override fun hashCode() = 31 * name.hashCode() + bytes.contentHashCode()
}

data class ImportState(
    val file: PickedFile? = null,
    val csvType: String = "ships",
    val mode: String = "merge",
    val onDuplicate: String = "update",
    val strict: Boolean = false,
    val busy: String? = null,
    val preview: ImportResult? = null,
    val result: ImportResult? = null,
    val error: LoadState.Error? = null,
    val history: LoadState<List<ImportHistoryEntry>> = LoadState.Loading,
)

class ImportViewModel(private val container: AppContainer) : ViewModel() {
    private val _state = MutableStateFlow(ImportState())
    val state: StateFlow<ImportState> = _state.asStateFlow()

    init {
        loadHistory()
    }

    fun loadHistory() {
        viewModelScope.launch {
            _state.update { it.copy(history = LoadState.Loading) }
            val history = try {
                LoadState.Ready(container.api.importHistory())
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                e.toErrorState()
            }
            _state.update { it.copy(history = history) }
        }
    }

    fun pickFile(resolver: ContentResolver, uri: Uri) {
        viewModelScope.launch {
            _state.update { it.copy(busy = "Reading file…", error = null, preview = null, result = null) }
            try {
                val file = withContext(Dispatchers.IO) { readFile(resolver, uri) }
                _state.update { it.copy(file = file, busy = null) }
                preview()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(busy = null, file = null, error = LoadState.Error(e.message ?: "Could not read the file.")) }
            }
        }
    }

    /** Options changed: the old preview no longer applies. */
    fun setOptions(change: (ImportState) -> ImportState) = _state.update { change(it).copy(preview = null, result = null, error = null) }

    /** Dry run: the backend runs the real import in a transaction and rolls it back. */
    fun preview() = send(dryRun = true)

    fun confirmImport() = send(dryRun = false)

    fun reset() = _state.update { it.copy(file = null, preview = null, result = null, error = null) }

    private fun send(dryRun: Boolean) {
        val s = _state.value
        val file = s.file ?: return
        viewModelScope.launch {
            _state.update { it.copy(busy = if (dryRun) "Validating…" else "Importing…", error = null) }
            try {
                val options = ImportOptions(
                    dryRun = dryRun,
                    mode = s.mode,
                    onDuplicate = s.onDuplicate,
                    csvType = s.csvType,
                    strict = s.strict,
                    filename = file.name,
                )
                val result = container.api.importFile(file.bytes, file.isCsv, options)
                if (dryRun) {
                    _state.update { it.copy(busy = null, preview = result) }
                } else {
                    container.notifyDataChanged()
                    _state.update { it.copy(busy = null, result = result, preview = null) }
                    loadHistory()
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(busy = null, error = e.toErrorState()) }
            }
        }
    }

    private fun readFile(resolver: ContentResolver, uri: Uri): PickedFile {
        var name = "import"
        var size: Long? = null
        resolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME, OpenableColumns.SIZE), null, null, null)?.use { cursor ->
            if (cursor.moveToFirst()) {
                cursor.getString(0)?.let { name = it }
                if (!cursor.isNull(1)) size = cursor.getLong(1)
            }
        }
        size?.let { if (it > MAX_IMPORT_BYTES) throw IOException("The file is ${formatBytes(it)}; the backend accepts at most ${formatBytes(MAX_IMPORT_BYTES)}.") }

        val bytes = resolver.openInputStream(uri)?.use { input ->
            val out = ByteArrayOutputStream()
            val buffer = ByteArray(64 * 1024)
            var total = 0L
            while (true) {
                val read = input.read(buffer)
                if (read < 0) break
                total += read
                if (total > MAX_IMPORT_BYTES) throw IOException("The file is larger than ${formatBytes(MAX_IMPORT_BYTES)}.")
                out.write(buffer, 0, read)
            }
            out.toByteArray()
        } ?: throw IOException("Could not open the file.")
        if (bytes.isEmpty()) throw IOException("The file is empty.")

        return PickedFile(name, bytes, isCsv = detectCsv(name, resolver.getType(uri), bytes))
    }

    companion object {
        /** Extension first, then MIME type, then the first non-blank character ({ or [ means JSON). */
        fun detectCsv(name: String, mime: String?, bytes: ByteArray): Boolean {
            val lower = name.lowercase()
            if (lower.endsWith(".json")) return false
            if (lower.endsWith(".csv") || lower.endsWith(".tsv")) return true
            if (mime != null && "json" in mime) return false
            if (mime != null && ("csv" in mime || "comma-separated" in mime)) return true
            val head = String(bytes, 0, minOf(bytes.size, 256), Charsets.UTF_8).trimStart('﻿', ' ', '\n', '\r', '\t')
            return !(head.startsWith("{") || head.startsWith("["))
        }
    }
}

@Composable
fun ImportScreen() {
    val vm = appViewModel { ImportViewModel(it) }
    val state by vm.state.collectAsStateWithLifecycle()
    val resolver = LocalContext.current.contentResolver
    var confirmReplace by remember { mutableStateOf(false) }

    val picker = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
        if (uri != null) vm.pickFile(resolver, uri)
    }

    AppScaffold(title = "Data import") { modifier ->
        Column(
            modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            SectionCard(title = "File") {
                Text(
                    "JSON (this app's backup, or a list of ships/equipment) or CSV (ships or equipment, " +
                        "including common community spreadsheets). Nothing is saved until you confirm the preview.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                val file = state.file
                if (file != null) {
                    InfoRow("Selected", file.name)
                    InfoRow("Format", if (file.isCsv) "CSV" else "JSON")
                    InfoRow("Size", formatBytes(file.bytes.size.toLong()))
                }
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(
                        onClick = { picker.launch(arrayOf("application/json", "text/csv", "text/comma-separated-values", "text/plain", "application/octet-stream")) },
                        enabled = state.busy == null,
                    ) { Text(if (file == null) "Choose file" else "Choose another") }
                    if (file != null) TextButton(onClick = vm::reset, enabled = state.busy == null) { Text("Clear") }
                }
            }

            SectionCard(title = "Options") {
                if (state.file?.isCsv != false) {
                    Text("CSV contains", style = MaterialTheme.typography.labelLarge)
                    SingleChoiceChips(listOf("ships", "equipment"), state.csvType, { v -> vm.setOptions { it.copy(csvType = v) } })
                }
                Text("Mode", style = MaterialTheme.typography.labelLarge)
                SingleChoiceChips(listOf("merge", "replace"), state.mode, { v -> vm.setOptions { it.copy(mode = v) } })
                if (state.mode == "replace") {
                    Text(
                        "Replace deletes ALL ships, equipment and fleets before importing. Make a backup first (Settings).",
                        color = MaterialTheme.colorScheme.error,
                        style = MaterialTheme.typography.bodySmall,
                    )
                }
                Text("Existing entries", style = MaterialTheme.typography.labelLarge)
                SingleChoiceChips(listOf("update", "skip"), state.onDuplicate, { v -> vm.setOptions { it.copy(onDuplicate = v) } })
                SwitchRow("Strict", state.strict, { v -> vm.setOptions { it.copy(strict = v) } }, "Any invalid row cancels the whole import")
                if (state.file != null && state.preview == null && state.busy == null) {
                    OutlinedButton(onClick = vm::preview) { Text("Preview") }
                }
            }

            state.busy?.let { BusyRow(it) }
            state.error?.let { ErrorBox(it.message, it.details) }

            state.preview?.let { preview ->
                ResultCard("Preview", preview)
                val canImport = preview.totals.created + preview.totals.updated > 0 || state.mode == "replace"
                Button(
                    onClick = { if (state.mode == "replace") confirmReplace = true else vm.confirmImport() },
                    enabled = state.busy == null && canImport && preview.status != "failed",
                    modifier = Modifier.fillMaxWidth(),
                ) { Text(if (canImport) "Import now" else "Nothing to import") }
            }
            state.result?.let { ResultCard("Import result", it) }

            HistoryCard(state.history, vm::loadHistory)
        }
    }

    if (confirmReplace) {
        ConfirmDialog(
            title = "Replace everything?",
            text = "All ships, equipment and fleets on the backend are deleted and replaced by this file. This cannot be undone without a backup.",
            confirmLabel = "Replace",
            destructive = true,
            onConfirm = { confirmReplace = false; vm.confirmImport() },
            onDismiss = { confirmReplace = false },
        )
    }
}

@Composable
private fun ResultCard(title: String, result: ImportResult) {
    val ok = Color(0xFF4CD08A)
    SectionCard(title = title) {
        InfoRow("Status", humanize(result.status), if (result.status == "completed") ok else MaterialTheme.colorScheme.tertiary)
        result.message?.let { Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall) }
        InfoRow("Content", "${result.format.uppercase()} · ${humanize(result.entityType)} · ${result.mode}")
        if (result.includeUnowned == true) InfoRow("Not-owned ships", "included")
        result.previouslyImported?.let {
            Text(
                "This exact file was imported before (${formatTimestamp(it.importedAt)}). Importing again is harmless with \"update\" but usually unnecessary.",
                color = MaterialTheme.colorScheme.tertiary,
                style = MaterialTheme.typography.bodySmall,
            )
        }
        val t = result.totals
        InfoRow("Rows", t.rows.toString())
        InfoRow("New", t.created.toString(), ok)
        InfoRow("Updated", t.updated.toString(), MaterialTheme.colorScheme.secondary)
        InfoRow("Unchanged", t.unchanged.toString())
        InfoRow("Skipped", t.skipped.toString())
        InfoRow("Errors", t.errors.toString(), if (t.errors > 0) MaterialTheme.colorScheme.error else Color.Unspecified)

        if (result.warnings.isNotEmpty()) {
            Text("Warnings", style = MaterialTheme.typography.labelLarge, modifier = Modifier.padding(top = 8.dp))
            result.warnings.forEach { Text("• $it", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.tertiary) }
        }
        if (result.errors.isNotEmpty()) {
            Text("Errors", style = MaterialTheme.typography.labelLarge, modifier = Modifier.padding(top = 8.dp))
            result.errors.take(50).forEach { e ->
                Text(
                    "Row ${e.row}${e.name?.let { " ($it)" } ?: ""}: ${e.messages.joinToString("; ")}",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.error,
                )
            }
            if (result.errors.size > 50) Text("… ${result.errors.size - 50} more", style = MaterialTheme.typography.bodySmall)
        }
        val changed = result.rows.filter { it.action != "unchanged" && it.action != "error" }
        if (changed.isNotEmpty()) {
            Text("Changes", style = MaterialTheme.typography.labelLarge, modifier = Modifier.padding(top = 8.dp))
            changed.take(100).forEach { RowChange(it) }
            if (changed.size > 100 || result.rowsTruncated) {
                Text("Only the first rows are listed.", style = MaterialTheme.typography.bodySmall)
            }
        }
    }
}

@Composable
private fun RowChange(row: ImportRow) {
    Column(Modifier.padding(vertical = 4.dp)) {
        Row {
            Text(row.name ?: "Row ${row.row}", Modifier.weight(1f), fontWeight = FontWeight.SemiBold)
            Text(
                humanize(row.action),
                color = when (row.action) {
                    "create" -> Color(0xFF4CD08A)
                    "update" -> MaterialTheme.colorScheme.secondary
                    "skip" -> MaterialTheme.colorScheme.onSurfaceVariant
                    "error" -> MaterialTheme.colorScheme.error
                    else -> MaterialTheme.colorScheme.tertiary
                },
            )
        }
        row.changes.orEmpty().forEach { (field, change) ->
            Text(
                "$field: ${change.from.displayText().ifEmpty { "–" }} → ${change.to.displayText().ifEmpty { "–" }}",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        row.messages.forEach {
            Text(
                it,
                style = MaterialTheme.typography.bodySmall,
                color = if (row.action == "error") MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.tertiary,
            )
        }
        HorizontalDivider(Modifier.padding(top = 4.dp))
    }
}

@Composable
private fun HistoryCard(history: LoadState<List<ImportHistoryEntry>>, onReload: () -> Unit) {
    SectionCard(title = "Import history", trailing = { TextButton(onClick = onReload) { Text("Reload") } }) {
        when (history) {
            LoadState.Loading -> BusyRow("Loading…")
            is LoadState.Error -> Text(history.message, color = MaterialTheme.colorScheme.error)
            is LoadState.Ready -> if (history.value.isEmpty()) {
                Text("No imports yet.", color = MaterialTheme.colorScheme.onSurfaceVariant)
            } else {
                history.value.forEach { entry ->
                    Column(Modifier.fillMaxWidth().padding(vertical = 4.dp)) {
                        Row {
                            Text(entry.filename ?: "${entry.format.uppercase()} import", Modifier.weight(1f), fontWeight = FontWeight.SemiBold)
                            Text(humanize(entry.status), color = if (entry.status == "completed") Color(0xFF4CD08A) else MaterialTheme.colorScheme.tertiary)
                        }
                        Text(
                            "${formatTimestamp(entry.createdAt)} · ${entry.entityType} · ${entry.mode} · " +
                                "${entry.created} new, ${entry.updated} updated, ${entry.errors} errors",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
            }
        }
    }
}
