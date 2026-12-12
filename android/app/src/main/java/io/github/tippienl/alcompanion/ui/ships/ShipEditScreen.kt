package io.github.tippienl.alcompanion.ui.ships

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
import androidx.compose.material3.HorizontalDivider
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
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.Enums
import io.github.tippienl.alcompanion.data.api.Limits
import io.github.tippienl.alcompanion.data.api.ReferenceShip
import io.github.tippienl.alcompanion.data.api.Ship
import io.github.tippienl.alcompanion.ui.common.BusyRow
import io.github.tippienl.alcompanion.ui.common.ConfirmDialog
import io.github.tippienl.alcompanion.ui.common.DropdownField
import io.github.tippienl.alcompanion.ui.common.ErrorBox
import io.github.tippienl.alcompanion.ui.common.ErrorPanel
import io.github.tippienl.alcompanion.ui.common.IntField
import io.github.tippienl.alcompanion.ui.common.LoadState
import io.github.tippienl.alcompanion.ui.common.OneLine
import io.github.tippienl.alcompanion.ui.common.RarityBadge
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.ShipThumbnail
import io.github.tippienl.alcompanion.ui.common.SwitchRow
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.toErrorState
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put

/** Editable ship fields. Numbers are kept as text while typing. */
data class ShipForm(
    val name: String = "",
    val gameId: Long? = null,
    val rarity: String = "",
    val faction: String = "",
    val shipType: String = "",
    val level: String = "1",
    val limitBreak: String = "0",
    val stars: String = "",
    val affinity: String = "0",
    val retrofitted: Boolean = false,
    val retrofitAvailable: Boolean? = null,
    val oathed: Boolean = false,
    val owned: Boolean = true,
    val notes: String = "",
    val thumbnailUrl: String? = null,
) {
    /** Client-side checks; the API validates again and its messages are shown too. */
    fun validate(limits: Limits): List<String> = buildList {
        if (name.isBlank()) add("Name is required.")
        if (name.length > 100) add("Name is at most 100 characters.")
        fun check(label: String, value: String, range: IntRange, required: Boolean = true) {
            val n = value.toIntOrNull()
            if (value.isBlank() && !required) return
            if (n == null || n !in range) add("$label must be ${range.first}–${range.last}.")
        }
        check("Level", level, 1..limits.maxShipLevel)
        check("Limit break", limitBreak, 0..limits.maxLimitBreak)
        check("Stars", stars, 1..limits.maxStars, required = false)
        check("Affinity", affinity, 0..limits.maxAffinity)
        if (oathed && (affinity.toIntOrNull() ?: 0) < 100) add("An oath requires affinity 100 or more.")
        if (retrofitted && retrofitAvailable == false) add("This ship has no retrofit.")
        if (notes.length > 500) add("Notes are at most 500 characters.")
    }

    fun toPayload(): JsonObject = buildJsonObject {
        put("name", name.trim())
        gameId?.let { put("game_id", it) }
        // Leave these out when empty: the backend fills them from the reference data.
        rarity.takeIf { it.isNotBlank() }?.let { put("rarity", it) }
        faction.takeIf { it.isNotBlank() }?.let { put("faction", it) }
        shipType.takeIf { it.isNotBlank() }?.let { put("ship_type", it) }
        put("level", level.toInt())
        put("limit_break", limitBreak.toInt())
        stars.toIntOrNull()?.let { put("stars", it) }
        put("affinity", affinity.toInt())
        put("retrofitted", retrofitted)
        put("oathed", oathed)
        put("owned", owned)
        put("notes", notes.trim().ifEmpty { null })
    }

    companion object {
        fun from(ship: Ship) = ShipForm(
            name = ship.name,
            gameId = ship.gameId,
            rarity = ship.rarity,
            faction = ship.faction,
            shipType = ship.shipType,
            level = ship.level.toString(),
            limitBreak = ship.limitBreak.toString(),
            stars = ship.stars.toString(),
            affinity = ship.affinity.toString(),
            retrofitted = ship.retrofitted,
            retrofitAvailable = ship.retrofitAvailable,
            oathed = ship.oathed,
            owned = ship.owned,
            notes = ship.notes.orEmpty(),
            thumbnailUrl = ship.thumbnailUrl,
        )
    }
}

