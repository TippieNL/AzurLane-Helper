package io.github.tippienl.alcompanion.ui.equipment

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.Enums
import io.github.tippienl.alcompanion.data.api.Equipment
import io.github.tippienl.alcompanion.data.api.EquippedOn
import io.github.tippienl.alcompanion.data.api.Limits
import io.github.tippienl.alcompanion.ui.common.BusyRow
import io.github.tippienl.alcompanion.ui.common.ConfirmDialog
import io.github.tippienl.alcompanion.ui.common.DropdownField
import io.github.tippienl.alcompanion.ui.common.ErrorBox
import io.github.tippienl.alcompanion.ui.common.ErrorPanel
import io.github.tippienl.alcompanion.ui.common.InfoRow
import io.github.tippienl.alcompanion.ui.common.IntField
import io.github.tippienl.alcompanion.ui.common.LoadState
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.humanize
import io.github.tippienl.alcompanion.ui.common.toErrorState
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import io.github.tippienl.alcompanion.ui.ships.displayText
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put

data class EquipmentForm(
    val name: String = "",
    val type: String = "",
    val rarity: String = "",
    val enhancement: String = "0",
    val quantity: String = "1",
    /** One "key: value" pair per line, e.g. "firepower: 25". */
    val stats: String = "",
    val notes: String = "",
) {
    fun validate(limits: Limits, equippedCount: Int): List<String> = buildList {
        if (name.isBlank()) add("Name is required.")
        if (name.length > 120) add("Name is at most 120 characters.")
        if (type.isBlank()) add("Type is required.")
        if (rarity.isBlank()) add("Rarity is required.")
        val enh = enhancement.toIntOrNull()
        if (enh == null || enh !in 0..limits.maxEnhancement) add("Enhancement must be 0–${limits.maxEnhancement}.")
        val qty = quantity.toIntOrNull()
        if (qty == null || qty !in 0..100_000) {
            add("Quantity must be 0–100000.")
        } else if (qty < equippedCount) {
            add("Quantity can't be lower than the $equippedCount copies currently equipped.")
        }
        runCatching { parseStats(stats) }.onFailure { add(it.message ?: "Invalid stats.") }
        if (notes.length > 500) add("Notes are at most 500 characters.")
    }

    fun toPayload(): JsonObject = buildJsonObject {
        put("name", name.trim())
        put("type", type)
        put("rarity", rarity)
        put("enhancement_level", enhancement.toInt())
        put("quantity", quantity.toInt())
        put("stats", parseStats(stats) ?: JsonNull)
        put("notes", notes.trim().ifEmpty { null })
    }

    companion object {
        fun from(item: Equipment) = EquipmentForm(
            name = item.name,
            type = item.type,
            rarity = item.rarity,
            enhancement = item.enhancementLevel.toString(),
            quantity = item.quantity.toString(),
            stats = item.stats?.entries?.joinToString("\n") { (k, v) -> "$k: ${v.displayText()}" }.orEmpty(),
            notes = item.notes.orEmpty(),
        )

        /** Parses "key: value" lines; numbers stay numbers. Empty text means no stats (null). */
        fun parseStats(text: String): JsonObject? {
            val lines = text.lines().map { it.trim() }.filter { it.isNotEmpty() }
            if (lines.isEmpty()) return null
            require(lines.size <= 50) { "At most 50 stats." }
            val map = linkedMapOf<String, JsonPrimitive>()
            lines.forEach { line ->
                val sep = line.indexOfFirst { it == ':' || it == '=' }
                require(sep > 0) { "Stat line \"$line\" needs the form key: value." }
                val key = line.substring(0, sep).trim()
                val raw = line.substring(sep + 1).trim()
                require(key.length <= 40) { "Stat name \"$key\" is too long." }
                val number = raw.toLongOrNull() ?: raw.toDoubleOrNull()
                map[key] = if (number != null) JsonPrimitive(number) else JsonPrimitive(raw)
            }
            return JsonObject(map)
        }
    }
}

data class EquipmentEditState(
    val load: LoadState<Unit> = LoadState.Loading,
    val form: EquipmentForm = EquipmentForm(),
    val item: Equipment? = null,
    val enums: Enums? = null,
    val saving: Boolean = false,
    val error: LoadState.Error? = null,
    val done: Boolean = false,
)

class EquipmentEditViewModel(private val container: AppContainer, private val id: Long) : ViewModel() {
    private val _state = MutableStateFlow(EquipmentEditState())
    val state: StateFlow<EquipmentEditState> = _state.asStateFlow()
    val isNew: Boolean get() = id == 0L

    init {
        load()
    }

    fun load() {
        viewModelScope.launch {
            _state.update { it.copy(load = LoadState.Loading) }
            try {
                val enums = container.enums()
                val item = if (isNew) null else container.api.equipmentItem(id)
                _state.update {
                    it.copy(load = LoadState.Ready(Unit), enums = enums, item = item, form = item?.let(EquipmentForm::from) ?: EquipmentForm())
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(load = e.toErrorState()) }
            }
        }
    }

    fun edit(change: (EquipmentForm) -> EquipmentForm) = _state.update { it.copy(form = change(it.form), error = null) }

    fun save() {
        val s = _state.value
        val problems = s.form.validate(s.enums?.limits ?: Limits(), s.item?.equippedCount ?: 0)
        if (problems.isNotEmpty()) {
            _state.update { it.copy(error = LoadState.Error("Please fix these fields:", problems)) }
            return
        }
        perform { if (isNew) container.api.createEquipment(s.form.toPayload()) else container.api.updateEquipment(id, s.form.toPayload()) }
    }

