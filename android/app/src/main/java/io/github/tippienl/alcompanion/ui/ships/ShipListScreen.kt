package io.github.tippienl.alcompanion.ui.ships

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.KeyboardArrowDown
import androidx.compose.material.icons.filled.KeyboardArrowUp
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.Enums
import io.github.tippienl.alcompanion.data.api.ListQuery
import io.github.tippienl.alcompanion.data.api.Ship
import io.github.tippienl.alcompanion.ui.common.DropdownField
import io.github.tippienl.alcompanion.ui.common.EmptyPanel
import io.github.tippienl.alcompanion.ui.common.ErrorPanel
import io.github.tippienl.alcompanion.ui.common.MultiChoiceChips
import io.github.tippienl.alcompanion.ui.common.OneLine
import io.github.tippienl.alcompanion.ui.common.PagedLoader
import io.github.tippienl.alcompanion.ui.common.SearchField
import io.github.tippienl.alcompanion.ui.common.ShipThumbnail
import io.github.tippienl.alcompanion.ui.common.SingleChoiceChips
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import io.github.tippienl.alcompanion.ui.theme.RarityColors
import kotlinx.coroutines.FlowPreview
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch

enum class Ownership(val label: String, val param: String?) {
    OWNED("Owned", "1"), NOT_OWNED("Not owned", "0"), ALL("All", null)
}

data class ShipFilter(
    val search: String = "",
    val sort: String = "name",
    val descending: Boolean = false,
    val factions: Set<String> = emptySet(),
    val rarities: Set<String> = emptySet(),
    val ownership: Ownership = Ownership.OWNED,
) {
    val activeCount: Int get() = factions.size + rarities.size + (if (ownership != Ownership.OWNED) 1 else 0)

    fun toQuery(page: Int) = ListQuery(
        search = search,
        filters = mapOf(
            "faction" to factions.joinToString(",").ifEmpty { null },
            "rarity" to rarities.joinToString(",").ifEmpty { null },
            "owned" to ownership.param,
        ),
        sort = sort,
        order = if (descending) "desc" else "asc",
        page = page,
        perPage = 60,
    )
}

val SHIP_SORTS = linkedMapOf(
    "name" to "Name",
    "level" to "Level",
    "rarity" to "Rarity",
    "faction" to "Faction",
    "ship_type" to "Hull type",
    "limit_break" to "Limit break",
    "affinity" to "Affinity",
    "updated_at" to "Recently updated",
)

@OptIn(FlowPreview::class)
class ShipListViewModel(container: AppContainer) : ViewModel() {
    private val _filter = MutableStateFlow(ShipFilter())
    val filter: StateFlow<ShipFilter> = _filter.asStateFlow()

    private val _enums = MutableStateFlow<Enums?>(null)
    val enums: StateFlow<Enums?> = _enums.asStateFlow()

    private val retry = MutableStateFlow(0)

    val loader = PagedLoader<Ship, ShipFilter>(viewModelScope, key = { it.id }) { f, page -> container.api.ships(f.toQuery(page)) }

    init {
        viewModelScope.launch { _enums.value = runCatching { container.enums() }.getOrNull() }
        viewModelScope.launch {
            combine(_filter, container.dataVersion, retry) { f, _, _ -> f }
                .debounce(250)
                .collectLatest { loader.load(it) }
        }
    }

    fun update(change: (ShipFilter) -> ShipFilter) = _filter.update(change)
    fun retry() = retry.update { it + 1 }
}

