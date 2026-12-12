package io.github.tippienl.alcompanion.ui.ships

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.Equipment
import io.github.tippienl.alcompanion.data.api.ListQuery
import io.github.tippienl.alcompanion.data.api.LoadoutSlot
import io.github.tippienl.alcompanion.data.api.Ship
import io.github.tippienl.alcompanion.ui.common.InfoRow
import io.github.tippienl.alcompanion.ui.common.LoadState
import io.github.tippienl.alcompanion.ui.common.LoadStateContent
import io.github.tippienl.alcompanion.ui.common.OneLine
import io.github.tippienl.alcompanion.ui.common.PickerDialog
import io.github.tippienl.alcompanion.ui.common.RarityBadge
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.ShipThumbnail
import io.github.tippienl.alcompanion.ui.common.Tag
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.formatTimestamp
import io.github.tippienl.alcompanion.ui.common.toErrorState
import io.github.tippienl.alcompanion.ui.common.userMessage
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import io.github.tippienl.alcompanion.ui.theme.RarityColors
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import java.util.Locale

class ShipDetailViewModel(private val container: AppContainer, private val shipId: Long) : ViewModel() {
    private val _ship = MutableStateFlow<LoadState<Ship>>(LoadState.Loading)
    val ship: StateFlow<LoadState<Ship>> = _ship.asStateFlow()

    private val _busy = MutableStateFlow(false)
    val busy: StateFlow<Boolean> = _busy.asStateFlow()

    /** One-shot messages for the snackbar. */
    private val _message = MutableStateFlow<String?>(null)
    val message: StateFlow<String?> = _message.asStateFlow()

    private val _maxSlot = MutableStateFlow(6)
    val maxSlot: StateFlow<Int> = _maxSlot.asStateFlow()

    init {
        load()
        viewModelScope.launch { runCatching { container.enums() }.onSuccess { _maxSlot.value = it.limits.maxEquipmentSlot } }
        // Reload when the ship was edited on the edit screen.
        viewModelScope.launch { container.dataVersion.drop(1).collect { load(showSpinner = false) } }
    }

    fun load(showSpinner: Boolean = true) {
        viewModelScope.launch {
            if (showSpinner) _ship.value = LoadState.Loading
            _ship.value = try {
                LoadState.Ready(container.api.ship(shipId))
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                e.toErrorState()
            }
        }
    }

    fun messageShown() = _message.update { null }

    /** Puts [equipmentId] into [slot] (null empties the slot) and saves the whole loadout. */
    fun setSlot(slot: Int, equipmentId: Long?) {
        val current = (_ship.value as? LoadState.Ready)?.value ?: return
        val slots = current.equipment.orEmpty().associate { it.slot to it.equipmentId }.toMutableMap()
        if (equipmentId == null) slots.remove(slot) else slots[slot] = equipmentId
        viewModelScope.launch {
            _busy.value = true
            try {
                val updated = container.api.setLoadout(shipId, slots)
                _ship.value = LoadState.Ready(updated)
                container.notifyDataChanged()
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                _message.value = e.userMessage()
            } finally {
                _busy.value = false
            }
        }
    }

    suspend fun searchEquipment(search: String, category: String?): List<Equipment> =
        container.api.equipment(
            ListQuery(search = search, filters = mapOf("category" to category), sort = "name", perPage = 50),
        ).items
}