    fun delete() = perform { container.api.deleteEquipment(id) }

    private fun perform(action: suspend () -> Unit) {
        viewModelScope.launch {
            _state.update { it.copy(saving = true, error = null) }
            try {
                action()
                container.notifyDataChanged()
                _state.update { it.copy(saving = false, done = true) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(saving = false, error = e.toErrorState()) }
            }
        }
    }
}

@Composable
fun EquipmentEditScreen(equipmentId: Long, onDone: () -> Unit, onOpenShip: (Long) -> Unit) {
    val vm = appViewModel(key = "equipment-$equipmentId") { EquipmentEditViewModel(it, equipmentId) }
    val state by vm.state.collectAsStateWithLifecycle()
    var confirmDelete by remember { mutableStateOf(false) }

    LaunchedEffect(state.done) { if (state.done) onDone() }

    AppScaffold(
        title = if (vm.isNew) "Add equipment" else state.item?.name ?: "Equipment",
        onBack = onDone,
        actions = {
            if (!vm.isNew && state.item != null) {
                IconButton(onClick = { confirmDelete = true }, enabled = !state.saving) {
                    Icon(Icons.Filled.Delete, contentDescription = "Delete equipment")
                }
            }
        },
    ) { modifier ->
        when (val load = state.load) {
            LoadState.Loading -> BusyRow("Loading…")
            is LoadState.Error -> ErrorPanel(load.message, load.details, vm::load, modifier)
            is LoadState.Ready -> EquipmentFormContent(state, vm, onOpenShip, modifier)
        }
    }

    if (confirmDelete) {
        val equipped = state.item?.equippedCount ?: 0
        ConfirmDialog(
            title = "Delete ${state.item?.name}?",
            text = if (equipped > 0) "It is equipped $equipped time(s); those slots become empty." else "This stack is removed from your inventory.",
            confirmLabel = "Delete",
            destructive = true,
            onConfirm = { confirmDelete = false; vm.delete() },
            onDismiss = { confirmDelete = false },
        )
    }
}

@Composable
private fun EquipmentFormContent(state: EquipmentEditState, vm: EquipmentEditViewModel, onOpenShip: (Long) -> Unit, modifier: Modifier) {
    val form = state.form
    val enums = state.enums
    val limits = enums?.limits ?: Limits()
    val types = enums?.equipmentTypes.orEmpty()
    Column(
        modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        state.item?.let { item ->
            SectionCard(title = "Inventory") {
                InfoRow("Category", humanize(item.category))
                InfoRow("Quantity", item.quantity.toString())
                InfoRow("Equipped", item.equippedCount.toString())
                InfoRow("Free", item.availableQuantity.toString())
                EquippedOnList(item.equippedOn.orEmpty(), onOpenShip)
            }
        }

        SectionCard(title = "Details") {
            OutlinedTextField(
                value = form.name,
                onValueChange = { v -> vm.edit { it.copy(name = v.take(120)) } },
                label = { Text("Name") },
                singleLine = true,
                modifier = Modifier.fillMaxWidth(),
            )
            DropdownField(
                "Type",
                form.type,
                types.map { it.name },
                { t -> vm.edit { it.copy(type = t) } },
                optionLabel = { name -> types.firstOrNull { it.name == name }?.let { "${it.name} (${it.category})" } ?: name },
            )
            DropdownField("Rarity", form.rarity, enums?.equipmentRarities.orEmpty(), { r -> vm.edit { it.copy(rarity = r) } })
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                IntField("Enhancement", form.enhancement, { v -> vm.edit { it.copy(enhancement = v) } }, 0..limits.maxEnhancement, Modifier.weight(1f))
                IntField("Quantity", form.quantity, { v -> vm.edit { it.copy(quantity = v) } }, 0..100_000, Modifier.weight(1f))
            }
            Text(
                "Each enhancement level is its own stack: +10 and +0 copies are separate entries.",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            OutlinedTextField(
                value = form.stats,
                onValueChange = { v -> vm.edit { it.copy(stats = v) } },
                label = { Text("Stats (optional)") },
                placeholder = { Text("firepower: 25\nreload: 10") },
                supportingText = { Text("One \"name: value\" per line") },
                modifier = Modifier.fillMaxWidth(),
                minLines = 3,
            )
            OutlinedTextField(
                value = form.notes,
                onValueChange = { v -> vm.edit { it.copy(notes = v.take(500)) } },
                label = { Text("Notes") },
                modifier = Modifier.fillMaxWidth(),
                minLines = 2,
            )
        }

        state.error?.let { ErrorBox(it.message, it.details) }
        if (state.saving) {
            BusyRow("Saving…")
        } else {
            Button(onClick = vm::save, modifier = Modifier.fillMaxWidth()) { Text(if (vm.isNew) "Add equipment" else "Save changes") }
        }
    }
}

@Composable
private fun EquippedOnList(ships: List<EquippedOn>, onOpenShip: (Long) -> Unit) {
    if (ships.isEmpty()) return
    Text("Equipped on", style = MaterialTheme.typography.labelLarge, modifier = Modifier.padding(top = 8.dp))
    ships.forEach { ref ->
        Row(Modifier.fillMaxWidth().clickable { onOpenShip(ref.shipId) }.padding(vertical = 6.dp)) {
            Text(ref.shipName, Modifier.weight(1f), fontWeight = FontWeight.SemiBold, color = MaterialTheme.colorScheme.secondary)
            Text("slot ${ref.slot}", color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}
