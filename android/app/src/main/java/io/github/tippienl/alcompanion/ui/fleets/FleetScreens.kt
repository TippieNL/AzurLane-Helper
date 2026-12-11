package io.github.tippienl.alcompanion.ui.fleets

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.Fleet
import io.github.tippienl.alcompanion.data.api.FleetAssignment
import io.github.tippienl.alcompanion.ui.common.EmptyPanel
import io.github.tippienl.alcompanion.ui.common.InfoRow
import io.github.tippienl.alcompanion.ui.common.LoadState
import io.github.tippienl.alcompanion.ui.common.LoadStateContent
import io.github.tippienl.alcompanion.ui.common.OneLine
import io.github.tippienl.alcompanion.ui.common.RarityBadge
import io.github.tippienl.alcompanion.ui.common.ScreenPadding
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.ShipThumbnail
import io.github.tippienl.alcompanion.ui.common.Tag
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.formatTimestamp
import io.github.tippienl.alcompanion.ui.common.humanize
import io.github.tippienl.alcompanion.ui.common.toErrorState
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch
import java.util.Locale

/** Positions shown for a fleet type (surface: main + vanguard, submarine: submarine). */
fun positionsFor(fleetType: String): List<String> = if (fleetType == "submarine") listOf("submarine") else listOf("main", "vanguard")

fun averageLevel(ships: List<FleetAssignment>): String =
    if (ships.isEmpty()) "–" else String.format(Locale.getDefault(), "%.0f", ships.map { it.ship.level }.average())

// ------------------------------------------------------------------- list

class FleetListViewModel(private val container: AppContainer) : ViewModel() {
    private val _state = MutableStateFlow<LoadState<List<Fleet>>>(LoadState.Loading)
    val state: StateFlow<LoadState<List<Fleet>>> = _state.asStateFlow()

    init {
        viewModelScope.launch { container.dataVersion.collectLatest { fetch() } }
    }

    fun reload() {
        viewModelScope.launch { fetch() }
    }

    private suspend fun fetch() {
        if (_state.value !is LoadState.Ready) _state.value = LoadState.Loading
        _state.value = try {
            LoadState.Ready(container.api.fleets().items)
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            e.toErrorState()
        }
    }
}

@Composable
fun FleetListScreen(onOpen: (Long) -> Unit, onAdd: () -> Unit) {
    val vm = appViewModel { FleetListViewModel(it) }
    val state by vm.state.collectAsStateWithLifecycle()

    AppScaffold(
        title = (state as? LoadState.Ready)?.value?.let { "Fleets (${it.size})" } ?: "Fleets",
        actions = { IconButton(onClick = vm::reload) { Icon(Icons.Filled.Refresh, contentDescription = "Reload") } },
        floatingActionButton = {
            FloatingActionButton(onClick = onAdd) { Icon(Icons.Filled.Add, contentDescription = "Create fleet") }
        },
    ) { modifier ->
        LoadStateContent(state, onRetry = vm::reload, modifier = modifier) { fleets ->
            if (fleets.isEmpty()) {
                EmptyPanel("No fleets yet. Create one with +.", modifier)
            } else {
                LazyColumn(
                    modifier.fillMaxSize(),
                    contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 8.dp, bottom = 88.dp),
                    verticalArrangement = Arrangement.spacedBy(10.dp),
                ) {
                    items(fleets, key = { it.id }) { fleet -> FleetCard(fleet) { onOpen(fleet.id) } }
                }
            }
        }
    }
}

@Composable
private fun FleetCard(fleet: Fleet, onClick: () -> Unit) {
    Card(onClick = onClick, colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceContainer)) {
        Column(Modifier.fillMaxWidth().padding(14.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(fleet.name, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold, modifier = Modifier.weight(1f))
                Tag(humanize(fleet.purpose))
            }
            Text(
                listOfNotNull(humanize(fleet.fleetType), fleet.formation?.let(::humanize), "${fleet.shipCount} ships", "avg. Lv ${averageLevel(fleet.ships)}")
                    .joinToString(" · "),
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            if (fleet.ships.isNotEmpty()) {
                Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    positionsFor(fleet.fleetType).forEach { position ->
                        fleet.ships.filter { it.position == position }.sortedBy { it.slot }.forEach { a ->
                            ShipThumbnail(a.ship.name, a.ship.rarity, a.ship.thumbnailUrl, 40.dp)
                        }
                    }
                }
            }
        }
    }
}