data class ShipEditState(
    val load: LoadState<Unit> = LoadState.Loading,
    val form: ShipForm = ShipForm(),
    val enums: Enums? = null,
    val suggestions: List<ReferenceShip> = emptyList(),
    val saving: Boolean = false,
    val error: LoadState.Error? = null,
    val done: Boolean = false,
    val deleted: Boolean = false,
)

class ShipEditViewModel(private val container: AppContainer, private val shipId: Long) : ViewModel() {
    private val _state = MutableStateFlow(ShipEditState())
    val state: StateFlow<ShipEditState> = _state.asStateFlow()
    private var searchJob: Job? = null

    val isNew: Boolean get() = shipId == 0L

    init {
        load()
    }

    fun load() {
        viewModelScope.launch {
            _state.update { it.copy(load = LoadState.Loading) }
            try {
                val enums = container.enums()
                val form = if (isNew) ShipForm() else ShipForm.from(container.api.ship(shipId))
                _state.update { it.copy(load = LoadState.Ready(Unit), enums = enums, form = form) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(load = e.toErrorState()) }
            }
        }
    }

    fun edit(change: (ShipForm) -> ShipForm) = _state.update { it.copy(form = change(it.form), error = null) }

    /** Typing a name unlinks the reference match and searches the catalogue for suggestions. */
    fun setName(name: String) {
        edit { it.copy(name = name, gameId = null, retrofitAvailable = null, thumbnailUrl = null) }
        searchJob?.cancel()
        if (name.trim().length < 2) {
            _state.update { it.copy(suggestions = emptyList()) }
            return
        }
        searchJob = viewModelScope.launch {
            delay(300)
            val found = runCatching { container.api.referenceShips(name.trim(), perPage = 8) }.getOrDefault(emptyList())
            _state.update { it.copy(suggestions = found) }
        }
    }

    fun pickReference(ref: ReferenceShip) {
        searchJob?.cancel()
        edit {
            it.copy(
                name = ref.name,
                gameId = ref.gameId,
                rarity = ref.rarity ?: it.rarity,
                faction = ref.faction ?: it.faction,
                shipType = ref.shipType ?: it.shipType,
                stars = ref.stars?.toString() ?: it.stars,
                retrofitAvailable = ref.hasRetrofit,
                retrofitted = it.retrofitted && ref.hasRetrofit,
                thumbnailUrl = ref.thumbnailUrl,
            )
        }
        _state.update { it.copy(suggestions = emptyList()) }
    }

    fun save() {
        val s = _state.value
        val limits = s.enums?.limits ?: Limits()
        val problems = s.form.validate(limits)
        if (problems.isNotEmpty()) {
            _state.update { it.copy(error = LoadState.Error("Please fix these fields:", problems)) }
            return
        }
        viewModelScope.launch {
            _state.update { it.copy(saving = true, error = null) }
            try {
                if (isNew) container.api.createShip(s.form.toPayload()) else container.api.updateShip(shipId, s.form.toPayload())
                container.notifyDataChanged()
                _state.update { it.copy(saving = false, done = true) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(saving = false, error = e.toErrorState()) }
            }
        }
    }

    fun delete() {
        viewModelScope.launch {
            _state.update { it.copy(saving = true, error = null) }
            try {
                container.api.deleteShip(shipId)
                container.notifyDataChanged()
                _state.update { it.copy(saving = false, deleted = true) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(saving = false, error = e.toErrorState()) }
            }
        }
    }
}

@Composable
fun ShipEditScreen(shipId: Long, onDone: () -> Unit, onDeleted: () -> Unit) {
    val vm = appViewModel(key = "ship-edit-$shipId") { ShipEditViewModel(it, shipId) }
    val state by vm.state.collectAsStateWithLifecycle()
    var confirmDelete by remember { mutableStateOf(false) }

    LaunchedEffect(state.done, state.deleted) {
        if (state.deleted) onDeleted() else if (state.done) onDone()
    }

    AppScaffold(
        title = if (vm.isNew) "Add ship" else "Edit ${state.form.name}",
        onBack = onDone,
        actions = {
            if (!vm.isNew && state.load is LoadState.Ready) {
                IconButton(onClick = { confirmDelete = true }, enabled = !state.saving) {
                    Icon(Icons.Filled.Delete, contentDescription = "Delete ship")
                }
            }
        },
    ) { modifier ->
        when (val load = state.load) {
            LoadState.Loading -> BusyRow("Loading…")
            is LoadState.Error -> ErrorPanel(load.message, load.details, vm::load, modifier)
            is LoadState.Ready -> ShipFormContent(state, vm, modifier)
        }
    }

    if (confirmDelete) {
        ConfirmDialog(
            title = "Delete ${state.form.name}?",
            text = "The ship is removed from all fleets and its equipment is freed. To keep it in the collection as \"not owned\" instead, switch off Owned and save.",
            confirmLabel = "Delete",
            destructive = true,
            onConfirm = { confirmDelete = false; vm.delete() },
            onDismiss = { confirmDelete = false },
        )
    }
}

