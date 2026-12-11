package io.github.tippienl.alcompanion.ui.fleets

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Close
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
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.Enums
import io.github.tippienl.alcompanion.data.api.Fleet
import io.github.tippienl.alcompanion.data.api.FleetShip
import io.github.tippienl.alcompanion.data.api.ListQuery
import io.github.tippienl.alcompanion.data.api.Ship
import io.github.tippienl.alcompanion.ui.common.BusyRow
import io.github.tippienl.alcompanion.ui.common.ConfirmDialog
import io.github.tippienl.alcompanion.ui.common.DropdownField
import io.github.tippienl.alcompanion.ui.common.ErrorBox
import io.github.tippienl.alcompanion.ui.common.ErrorPanel
import io.github.tippienl.alcompanion.ui.common.LoadState
import io.github.tippienl.alcompanion.ui.common.OneLine
import io.github.tippienl.alcompanion.ui.common.PickerDialog
import io.github.tippienl.alcompanion.ui.common.RarityBadge
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.ShipThumbnail
import io.github.tippienl.alcompanion.ui.common.SingleChoiceChips
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.humanize
import io.github.tippienl.alcompanion.ui.common.toErrorState
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.addJsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonArray

/** Slot key in the fleet composition: position + slot 1-3. */
data class SlotKey(val position: String, val slot: Int)

data class FleetForm(
    val name: String = "",
    val fleetType: String = "surface",
    val purpose: String = "general",
    val formation: String? = "line_ahead",
    val notes: String = "",
    val ships: Map<SlotKey, FleetShip> = emptyMap(),
) {
    fun validate(): List<String> = buildList {
        if (name.isBlank()) add("Name is required.")
        if (name.length > 60) add("Name is at most 60 characters.")
        if (notes.length > 500) add("Notes are at most 500 characters.")
        if (ships.values.map { it.id }.toSet().size != ships.size) add("A ship can only be in a fleet once.")
    }

    fun toPayload(): JsonObject = buildJsonObject {
        put("name", name.trim())
        put("fleet_type", fleetType)
        put("purpose", purpose)
        // Submarine fleets have no formation.
        put("formation", if (fleetType == "submarine") null else formation)
        put("notes", notes.trim().ifEmpty { null })
        putJsonArray("ships") {
            ships.entries.sortedWith(compareBy({ it.key.position }, { it.key.slot })).forEach { (key, ship) ->
                addJsonObject {
                    put("ship_id", ship.id)
                    put("position", key.position)
                    put("slot", key.slot)
                }
            }
        }
    }

    companion object {
        fun from(fleet: Fleet) = FleetForm(
            name = fleet.name,
            fleetType = fleet.fleetType,
            purpose = fleet.purpose,
            formation = fleet.formation,
            notes = fleet.notes.orEmpty(),
            ships = fleet.ships.associate { SlotKey(it.position, it.slot) to it.ship },
        )
    }
}

fun Ship.toFleetShip() = FleetShip(
    id = id, gameId = gameId, name = name, shipType = shipType, rarity = rarity, faction = faction,
    level = level, limitBreak = limitBreak, retrofitted = retrofitted, thumbnailUrl = thumbnailUrl,
)

data class FleetEditState(
    val load: LoadState<Unit> = LoadState.Loading,
    val form: FleetForm = FleetForm(),
    val enums: Enums? = null,
    val saving: Boolean = false,
    val error: LoadState.Error? = null,
    val done: Boolean = false,
    val deleted: Boolean = false,
)

class FleetEditViewModel(private val container: AppContainer, private val id: Long) : ViewModel() {
    private val _state = MutableStateFlow(FleetEditState())
    val state: StateFlow<FleetEditState> = _state.asStateFlow()
    val isNew: Boolean get() = id == 0L

    init {
        load()
    }

    fun load() {
        viewModelScope.launch {
            _state.update { it.copy(load = LoadState.Loading) }
            try {
                val enums = container.enums()
                val form = if (isNew) FleetForm() else FleetForm.from(container.api.fleet(id))
                _state.update { it.copy(load = LoadState.Ready(Unit), enums = enums, form = form) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(load = e.toErrorState()) }
            }
        }
    }