@Composable
fun ShipListScreen(onOpenShip: (Long) -> Unit, onAddShip: () -> Unit) {
    val vm = appViewModel { ShipListViewModel(it) }
    val filter by vm.filter.collectAsStateWithLifecycle()
    val enums by vm.enums.collectAsStateWithLifecycle()
    val state by vm.loader.state.collectAsStateWithLifecycle()
    var showFilters by rememberSaveable { mutableStateOf(false) }

    AppScaffold(
        title = if (state.loading) "Ships" else "Ships (${state.total})",
        floatingActionButton = {
            FloatingActionButton(onClick = onAddShip) { Icon(Icons.Filled.Add, contentDescription = "Add ship") }
        },
    ) { modifier ->
        Column(modifier.fillMaxSize()) {
            Column(Modifier.padding(horizontal = 16.dp, vertical = 8.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                SearchField(filter.search, { s -> vm.update { it.copy(search = s) } }, "Search ships")
                Row(verticalAlignment = Alignment.CenterVertically) {
                    SingleChoiceChips(
                        Ownership.entries.map { it.name },
                        filter.ownership.name,
                        { o -> vm.update { it.copy(ownership = Ownership.valueOf(o)) } },
                        Modifier.weight(1f),
                        label = { Ownership.valueOf(it).label },
                    )
                    TextButton(onClick = { showFilters = !showFilters }) {
                        Text(if (filter.activeCount > 0) "Filters (${filter.activeCount})" else "Filters")
                        Icon(if (showFilters) Icons.Filled.KeyboardArrowUp else Icons.Filled.KeyboardArrowDown, contentDescription = null)
                    }
                }
                AnimatedVisibility(showFilters) { ShipFilters(filter, enums, vm::update) }
            }

            Box(Modifier.fillMaxWidth().weight(1f)) {
                val error = state.error
                when {
                    state.loading && state.items.isEmpty() -> CircularProgressIndicator(Modifier.align(Alignment.Center))
                    error != null -> ErrorPanel(error.message, error.details, vm::retry)
                    state.items.isEmpty() -> EmptyPanel(
                        if (filter.search.isBlank() && filter.activeCount == 0 && filter.ownership == Ownership.OWNED) {
                            "No ships yet. Add one with + or import your collection."
                        } else {
                            "No ships match these filters."
                        },
                    )
                    else -> LazyVerticalGrid(
                        columns = GridCells.Adaptive(104.dp),
                        contentPadding = PaddingValues(start = 12.dp, end = 12.dp, bottom = 88.dp),
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalArrangement = Arrangement.spacedBy(8.dp),
                    ) {
                        items(state.items, key = { it.id }) { ship -> ShipCell(ship) { onOpenShip(ship.id) } }
                        if (state.canLoadMore || state.loadingMore || state.moreError != null) {
                            item(span = { GridItemSpan(maxLineSpan) }) {
                                Box(Modifier.fillMaxWidth().padding(16.dp), contentAlignment = Alignment.Center) {
                                    val moreError = state.moreError
                                    if (moreError != null) {
                                        TextButton(onClick = vm.loader::loadMore) { Text("$moreError — tap to retry") }
                                    } else {
                                        CircularProgressIndicator()
                                        LaunchedEffect(state.page) { vm.loader.loadMore() }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun ShipFilters(filter: ShipFilter, enums: Enums?, update: ((ShipFilter) -> ShipFilter) -> Unit) {
    Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            DropdownField(
                label = "Sort by",
                value = filter.sort,
                options = SHIP_SORTS.keys.toList(),
                onSelect = { s -> update { it.copy(sort = s) } },
                optionLabel = { SHIP_SORTS[it] ?: it },
                modifier = Modifier.weight(1f),
            )
            FilterChip(
                selected = filter.descending,
                onClick = { update { it.copy(descending = !it.descending) } },
                label = { Text(if (filter.descending) "Descending" else "Ascending") },
            )
        }
        Text("Rarity", style = MaterialTheme.typography.labelLarge)
        MultiChoiceChips(
            enums?.shipRarities.orEmpty(),
            filter.rarities,
            { r -> update { it.copy(rarities = it.rarities.toggle(r)) } },
        )
        Text("Faction", style = MaterialTheme.typography.labelLarge)
        MultiChoiceChips(
            enums?.allFactions.orEmpty(),
            filter.factions,
            { f -> update { it.copy(factions = it.factions.toggle(f)) } },
        )
        if (filter.activeCount > 0) {
            TextButton(onClick = { update { it.copy(factions = emptySet(), rarities = emptySet(), ownership = Ownership.OWNED) } }) {
                Text("Clear filters")
            }
        }
    }
}

fun <T> Set<T>.toggle(value: T): Set<T> = if (value in this) this - value else this + value

@Composable
private fun ShipCell(ship: Ship, onClick: () -> Unit) {
    Card(
        onClick = onClick,
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceContainer),
        modifier = Modifier.alpha(if (ship.owned) 1f else 0.5f),
    ) {
        Column(Modifier.fillMaxWidth().padding(8.dp), horizontalAlignment = Alignment.CenterHorizontally) {
            ShipThumbnail(ship.name, ship.rarity, ship.thumbnailUrl, 72.dp)
            OneLine(ship.name, Modifier.padding(top = 6.dp), style = MaterialTheme.typography.labelLarge)
            Text(
                buildString {
                    append(if (ship.owned) "Lv ${ship.level}" else "Not owned")
                    if (ship.owned) append(" · ").append(if (ship.limitBreak >= 3) "MLB" else "LB${ship.limitBreak}")
                },
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                textAlign = TextAlign.Center,
            )
            if (ship.retrofitted || ship.oathed) {
                Text(
                    listOfNotNull("Retrofit".takeIf { ship.retrofitted }, "Oath".takeIf { ship.oathed }).joinToString(" · "),
                    style = MaterialTheme.typography.labelSmall,
                    color = RarityColors.of(ship.rarity),
                    fontWeight = FontWeight.Bold,
                )
            }
        }
    }
}