@Composable
private fun ShipFormContent(state: ShipEditState, vm: ShipEditViewModel, modifier: Modifier) {
    val form = state.form
    val enums = state.enums
    val limits = enums?.limits ?: Limits()
    Column(
        modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        SectionCard(title = "Ship") {
            Row(verticalAlignment = Alignment.CenterVertically) {
                ShipThumbnail(form.name.ifBlank { "?" }, form.rarity, form.thumbnailUrl, 56.dp)
                OutlinedTextField(
                    value = form.name,
                    onValueChange = vm::setName,
                    label = { Text("Name") },
                    singleLine = true,
                    modifier = Modifier.weight(1f).padding(start = 12.dp),
                    supportingText = {
                        Text(if (form.gameId != null) "Linked to reference ship #${form.gameId}" else "Type to search the reference catalogue")
                    },
                )
            }
            state.suggestions.forEach { ref ->
                Row(
                    Modifier.fillMaxWidth().clickable { vm.pickReference(ref) }.padding(vertical = 6.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    ShipThumbnail(ref.name, ref.rarity.orEmpty(), ref.thumbnailUrl, 36.dp)
                    Column(Modifier.weight(1f).padding(start = 10.dp)) {
                        OneLine(ref.name)
                        OneLine(
                            listOfNotNull(ref.faction, ref.shipType).joinToString(" · "),
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    ref.rarity?.let { RarityBadge(it) }
                }
                HorizontalDivider()
            }
            if (form.gameId == null) {
                Text(
                    "Not linked: the backend links the ship automatically when the name matches one reference ship. " +
                        "For custom ships, fill in rarity, faction and hull type.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            DropdownField("Rarity", form.rarity, enums?.shipRarities.orEmpty(), { r -> vm.edit { it.copy(rarity = r) } })
            DropdownField("Faction", form.faction, enums?.allFactions.orEmpty(), { f -> vm.edit { it.copy(faction = f) } })
            DropdownField("Hull type", form.shipType, enums?.shipTypes.orEmpty().map { it.name }, { t -> vm.edit { it.copy(shipType = t) } })
        }

        SectionCard(title = "Progress") {
            SwitchRow("Owned", form.owned, { v -> vm.edit { it.copy(owned = v) } }, "Off = tracked but not in your dock")
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                IntField("Level", form.level, { v -> vm.edit { it.copy(level = v) } }, 1..limits.maxShipLevel, Modifier.weight(1f))
                IntField("Limit break", form.limitBreak, { v -> vm.edit { it.copy(limitBreak = v) } }, 0..limits.maxLimitBreak, Modifier.weight(1f))
            }
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                IntField("Stars", form.stars, { v -> vm.edit { it.copy(stars = v) } }, 1..limits.maxStars, Modifier.weight(1f))
                IntField("Affinity", form.affinity, { v -> vm.edit { it.copy(affinity = v) } }, 0..limits.maxAffinity, Modifier.weight(1f))
            }
            SwitchRow(
                "Retrofitted",
                form.retrofitted,
                { v -> vm.edit { it.copy(retrofitted = v) } },
                when (form.retrofitAvailable) {
                    true -> "Retrofit available"
                    false -> "No retrofit exists for this ship"
                    null -> null
                },
                enabled = form.retrofitAvailable != false,
            )
            SwitchRow("Oath", form.oathed, { v -> vm.edit { it.copy(oathed = v) } }, "Requires affinity 100+")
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
            Button(onClick = vm::save, modifier = Modifier.fillMaxWidth()) { Text(if (vm.isNew) "Add ship" else "Save changes") }
        }
    }
}