@Composable
fun ShipDetailScreen(shipId: Long, onBack: () -> Unit, onEdit: () -> Unit, onOpenFleet: (Long) -> Unit) {
    val vm = appViewModel(key = "ship-$shipId") { ShipDetailViewModel(it, shipId) }
    val state by vm.ship.collectAsStateWithLifecycle()
    val busy by vm.busy.collectAsStateWithLifecycle()
    val message by vm.message.collectAsStateWithLifecycle()
    val maxSlot by vm.maxSlot.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    var pickingSlot by remember { mutableStateOf<Int?>(null) }

    LaunchedEffect(message) {
        message?.let {
            snackbar.showSnackbar(it)
            vm.messageShown()
        }
    }

    AppScaffold(
        title = (state as? LoadState.Ready)?.value?.name ?: "Ship",
        onBack = onBack,
        snackbar = snackbar,
        actions = {
            IconButton(onClick = { vm.load() }) { Icon(Icons.Filled.Refresh, contentDescription = "Reload") }
            if (state is LoadState.Ready) IconButton(onClick = onEdit) { Icon(Icons.Filled.Edit, contentDescription = "Edit") }
        },
    ) { modifier ->
        LoadStateContent(state, onRetry = { vm.load() }, modifier = modifier) { ship ->
            Column(
                modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
                verticalArrangement = Arrangement.spacedBy(12.dp),
            ) {
                if (busy) LinearProgressIndicator(Modifier.fillMaxWidth())
                Header(ship)
                ProgressCard(ship)
                LoadoutCard(ship, maxSlot, enabled = !busy, onPick = { pickingSlot = it }, onClear = { vm.setSlot(it, null) })
                FleetsCard(ship, onOpenFleet)
                ship.reference?.let { reference ->
                    ReferenceStatsCard(ship, reference)
                    ReferenceSlotsCard(reference)
                    ReferenceSkillsCard(reference)
                    ReferenceLimitBreaksCard(reference)
                    ReferenceInfoCard(reference)
                    reference.wikiUrl?.let { url ->
                        val uriHandler = LocalUriHandler.current
                        OutlinedButton(onClick = {
                            try {
                                uriHandler.openUri(url)
                            } catch (_: IllegalArgumentException) {
                                // No browser installed: nothing to open the link with.
                            }
                        }) { Text("Open wiki page") }
                    }
                } ?: Text(
                    "This ship is not linked to the reference data, so stats and skills are unavailable.",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
    }

    pickingSlot?.let { slot ->
        PickerDialog(
            title = "Equipment for slot $slot",
            onDismiss = { pickingSlot = null },
            onPick = { item: Equipment ->
                pickingSlot = null
                vm.setSlot(slot, item.id)
            },
            fetch = vm::searchEquipment,
            itemKey = { it.id },
            chips = listOf("weapon", "aircraft", "auxiliary", "augment", "other"),
            // Slots 4-5 are auxiliary and slot 6 is the augment module in-game.
            initialChip = when (slot) {
                4, 5 -> "auxiliary"
                6 -> "augment"
                else -> null
            },
            itemContent = { item -> EquipmentPickRow(item) },
        )
    }
}

@Composable
private fun EquipmentPickRow(item: Equipment) {
    Column {
        Row(verticalAlignment = Alignment.CenterVertically) {
            OneLine(
                item.name + if (item.enhancementLevel > 0) " +${item.enhancementLevel}" else "",
                Modifier.weight(1f),
                color = RarityColors.of(item.rarity),
            )
        }
        Text(
            "${item.type} · ${item.availableQuantity}/${item.quantity} free",
            style = MaterialTheme.typography.bodySmall,
            color = if (item.availableQuantity > 0) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.error,
        )
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun Header(ship: Ship) {
    Row(verticalAlignment = Alignment.CenterVertically) {
        ShipThumbnail(ship.name, ship.rarity, ship.thumbnailUrl, 96.dp)
        Column(Modifier.padding(start = 16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Text(ship.name, style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold)
            Text("${ship.faction} · ${ship.shipType}", color = MaterialTheme.colorScheme.onSurfaceVariant)
            FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                RarityBadge(ship.rarity)
                Tag("★".repeat(ship.stars.coerceIn(0, 6)), MaterialTheme.colorScheme.primary)
                if (!ship.owned) Tag("Not owned", MaterialTheme.colorScheme.error)
                if (ship.retrofitted) Tag("Retrofit")
                if (ship.oathed) Tag("Oath", MaterialTheme.colorScheme.tertiary)
            }
        }
    }
}

@Composable
private fun ProgressCard(ship: Ship) {
    SectionCard(title = "Progress") {
        InfoRow("Level", ship.level.toString())
        if (ship.experience > 0) InfoRow("Experience", ship.experience.toString())
        InfoRow("Limit break", if (ship.limitBreak >= 3) "MLB (3/3)" else "${ship.limitBreak}/3")
        InfoRow("Affinity", ship.affinity.toString())
        InfoRow(
            "Retrofit",
            when {
                ship.retrofitted -> "Done"
                ship.retrofitAvailable == true -> "Available, not done"
                ship.retrofitAvailable == false -> "Not available"
                else -> "Unknown"
            },
        )
        InfoRow("Source", ship.source)
        ship.ocrConfidence?.let { InfoRow("OCR confidence", String.format(Locale.getDefault(), "%.0f%%", it * 100)) }
        InfoRow("Updated", formatTimestamp(ship.updatedAt))
        if (!ship.notes.isNullOrBlank()) {
            Text(ship.notes, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.padding(top = 4.dp))
        }
    }
}

@Composable
private fun LoadoutCard(ship: Ship, maxSlot: Int, enabled: Boolean, onPick: (Int) -> Unit, onClear: (Int) -> Unit) {
    val bySlot: Map<Int, LoadoutSlot> = ship.equipment.orEmpty().associateBy { it.slot }
    SectionCard(title = "Equipment") {
        if (!ship.owned) {
            Text("Only owned ships can hold equipment.", style = MaterialTheme.typography.bodySmall)
            return@SectionCard
        }
        (1..maxSlot).forEach { slot ->
            val item = bySlot[slot]
            Row(
                Modifier.fillMaxWidth().clickable(enabled = enabled) { onPick(slot) }.padding(vertical = 6.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Text(
                    if (slot == 6) "AUG" else "$slot",
                    modifier = Modifier.width(40.dp),
                    color = MaterialTheme.colorScheme.primary,
                    fontWeight = FontWeight.Bold,
                )
                if (item == null) {
                    Text("Empty — tap to equip", Modifier.weight(1f), color = MaterialTheme.colorScheme.onSurfaceVariant)
                } else {
                    Column(Modifier.weight(1f)) {
                        OneLine(
                            item.name + if (item.enhancementLevel > 0) " +${item.enhancementLevel}" else "",
                            color = RarityColors.of(item.rarity),
                        )
                        Text(item.type, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    IconButton(onClick = { onClear(slot) }, enabled = enabled) {
                        Icon(Icons.Filled.Close, contentDescription = "Unequip slot $slot")
                    }
                }
            }
        }
    }
}

@Composable
private fun FleetsCard(ship: Ship, onOpenFleet: (Long) -> Unit) {
    val fleets = ship.fleets.orEmpty()
    if (fleets.isEmpty()) return
    SectionCard(title = "Fleets") {
        fleets.forEach { ref ->
            Row(Modifier.fillMaxWidth().clickable { onOpenFleet(ref.fleetId) }.padding(vertical = 6.dp)) {
                Text(ref.name, Modifier.weight(1f), fontWeight = FontWeight.SemiBold)
                Text("${ref.position} ${ref.slot}", color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        }
    }
}