    fun edit(change: (FleetForm) -> FleetForm) = _state.update { it.copy(form = change(it.form), error = null) }

    /** Switching surface/submarine drops ships whose position no longer exists. */
    fun setFleetType(type: String) = edit { form ->
        val positions = positionsFor(type)
        form.copy(
            fleetType = type,
            formation = if (type == "submarine") null else form.formation ?: "line_ahead",
            ships = form.ships.filterKeys { it.position in positions },
        )
    }

    fun assign(key: SlotKey, ship: FleetShip?) = edit { form ->
        val ships = form.ships.toMutableMap()
        if (ship == null) ships.remove(key) else ships[key] = ship
        form.copy(ships = ships)
    }

    /** Owned ships whose hull fits [position], excluding ships already in this fleet. */
    suspend fun candidates(position: String, search: String): List<FleetShip> {
        val enums = _state.value.enums ?: container.enums()
        val types = enums.shipTypes.filter { it.position == position || it.position == "any" }.map { it.name }
        val taken = _state.value.form.ships.values.map { it.id }.toSet()
        return container.api.ships(
            ListQuery(
                search = search,
                filters = mapOf("owned" to "1", "ship_type" to types.joinToString(",")),
                sort = "level",
                order = "desc",
                perPage = 100,
            ),
        ).items.filterNot { it.id in taken }.map { it.toFleetShip() }
    }

    fun save() {
        val form = _state.value.form
        val problems = form.validate()
        if (problems.isNotEmpty()) {
            _state.update { it.copy(error = LoadState.Error("Please fix these fields:", problems)) }
            return
        }
        perform(deleted = false) {
            if (isNew) container.api.createFleet(form.toPayload()) else container.api.updateFleet(id, form.toPayload())
        }
    }

    fun delete() = perform(deleted = true) { container.api.deleteFleet(id) }

    private fun perform(deleted: Boolean, action: suspend () -> Unit) {
        viewModelScope.launch {
            _state.update { it.copy(saving = true, error = null) }
            try {
                action()
                container.notifyDataChanged()
                _state.update { it.copy(saving = false, done = !deleted, deleted = deleted) }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(saving = false, error = e.toErrorState()) }
            }
        }
    }
}

@Composable
fun FleetEditScreen(fleetId: Long, onDone: () -> Unit, onDeleted: () -> Unit) {
    val vm = appViewModel(key = "fleet-edit-$fleetId") { FleetEditViewModel(it, fleetId) }
    val state by vm.state.collectAsStateWithLifecycle()
    var confirmDelete by remember { mutableStateOf(false) }
    var picking by remember { mutableStateOf<SlotKey?>(null) }

    LaunchedEffect(state.done, state.deleted) {
        if (state.deleted) onDeleted() else if (state.done) onDone()
    }

    AppScaffold(
        title = if (vm.isNew) "Create fleet" else "Edit ${state.form.name}",
        onBack = onDone,
        actions = {
            if (!vm.isNew && state.load is LoadState.Ready) {
                IconButton(onClick = { confirmDelete = true }, enabled = !state.saving) {
                    Icon(Icons.Filled.Delete, contentDescription = "Delete fleet")
                }
            }
        },
    ) { modifier ->
        when (val load = state.load) {
            LoadState.Loading -> BusyRow("Loading…")
            is LoadState.Error -> ErrorPanel(load.message, load.details, vm::load, modifier)
            is LoadState.Ready -> FleetFormContent(state, vm, onPick = { picking = it }, modifier)
        }
    }

    picking?.let { key ->
        PickerDialog(
            title = "${humanize(key.position)} slot ${key.slot}",
            onDismiss = { picking = null },
            onPick = { ship: FleetShip ->
                vm.assign(key, ship)
                picking = null
            },
            fetch = { search, _ -> vm.candidates(key.position, search) },
            itemKey = { it.id },
            itemContent = { ship ->
                Row(verticalAlignment = Alignment.CenterVertically) {
                    ShipThumbnail(ship.name, ship.rarity, ship.thumbnailUrl, 40.dp)
                    Column(Modifier.weight(1f).padding(start = 10.dp)) {
                        OneLine(ship.name, style = MaterialTheme.typography.titleSmall)
                        Text("${ship.shipType} · Lv ${ship.level}", style = MaterialTheme.typography.bodySmall)
                    }
                    RarityBadge(ship.rarity)
                }
            },
        )
    }

    if (confirmDelete) {
        ConfirmDialog(
            title = "Delete ${state.form.name}?",
            text = "Only the fleet is deleted; its ships stay in your collection.",
            confirmLabel = "Delete",
            destructive = true,
            onConfirm = { confirmDelete = false; vm.delete() },
            onDismiss = { confirmDelete = false },
        )
    }
}

