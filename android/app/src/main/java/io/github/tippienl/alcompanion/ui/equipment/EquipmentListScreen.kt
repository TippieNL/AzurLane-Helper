package io.github.tippienl.alcompanion.ui.equipment

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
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
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.data.api.Enums
import io.github.tippienl.alcompanion.data.api.Equipment
import io.github.tippienl.alcompanion.data.api.ListQuery
import io.github.tippienl.alcompanion.ui.common.DropdownField
import io.github.tippienl.alcompanion.ui.common.EmptyPanel
import io.github.tippienl.alcompanion.ui.common.ErrorPanel
import io.github.tippienl.alcompanion.ui.common.MultiChoiceChips
import io.github.tippienl.alcompanion.ui.common.OneLine
import io.github.tippienl.alcompanion.ui.common.PagedLoader
import io.github.tippienl.alcompanion.ui.common.RarityBadge
import io.github.tippienl.alcompanion.ui.common.SearchField
import io.github.tippienl.alcompanion.ui.common.SingleChoiceChips
import io.github.tippienl.alcompanion.ui.common.Tag
import io.github.tippienl.alcompanion.ui.common.appViewModel
import io.github.tippienl.alcompanion.ui.common.humanize
import io.github.tippienl.alcompanion.ui.navigation.AppScaffold
import io.github.tippienl.alcompanion.ui.ships.toggle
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

data class EquipmentFilter(
    val search: String = "",
    /** null = all categories. */
    val category: String? = null,
    val rarities: Set<String> = emptySet(),
    /** Only stacks with at least one free copy. */
    val availableOnly: Boolean = false,
    val sort: String = "name",
    val descending: Boolean = false,
) {
    val activeCount: Int get() = rarities.size + (if (availableOnly) 1 else 0)

    fun toQuery(page: Int) = ListQuery(
        search = search,
        filters = mapOf(
            "category" to category,
            "rarity" to rarities.joinToString(",").ifEmpty { null },
            "available" to if (availableOnly) "1" else null,
        ),
        sort = sort,
        order = if (descending) "desc" else "asc",
        page = page,
        perPage = 50,
    )
}

private val EQUIPMENT_SORTS = linkedMapOf(
    "name" to "Name",
    "type" to "Type",
    "rarity" to "Rarity",
    "enhancement_level" to "Enhancement",
    "quantity" to "Quantity",
    "updated_at" to "Recently updated",
)

@OptIn(FlowPreview::class)
class EquipmentListViewModel(container: AppContainer) : ViewModel() {
    private val _filter = MutableStateFlow(EquipmentFilter())
    val filter: StateFlow<EquipmentFilter> = _filter.asStateFlow()

    private val _enums = MutableStateFlow<Enums?>(null)
    val enums: StateFlow<Enums?> = _enums.asStateFlow()

    private val retry = MutableStateFlow(0)

    val loader = PagedLoader<Equipment, EquipmentFilter>(viewModelScope, key = { it.id }) { f, page ->
        container.api.equipment(f.toQuery(page))
    }

    init {
        viewModelScope.launch { _enums.value = runCatching { container.enums() }.getOrNull() }
        viewModelScope.launch {
            combine(_filter, container.dataVersion, retry) { f, _, _ -> f }
                .debounce(250)
                .collectLatest { loader.load(it) }
        }
    }

    fun update(change: (EquipmentFilter) -> EquipmentFilter) = _filter.update(change)
    fun retry() = retry.update { it + 1 }
}