// ----------------------------------------------------------------- detail

class FleetDetailViewModel(private val container: AppContainer, private val id: Long) : ViewModel() {
    private val _state = MutableStateFlow<LoadState<Fleet>>(LoadState.Loading)
    val state: StateFlow<LoadState<Fleet>> = _state.asStateFlow()

    init {
        viewModelScope.launch { container.dataVersion.collectLatest { fetch() } }
    }

    fun reload() {
        viewModelScope.launch {
            _state.value = LoadState.Loading
            fetch()
        }
    }

    private suspend fun fetch() {
        _state.value = try {
            LoadState.Ready(container.api.fleet(id))
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            e.toErrorState()
        }
    }
}

@Composable
fun FleetDetailScreen(fleetId: Long, onBack: () -> Unit, onEdit: () -> Unit, onOpenShip: (Long) -> Unit) {
    val vm = appViewModel(key = "fleet-$fleetId") { FleetDetailViewModel(it, fleetId) }
    val state by vm.state.collectAsStateWithLifecycle()

    AppScaffold(
        title = (state as? LoadState.Ready)?.value?.name ?: "Fleet",
        onBack = onBack,
        actions = {
            IconButton(onClick = vm::reload) { Icon(Icons.Filled.Refresh, contentDescription = "Reload") }
            if (state is LoadState.Ready) IconButton(onClick = onEdit) { Icon(Icons.Filled.Edit, contentDescription = "Edit fleet") }
        },
    ) { modifier ->
        LoadStateContent(state, onRetry = vm::reload, modifier = modifier) { fleet ->
            Column(
                modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(ScreenPadding),
                verticalArrangement = Arrangement.spacedBy(12.dp),
            ) {
                SectionCard(title = "Overview") {
                    InfoRow("Type", humanize(fleet.fleetType))
                    InfoRow("Purpose", humanize(fleet.purpose))
                    fleet.formation?.let { InfoRow("Formation", humanize(it)) }
                    InfoRow("Ships", fleet.shipCount.toString())
                    InfoRow("Average level", averageLevel(fleet.ships))
                    InfoRow("Updated", formatTimestamp(fleet.updatedAt))
                    if (!fleet.notes.isNullOrBlank()) Text(fleet.notes, style = MaterialTheme.typography.bodyMedium)
                }
                positionsFor(fleet.fleetType).forEach { position ->
                    SectionCard(title = humanize(position)) {
                        (1..3).forEach { slot ->
                            val assignment = fleet.ships.firstOrNull { it.position == position && it.slot == slot }
                            if (assignment == null) {
                                Row(Modifier.padding(vertical = 6.dp)) {
                                    Text("$slot", Modifier.width(24.dp), color = MaterialTheme.colorScheme.primary, fontWeight = FontWeight.Bold)
                                    Text("Empty", color = MaterialTheme.colorScheme.onSurfaceVariant)
                                }
                            } else {
                                AssignmentRow(assignment) { onOpenShip(assignment.ship.id) }
                            }
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun AssignmentRow(a: FleetAssignment, onClick: () -> Unit) {
    Row(Modifier.fillMaxWidth().clickable(onClick = onClick).padding(vertical = 6.dp), verticalAlignment = Alignment.CenterVertically) {
        Text("${a.slot}", Modifier.width(24.dp), color = MaterialTheme.colorScheme.primary, fontWeight = FontWeight.Bold)
        ShipThumbnail(a.ship.name, a.ship.rarity, a.ship.thumbnailUrl, 48.dp)
        Column(Modifier.weight(1f).padding(start = 12.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                OneLine(a.ship.name, Modifier.weight(1f, fill = false), style = MaterialTheme.typography.titleSmall)
                if (a.flagship) Tag("Flagship", MaterialTheme.colorScheme.primary)
            }
            Text(
                "${a.ship.shipType} · Lv ${a.ship.level}" + (if (a.ship.retrofitted) " · Retrofit" else ""),
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        RarityBadge(a.ship.rarity)
    }
}