@Composable
private fun FleetFormContent(state: FleetEditState, vm: FleetEditViewModel, onPick: (SlotKey) -> Unit, modifier: Modifier) {
    val form = state.form
    val enums = state.enums
    Column(
        modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        SectionCard(title = "Fleet") {
            OutlinedTextField(
                value = form.name,
                onValueChange = { v -> vm.edit { it.copy(name = v.take(60)) } },
                label = { Text("Name") },
                singleLine = true,
                modifier = Modifier.fillMaxWidth(),
            )
            Text("Type", style = MaterialTheme.typography.labelLarge)
            SingleChoiceChips(enums?.fleetTypes.orEmpty().ifEmpty { listOf("surface", "submarine") }, form.fleetType, vm::setFleetType)
            DropdownField(
                "Purpose", form.purpose, enums?.fleetPurposes.orEmpty(),
                { p -> vm.edit { it.copy(purpose = p) } }, optionLabel = ::humanize,
            )
            if (form.fleetType != "submarine") {
                DropdownField(
                    "Formation", form.formation.orEmpty(), enums?.formations.orEmpty(),
                    { f -> vm.edit { it.copy(formation = f) } }, optionLabel = ::humanize,
                )
            }
            OutlinedTextField(
                value = form.notes,
                onValueChange = { v -> vm.edit { it.copy(notes = v.take(500)) } },
                label = { Text("Notes") },
                modifier = Modifier.fillMaxWidth(),
                minLines = 2,
            )
        }

        positionsFor(form.fleetType).forEach { position ->
            SectionCard(title = humanize(position)) {
                val capacity = enums?.positionCapacity?.get(position) ?: 3
                (1..capacity).forEach { slot ->
                    val key = SlotKey(position, slot)
                    val ship = form.ships[key]
                    Row(
                        Modifier.fillMaxWidth().clickable { onPick(key) }.padding(vertical = 6.dp),
                        verticalAlignment = Alignment.CenterVertically,
                    ) {
                        Text("$slot", Modifier.width(24.dp), color = MaterialTheme.colorScheme.primary, fontWeight = FontWeight.Bold)
                        if (ship == null) {
                            Text("Empty — tap to assign", Modifier.weight(1f), color = MaterialTheme.colorScheme.onSurfaceVariant)
                        } else {
                            ShipThumbnail(ship.name, ship.rarity, ship.thumbnailUrl, 40.dp)
                            Column(Modifier.weight(1f).padding(start = 10.dp)) {
                                OneLine(ship.name, style = MaterialTheme.typography.titleSmall)
                                Text(
                                    "${ship.shipType} · Lv ${ship.level}" + if (position == "main" && slot == 1) " · Flagship" else "",
                                    style = MaterialTheme.typography.bodySmall,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                )
                            }
                            IconButton(onClick = { vm.assign(key, null) }) { Icon(Icons.Filled.Close, contentDescription = "Remove from slot") }
                        }
                    }
                }
            }
        }
        Text(
            "Only owned ships whose hull fits the position are offered. Main slot 1 is the flagship.",
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )

        state.error?.let { ErrorBox(it.message, it.details) }
        if (state.saving) {
            BusyRow("Saving…")
        } else {
            Button(onClick = vm::save, modifier = Modifier.fillMaxWidth()) { Text(if (vm.isNew) "Create fleet" else "Save changes") }
        }
    }
}