@Composable
fun EquipmentListScreen(onOpen: (Long) -> Unit, onAdd: () -> Unit) {
    val vm = appViewModel { EquipmentListViewModel(it) }
    val filter by vm.filter.collectAsStateWithLifecycle()
    val enums by vm.enums.collectAsStateWithLifecycle()
    val state by vm.loader.state.collectAsStateWithLifecycle()
    var showFilters by rememberSaveable { mutableStateOf(false) }

    AppScaffold(
        title = if (state.loading) "Equipment" else "Equipment (${state.total})",
        floatingActionButton = {
            FloatingActionButton(onClick = onAdd) { Icon(Icons.Filled.Add, contentDescription = "Add equipment") }
        },
    ) { modifier ->
        Column(modifier.fillMaxSize()) {
            Column(Modifier.padding(horizontal = 16.dp, vertical = 8.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                SearchField(filter.search, { s -> vm.update { it.copy(search = s) } }, "Search equipment")
                val categories = enums?.equipmentCategories.orEmpty().ifEmpty { listOf("weapon", "aircraft", "auxiliary", "augment", "other") }
                SingleChoiceChips(
                    listOf("all") + categories,
                    filter.category ?: "all",
                    { c -> vm.update { it.copy(category = if (c == "all") null else c) } },
                )
                Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
                    TextButton(onClick = { showFilters = !showFilters }) {
                        Text(if (filter.activeCount > 0) "Filters (${filter.activeCount})" else "Filters & sorting")
                        Icon(if (showFilters) Icons.Filled.KeyboardArrowUp else Icons.Filled.KeyboardArrowDown, contentDescription = null)
                    }
                }
                AnimatedVisibility(showFilters) {
                    Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            DropdownField(
                                "Sort by", filter.sort, EQUIPMENT_SORTS.keys.toList(),
                                { s -> vm.update { it.copy(sort = s) } },
                                Modifier.weight(1f),
                                optionLabel = { EQUIPMENT_SORTS[it] ?: it },
                            )
                            FilterChip(
                                selected = filter.descending,
                                onClick = { vm.update { it.copy(descending = !it.descending) } },
                                label = { Text(if (filter.descending) "Descending" else "Ascending") },
                            )
                        }
                        Text("Rarity", style = MaterialTheme.typography.labelLarge)
                        MultiChoiceChips(
                            enums?.equipmentRarities.orEmpty(),
                            filter.rarities,
                            { r -> vm.update { it.copy(rarities = it.rarities.toggle(r)) } },
                        )
                        FilterChip(
                            selected = filter.availableOnly,
                            onClick = { vm.update { it.copy(availableOnly = !it.availableOnly) } },
                            label = { Text("Has free copies") },
                        )
                    }
                }
            }

            Box(Modifier.fillMaxWidth().weight(1f)) {
                val error = state.error
                when {
                    state.loading && state.items.isEmpty() -> CircularProgressIndicator(Modifier.align(Alignment.Center))
                    error != null -> ErrorPanel(error.message, error.details, vm::retry)
                    state.items.isEmpty() -> EmptyPanel(
                        if (filter.search.isBlank() && filter.category == null && filter.activeCount == 0) {
                            "No equipment yet. Add a stack with + or import a CSV."
                        } else {
                            "No equipment matches these filters."
                        },
                    )
                    else -> LazyColumn(
                        contentPadding = PaddingValues(start = 16.dp, end = 16.dp, bottom = 88.dp),
                        verticalArrangement = Arrangement.spacedBy(8.dp),
                    ) {
                        items(state.items, key = { it.id }) { item -> EquipmentRow(item) { onOpen(item.id) } }
                        if (state.canLoadMore || state.loadingMore || state.moreError != null) {
                            item {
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
private fun EquipmentRow(item: Equipment, onClick: () -> Unit) {
    Card(
        onClick = onClick,
        colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceContainer),
    ) {
        Row(Modifier.fillMaxWidth().padding(12.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(2.dp)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    OneLine(item.name, Modifier.weight(1f, fill = false), color = RarityColors.of(item.rarity))
                    if (item.enhancementLevel > 0) {
                        Text(" +${item.enhancementLevel}", fontWeight = FontWeight.Bold, color = MaterialTheme.colorScheme.primary)
                    }
                }
                Text(
                    "${item.type} · ${humanize(item.category)}",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    RarityBadge(item.rarity)
                    if (item.equippedCount > 0) Tag("${item.equippedCount} equipped")
                }
            }
            Column(horizontalAlignment = Alignment.End) {
                Text("×${item.quantity}", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
                Text(
                    "${item.availableQuantity} free",
                    style = MaterialTheme.typography.labelSmall,
                    color = if (item.availableQuantity > 0) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.error,
                )
            }
        }
    }
}
